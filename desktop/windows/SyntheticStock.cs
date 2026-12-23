using System.Globalization;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // Independent synthetic quantity ledger, not the general ledger's valued
    // inventory. Every move is stored in the encrypted, append-only MAC chain.
    private readonly object stockGate = new();
    internal sealed record StockMove(string Reference,string Sku,string Lot,string Serial,
        string From,string To,int Quantity,string Document);
    internal sealed record StockBalance(string Sku,string Lot,string Serial,string Warehouse,long Quantity);
    internal sealed record StockSnapshot(IReadOnlyList<StockMove> Moves,IReadOnlyList<StockBalance> Balances);
    private sealed record StockKey(string Sku,string Lot,string Serial,string Warehouse);

    private static bool StockToken(string value,string prefix) =>
        value is not null && value.Length>prefix.Length && value.Length<=48 &&
        value.StartsWith(prefix,StringComparison.Ordinal) &&
        value.All(c=>c is >= 'A' and <= 'Z' or >= '0' and <= '9' or '-');

    private static void ValidateStockMove(StockMove move)
    {
        if(ValidateUuid(move.Reference)!=move.Reference ||
           !StockToken(move.Sku,"SYN-") || !StockToken(move.Lot,"SYN-LOT-") ||
           (move.Serial!="-" && (!StockToken(move.Serial,"SYN-SN-") || move.Quantity!=1)) ||
           (move.From!="-" && !StockToken(move.From,"SYN-WH-")) ||
           (move.To!="-" && !StockToken(move.To,"SYN-WH-")) ||
           move.From==move.To || move.Quantity is <1 or >1000000 ||
           !StockToken(move.Document,"SYN-DOC-"))
            throw new ArgumentException("Invalid synthetic stock move");
    }
    private static string StockPayload(StockMove m) =>
        FormattableString.Invariant($"{m.Reference} {m.Sku} {m.Lot} {m.Serial} {m.From} {m.To} {m.Quantity} {m.Document}");

    private static StockMove ParseStockPayload(string payload)
    {
        var p=payload.Split(' ');
        if(p.Length!=8 || !int.TryParse(p[6],NumberStyles.None,CultureInfo.InvariantCulture,out var quantity))
            throw new InvalidDataException("Malformed stock evidence");
        var m=new StockMove(p[0],p[1],p[2],p[3],p[4],p[5],quantity,p[7]);
        ValidateStockMove(m);
        if(StockPayload(m)!=payload)throw new InvalidDataException("Noncanonical stock evidence");
        return m;
    }

    private static StockSnapshot ReplayStock(IEnumerable<StockMove> history,bool valued=false)
    {
        var balances=new Dictionary<StockKey,long>();
        var moves=new List<StockMove>();
        var references=new HashSet<string>(StringComparer.Ordinal);
        // Serial numbers remain reserved for the life of this synthetic ledger.
        var serials=new Dictionary<string,StockMove>(StringComparer.Ordinal);
        foreach(var m in history)
        {
            ValidateStockMove(m);
            if(!references.Add(m.Reference))throw new InvalidOperationException("Duplicate stock reference");
            if(m.Serial!="-")
            {
                if(m.From=="-" && serials.TryGetValue(m.Serial,out var last) &&
                    (!valued||last.To!="-"||Key(last)!=Key(m)||last.From!=m.To||
                     m.Reference!=ReturnKey(last,last.Reference)))
                    throw new InvalidOperationException("Serial already received");
                serials[m.Serial]=m;
            }
            if(m.From!="-")
            {
                var source=new StockKey(m.Sku,m.Lot,m.Serial,m.From);
                long before=balances.GetValueOrDefault(source);
                if(before<m.Quantity)throw new InvalidOperationException("Insufficient stock at source");
                balances[source]=before-m.Quantity;
            }
            if(m.To!="-")
            {
                var target=new StockKey(m.Sku,m.Lot,m.Serial,m.To);
                balances[target]=checked(balances.GetValueOrDefault(target)+m.Quantity);
            }
            moves.Add(m);
        }
        var rows=balances.Where(x=>x.Value>0).Select(x=>new StockBalance(x.Key.Sku,x.Key.Lot,x.Key.Serial,x.Key.Warehouse,x.Value))
            .OrderBy(x=>x.Sku,StringComparer.Ordinal).ThenBy(x=>x.Lot,StringComparer.Ordinal)
            .ThenBy(x=>x.Serial,StringComparer.Ordinal).ThenBy(x=>x.Warehouse,StringComparer.Ordinal).ToList();
        return new StockSnapshot(moves.AsReadOnly(),rows.AsReadOnly());
    }

    internal StockSnapshot ReadStock(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb(); RequireRole(db,session,company,write:false);
            if(HasStockEvents(db,company,"stock.value.v1"))throw new InvalidOperationException("Use valued stock view for this company");
            if(!VerifyAudit(session,company))throw new InvalidDataException("Stock audit integrity failure");
            using var cmd=db.CreateCommand();
            cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='stock.move.v1' ORDER BY event_id";
            cmd.Parameters.AddWithValue("$c",company);
            using var reader=cmd.ExecuteReader();
            var moves=new List<StockMove>();
            while(reader.Read())
            {
                if(moves.Count>=100000)throw new InvalidOperationException("Synthetic stock history limit");
                moves.Add(ParseStockPayload(reader.GetString(0)));
            }
            return ReplayStock(moves);
        }
    }

    internal string PostStockMove(Session session,string company,StockMove move)
    {
        company=ValidateUuid(company);ValidateStockMove(move);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadStock(session,company);
            var existing=prior.Moves.SingleOrDefault(x=>x.Reference==move.Reference);
            if(existing is not null)
            {
                if(existing!=move)throw new InvalidOperationException("Conflicting stock replay");
                return existing.Reference;
            }
            if(prior.Moves.Count>=100000)throw new InvalidOperationException("Synthetic stock history limit");
            _=ReplayStock(prior.Moves.Append(move));
            using var tx=db.BeginTransaction();
            var now=DateTimeOffset.UtcNow.ToString("O",CultureInfo.InvariantCulture);
            var closed=PeriodClosedThrough(db,tx,company);
            if(closed is not null && string.CompareOrdinal(now[..7],closed)<=0)
                throw new InvalidOperationException("Synthetic period closed");
            AppendAudit(db,tx,company,session.UserId,"stock.move.v1",StockPayload(move),now);
            tx.Commit();
            return move.Reference;
        }
    }
}
