using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // Synthetic fixed receipt cost per SKU/LOT/serial; supplier invoicing is handled by SyntheticProcurement.
    // 9191 stock, 9192 receipt clearing, 9193 issue expense. Internal transfers do not post.
    internal sealed record ValuedMove(StockMove Move,long UnitCents,string Journal,string DocumentHash,string DocumentBase64);
    internal sealed record ValuedBalance(StockBalance Stock,long UnitCents,long ValueCents)
    {
        public long Reserved {get;init;}
        public long Available=>Stock.Quantity-Reserved;
    }
    internal sealed record ValuedSnapshot(IReadOnlyList<ValuedMove> Moves,IReadOnlyList<ValuedBalance> Balances);
    private sealed record CostKey(string Sku,string Lot,string Serial);
    private static CostKey Key(StockMove m)=>new(m.Sku,m.Lot,m.Serial);

    private static byte[] DocumentBytes(StockMove m,long unit,string journal)=>
        Encoding.ASCII.GetBytes(FormattableString.Invariant($"FINAI SYNTHETIC QA STOCK DOCUMENT v1\n{StockPayload(m)}\nUNIT_CENTS={unit}\nTOTAL_CENTS={checked(unit*m.Quantity)}\nJOURNAL={journal}\n"));

    private static string ValuedPayload(ValuedMove v) =>
        FormattableString.Invariant($"{StockPayload(v.Move)} {v.UnitCents} {v.Journal} {v.DocumentHash} {v.DocumentBase64}");

    private static ValuedMove ParseValued(string payload)
    {
        var p=payload.Split(' ');
        if(p.Length!=12 || !long.TryParse(p[8],NumberStyles.None,CultureInfo.InvariantCulture,out var unit) ||
           unit is <1 or >10000000)throw new InvalidDataException("Malformed valued stock evidence");
        var m=ParseStockPayload(string.Join(" ",p.Take(8)));
        var v=new ValuedMove(m,unit,p[9],p[10],p[11]);
        bool transfer=m.From!="-" && m.To!="-";
        if(transfer ? v.Journal!="-" : ValidateUuid(v.Journal)!=v.Journal)
            throw new InvalidDataException("Invalid stock journal link");
        var bytes=DocumentBytes(m,unit,v.Journal);
        if(v.DocumentHash!=Convert.ToHexString(SHA256.HashData(bytes)) ||
           v.DocumentBase64!=Convert.ToBase64String(bytes) || ValuedPayload(v)!=payload)
            throw new InvalidDataException("Document integrity failure");
        return v;
    }

    private static ValuedSnapshot ReplayValued(IReadOnlyList<ValuedMove> moves)
    {
        var physical=ReplayStock(moves.Select(x=>x.Move),valued:true);
        var costs=new Dictionary<CostKey,long>();
        var docs=new HashSet<string>(StringComparer.Ordinal);
        foreach(var v in moves)
        {
            if(!docs.Add(v.Move.Document))throw new InvalidOperationException("Duplicate stock document");
            var key=Key(v.Move);
            if(v.Move.From=="-" && !costs.ContainsKey(key))costs.Add(key,v.UnitCents);
            if(!costs.TryGetValue(key,out var cost) || cost!=v.UnitCents)
                throw new InvalidOperationException("Lot cost mismatch: use a distinct receipt lot");
        }
        var rows=physical.Balances.Select(b=>{
            long unit=costs[new CostKey(b.Sku,b.Lot,b.Serial)];
            return new ValuedBalance(b,unit,checked(b.Quantity*unit));
        }).ToList();
        return new ValuedSnapshot(moves,rows.AsReadOnly());
    }

    private static IReadOnlyList<Line> ValuedLines(StockMove m,long unit)
    {
        long total=checked(unit*m.Quantity);
        if(m.From=="-")return [new("9191",total,0),new("9192",0,total)];
        if(m.To=="-")return [new("9193",total,0),new("9191",0,total)];
        return [];
    }

    private bool HasStockEvents(SqliteConnection db,string company,string action)
    {
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT EXISTS(SELECT 1 FROM audit_events WHERE company_id=$c AND action=$a)";
        cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",action);
        return (long)cmd.ExecuteScalar()!!=0;
    }

    internal ValuedSnapshot ReadValuedStock(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            if(HasStockEvents(db,company,"stock.move.v1"))
                throw new InvalidOperationException("Legacy quantity stock requires opening valuation; use a separate QA company");
            if(!VerifyAudit(session,company))throw new InvalidDataException("Stock audit integrity failure");
            var moves=new List<ValuedMove>();
            using(var cmd=db.CreateCommand())
            {
                cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='stock.value.v1' ORDER BY event_id";
                cmd.Parameters.AddWithValue("$c",company);
                using var reader=cmd.ExecuteReader();
                while(reader.Read())
                {
                    if(moves.Count>=10000)throw new InvalidOperationException("Synthetic valued history limit");
                    moves.Add(ParseValued(reader.GetString(0)));
                }
            }
            var snapshot=ReplayValued(moves.AsReadOnly());
            foreach(var v in moves.Where(x=>x.Journal!="-"))
            {
                using var cmd=db.CreateCommand();
                cmd.CommandText="SELECT COUNT(*) FROM journals WHERE company_id=$c AND journal_id=$j AND idempotency_key=$k AND sealed=1";
                cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$j",v.Journal);
                cmd.Parameters.AddWithValue("$k",v.Move.Reference);
                if((long)cmd.ExecuteScalar()! !=1 || !Lines(session,company,v.Journal).SequenceEqual(ValuedLines(v.Move,v.UnitCents)))
                    throw new InvalidDataException("Valued inventory journal mismatch");
            }
            var held=Production(db,null,company).Held;
            return snapshot with {Balances=snapshot.Balances.Select(v=>v with {
                Reserved=held.GetValueOrDefault(new StockKey(v.Stock.Sku,v.Stock.Lot,v.Stock.Serial,v.Stock.Warehouse))
            }).ToArray()};
        }
    }

    internal ValuedMove PostValuedStock(Session session,string company,StockMove move,long receiptUnitCents)
    {
        company=ValidateUuid(company);ValidateStockMove(move);
        bool receipt=move.From=="-";
        if(receipt ? receiptUnitCents is <1 or >10000000 : receiptUnitCents!=0)
            throw new ArgumentException("Only a receipt may supply a positive unit cost in cents");
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadValuedStock(session,company);
            var existing=prior.Moves.SingleOrDefault(x=>x.Move.Reference==move.Reference);
            if(existing is not null)
            {
                if(existing.Move!=move || (receipt && existing.UnitCents!=receiptUnitCents))
                    throw new InvalidOperationException("Conflicting valued stock replay");
                return existing;
            }
            if(prior.Moves.Count>=10000)throw new InvalidOperationException("Synthetic valued history limit");
            long unit=receipt?receiptUnitCents:prior.Moves.FirstOrDefault(x=>Key(x.Move)==Key(move))?.UnitCents
                ?? throw new InvalidOperationException("No receipt cost found");
            CheckPurchaseReceiptReservation(db,company,move,unit);
            // Preflight replay with placeholder archive; final record built inside same transaction.
            _=ReplayValued(prior.Moves.Append(new ValuedMove(move,unit,"-","","")).ToList());
            using var tx=db.BeginTransaction();
            var now=DateTimeOffset.UtcNow.ToString("O",CultureInfo.InvariantCulture);
            var closed=PeriodClosedThrough(db,tx,company);
            if(closed is not null && string.CompareOrdinal(now[..7],closed)<=0)
                throw new InvalidOperationException("Synthetic period closed");
            var saved=AppendValued(db,tx,session,company,move,unit,now);
            tx.Commit();
            return saved;
        }
    }

    private ValuedMove AppendValued(SqliteConnection db,SqliteTransaction tx,Session session,string company,
        StockMove move,long unit,string now,string? workId=null,bool salesReturn=false)
    {
        // Work postings validate the entire batch after updating their reservation,
        // before commit. Ordinary issues, transfers and returns check here.
        var book=Production(db,tx,company);
        // Only RecordDispatch can admit a previously issued serial, after credit validation.
        if(!salesReturn&&move.From=="-"&&move.Serial!="-"&&book.Stock.Any(v=>v.Move.Serial==move.Serial))
            throw new InvalidOperationException("Serijska številka zahteva izvorni dobropis.");
        if(workId==null)CheckCommittedStock(book,new ValuedMove(move,unit,"-","",""));
        if(move.From=="-"&&book.Jobs.Values.Any(j=>j.Reserved&&!j.Closed&&j.Plan.Job.Id!=workId&&
            (Key(j.Plan.Job.Product)==Key(move)||move.Serial!="-"&&move.Serial==j.Plan.Job.Product.Serial)))
            throw new InvalidOperationException("Reserved product lot");
        var lines=ValuedLines(move,unit);
        string journal="-";
        if(lines.Count>0)
        {
            foreach(var code in new[]{"9191","9192","9193"})
            {
                using var cmd=db.CreateCommand();cmd.Transaction=tx;
                cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
                cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",code);
                cmd.ExecuteNonQuery();
            }
            journal=PostJournalInTransaction(db,tx,session,company,move.Reference,"SYNTHETIC STOCK "+move.Document,lines,now);
        }
        var bytes=DocumentBytes(move,unit,journal);
        var saved=new ValuedMove(move,unit,journal,Convert.ToHexString(SHA256.HashData(bytes)),Convert.ToBase64String(bytes));
        AppendAudit(db,tx,company,session.UserId,"stock.value.v1",ValuedPayload(saved),now);
        return saved;
    }
}
