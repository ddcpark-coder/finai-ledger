using System.Text.Json;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record PaidSale(long Cost, long Revenue, long InputTax, long OutputTax,
        long TaxDue, long Cash, long Result, long Turnover, IReadOnlyList<Line> Entries);

    // One whole paid lot, input and output invoices at the same explicit synthetic rate.
    internal static PaidSale CalculatePaidSale(int units, long unitCost, long price, int rate)
    {
        if (units is < 1 or > 200 || unitCost is < 1 or > 10000000 ||
            price is < 1 or > 10000000 || rate is < 0 or > 10000)
            throw new ArgumentOutOfRangeException();
        checked
        {
            long cost = units * unitCost, sales = units * price;
            if (cost > 1000000000 || sales > 1000000000) throw new ArgumentOutOfRangeException();
            long input = (cost * rate + 5000) / 10000, output = (sales * rate + 5000) / 10000;
            var entries = new List<Line>();
            void Pair(string debit, string credit, long amount)
            {
                if (amount == 0) return;
                entries.Add(new Line(debit, amount, 0));
                entries.Add(new Line(credit, 0, amount));
            }
            Pair("9101","9102",cost);
            Pair("9103","9102",input);
            Pair("9104","9105",sales);
            Pair("9104","9106",output);
            Pair("9107","9101",cost);
            Pair("9102","9108",cost+input);
            Pair("9108","9104",sales+output);
            CheckLines(entries);
            return new PaidSale(cost,sales,input,output,output-input,sales+output-cost-input,
                sales-cost,entries.Sum(x=>x.DebitCents),entries.AsReadOnly());
        }
    }

    internal sealed record PaidDraftReceipt(string JournalId, long UnitCostCents, int RateBps, PaidSale Sale);

    // Reconstruct from the original authenticated draft and sealed journal.
    // Read-only: never registers accounts, posts or adds audit events.
    internal PaidDraftReceipt? ReadPaidDraft(Session session, string company, string draftId)
    {
        company = ValidateUuid(company);
        draftId = ValidateUuid(draftId);
        var draft = ListSyntheticOrderDrafts(session, company).Single(d => d.DraftId == draftId);
        string id, memo;
        using (var db = OpenDb())
        {
            RequireRole(db, session, company, write: false);
            using var cmd = db.CreateCommand();
            cmd.CommandText = "SELECT journal_id,memo,sealed FROM journals WHERE company_id=$c AND idempotency_key=$k";
            cmd.Parameters.AddWithValue("$c",company);
            cmd.Parameters.AddWithValue("$k",draftId);
            using var reader = cmd.ExecuteReader();
            if (!reader.Read()) return null;
            id = reader.GetString(0);
            memo = reader.GetString(1);
            if (reader.GetInt64(2) != 1) throw new InvalidDataException("Unsealed synthetic sale");
        }
        var parts = memo.Split(' ');
        if (parts.Length != 5 || parts[0] != "SP02" || parts[1] != draftId || parts[2] != draft.Sku ||
            !long.TryParse(parts[3], System.Globalization.NumberStyles.None,
                System.Globalization.CultureInfo.InvariantCulture, out var cost) ||
            !int.TryParse(parts[4], System.Globalization.NumberStyles.None,
                System.Globalization.CultureInfo.InvariantCulture, out var rate) ||
            memo != FormattableString.Invariant($"SP02 {draftId} {draft.Sku} {cost} {rate}"))
            throw new InvalidDataException("Invalid synthetic sale reference");
        var sale = CalculatePaidSale(draft.Quantity, cost, draft.UnitPriceCents, rate);
        if (!Lines(session,company,id).SequenceEqual(sale.Entries) || !VerifyAudit(session,company))
            throw new InvalidDataException("Synthetic sale evidence changed");
        return new PaidDraftReceipt(id,cost,rate,sale);
    }

    internal string PostPaidDraft(Session session, string company, string draftId, long cost, int rate)
    {
        lock(receivableGate)
        {
            if(ReadAdvance(session,company,draftId) is not null)
                throw new InvalidOperationException("Advance requires credit invoice and allocation");
            return PostPaidDraftCore(session,company,draftId,cost,rate);
        }
    }

    private string PostPaidDraftCore(Session session, string company, string draftId, long cost, int rate)
    {
        company = ValidateUuid(company);
        draftId = ValidateUuid(draftId);
        var draft = ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
        var sale = CalculatePaidSale(draft.Quantity,cost,draft.UnitPriceCents,rate);
        var memo = FormattableString.Invariant($"SP02 {draftId} {draft.Sku} {cost} {rate}");
        using (var db = OpenDb())
        {
            RequireRole(db,session,company,write:true);
            using var tx = db.BeginTransaction();
            foreach (var code in sale.Entries.Select(x=>x.Account).Distinct())
            {
                using var command = db.CreateCommand();
                command.Transaction = tx;
                command.CommandText = "INSERT OR IGNORE INTO accounts(company_id,code) VALUES($company,$code)";
                command.Parameters.AddWithValue("$company",company);
                command.Parameters.AddWithValue("$code",code);
                command.ExecuteNonQuery();
            }
            tx.Commit();
        }
        // Post enforces the company/key unique constraint and seals all lines and audit atomically.
        string? Replay()
        {
            using var db = OpenDb();
            RequireRole(db,session,company,write:true);
            using var cmd = db.CreateCommand();
            cmd.CommandText = "SELECT journal_id,memo,sealed FROM journals WHERE company_id=$c AND idempotency_key=$k";
            cmd.Parameters.AddWithValue("$c",company);
            cmd.Parameters.AddWithValue("$k",draftId);
            using var reader = cmd.ExecuteReader();
            if (!reader.Read()) return null;
            var id = reader.GetString(0);
            if (reader.GetString(1)!=memo || reader.GetInt64(2)!=1 ||
                !Lines(session,company,id).SequenceEqual(sale.Entries) || !VerifyAudit(session,company))
                throw new InvalidDataException("Conflicting synthetic sale");
            return id;
        }
        if (Replay() is string previous) return previous;
        try { return Post(session,company,draftId,memo,sale.Entries); }
        catch (SqliteException e) when (e.SqliteErrorCode==19)
        {
            if (Replay() is string existing) return existing;
            throw;
        }
    }

    // Full customer return of a paid synthetic sale. Supplier purchase remains intact.
    // Deterministic separate journal key; the original sealed journal is immutable.
    private static string ReturnKey(string draftId) =>
        new Guid(System.Security.Cryptography.SHA256.HashData(
            System.Text.Encoding.UTF8.GetBytes("finai.synthetic.return.v1:" + ValidateUuid(draftId))).AsSpan(0,16)).ToString("D");

    private static IReadOnlyList<Line> ReturnEntries(PaidSale sale)
    {
        var lines = new List<Line>();
        void Pair(string debit,string credit,long amount)
        {
            if (amount==0) return;
            lines.Add(new Line(debit,amount,0)); lines.Add(new Line(credit,0,amount));
        }
        Pair("9105","9104",sale.Revenue);
        Pair("9106","9104",sale.OutputTax);
        Pair("9104","9108",checked(sale.Revenue+sale.OutputTax));
        Pair("9101","9107",sale.Cost);
        CheckLines(lines);
        return lines.AsReadOnly();
    }

    internal string? ReadPaidReturn(Session session,string company,string draftId)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId);
        var sale=ReadPaidDraft(session,company,draftId)
            ?? throw new InvalidOperationException("Original synthetic sale must be posted");
        using var db=OpenDb();
        RequireRole(db,session,company,write:false);
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT journal_id,memo,sealed FROM journals WHERE company_id=$c AND idempotency_key=$k";
        cmd.Parameters.AddWithValue("$c",company);
        cmd.Parameters.AddWithValue("$k",ReturnKey(draftId));
        string id;
        using (var reader=cmd.ExecuteReader())
        {
            if (!reader.Read()) return null;
            id=reader.GetString(0);
            if (reader.GetString(1)!=$"SP04 RETURN {draftId} {sale.JournalId}" || reader.GetInt64(2)!=1)
                throw new InvalidDataException("Conflicting synthetic return");
        }
        if (!Lines(session,company,id).SequenceEqual(ReturnEntries(sale.Sale)) || !VerifyAudit(session,company))
            throw new InvalidDataException("Synthetic return evidence changed");
        return id;
    }

    internal string PostPaidReturn(Session session,string company,string draftId)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId);
        using (var db=OpenDb()) RequireRole(db,session,company,write:true);
        var receipt=ReadPaidDraft(session,company,draftId)
            ?? throw new InvalidOperationException("Original synthetic sale must be posted");
        if (ReadPaidReturn(session,company,draftId) is string previous) return previous;
        try
        {
            return Post(session,company,ReturnKey(draftId),$"SP04 RETURN {draftId} {receipt.JournalId}",ReturnEntries(receipt.Sale));
        }
        catch(SqliteException e) when(e.SqliteErrorCode==19)
        {
            return ReadPaidReturn(session,company,draftId) ?? throw new InvalidDataException("Return key collision",e);
        }
    }


    // SP04.3: one immutable invoice per draft, supplier paid, customer on
    // account. Settlement is append-only, integer cents and scoped to invoice.
    private readonly object receivableGate = new();
    internal sealed record CreditPayment(string Reference, string JournalId, long Cents);
    internal sealed record CreditNote(string Reference,string JournalId,int Units,long Net,long Vat,long Cost)
    {
        public long Gross => checked(Net+Vat);
    }
    internal sealed record CreditReceipt(string JournalId, long UnitCostCents, int RateBps,
        PaidSale Sale, IReadOnlyList<CreditPayment> Payments,int TotalUnits,IReadOnlyList<CreditNote> Credits,AdvanceReceipt? Advance)
    {
        public long Gross => checked(Sale.Revenue + Sale.OutputTax);
        public long Paid => Payments.Sum(p=>p.Cents);
        public int ReturnedUnits => Credits.Sum(c=>c.Units);
        public long Credited => Credits.Sum(c=>c.Gross);
        public long AppliedAdvance => Advance?.AppliedJournalId is not null ? Advance.Gross : 0;
        public long Outstanding => checked(Gross-Paid-Credited-AppliedAdvance);
    }


    internal sealed record AdvanceReceipt(string JournalId,long Net,long Vat,int RateBps,string? AppliedJournalId)
    {
        public long Gross => checked(Net+Vat);
    }
    private static string AdvanceKey(string draftId,bool apply) =>
        new Guid(System.Security.Cryptography.SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
            (apply?"finai.synthetic.advance.apply.v1:":"finai.synthetic.advance.receive.v1:")+ValidateUuid(draftId))).AsSpan(0,16)).ToString("D");

    private (string Id,string Memo)? FindSealed(Session session,string company,string key)
    {
        using var db=OpenDb(); RequireRole(db,session,company,write:false);
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT journal_id,memo,sealed FROM journals WHERE company_id=$c AND idempotency_key=$k";
        cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$k",key);
        using var reader=cmd.ExecuteReader();
        if(!reader.Read())return null;
        if(reader.GetInt64(2)!=1)throw new InvalidDataException("Unsealed advance evidence");
        return (reader.GetString(0),reader.GetString(1));
    }

    private static IReadOnlyList<Line> AdvanceLines(AdvanceReceipt a,bool apply)
    {
        var lines=new List<Line> {apply?new("9109",a.Net,0):new("9109",0,a.Net)};
        if(a.Vat>0)lines.Add(apply?new("9106",a.Vat,0):new("9106",0,a.Vat));
        lines.Add(apply?new("9104",0,a.Gross):new("9108",a.Gross,0));
        CheckLines(lines);return lines;
    }

    private sealed record AdvanceChange(string Draft,string Reference,long Delta,long Previous,string Journal);
    private static IReadOnlyList<Line> ChangeLines(long before,long delta,int rate)
    {
        long Tax(long net)=>checked((net*rate+5000)/10000);
        long net=Math.Abs(delta),vat=Math.Abs(Tax(before+delta)-Tax(before));
        var lines=AdvanceLines(new("",net,vat,rate,null),false);
        return delta>0?lines:lines.Select(x=>new Line(x.Account,x.CreditCents,x.DebitCents)).ToArray();
    }
    private List<AdvanceChange> AdvanceChanges(Session session,string company,string draftId)
    {
        using var db=OpenDb();RequireRole(db,session,company,write:false);
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='advance.change.v1' ORDER BY event_id";
        cmd.Parameters.AddWithValue("$c",company);
        using var reader=cmd.ExecuteReader();
        var result=new List<AdvanceChange>();
        while(reader.Read())
        {
            var change=ReadPurchaseArchive<AdvanceChange>(reader.GetString(0));
            if(change.Draft==draftId)result.Add(change);
        }
        return result;
    }

    // Positive net adds funds. A negative net returns funds before invoicing.
    internal string ChangeAdvance(Session session,string company,string draftId,string reference,long delta)
    {
        company=ValidateUuid(company);draftId=ValidateUuid(draftId);reference=ValidateUuid(reference);
        lock(receivableGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadAdvance(session,company,draftId);
            var changes=AdvanceChanges(session,company,draftId);
            var retry=changes.SingleOrDefault(x=>x.Reference==reference);
            if(retry is not null)
            {
                if(retry.Delta!=delta)throw new InvalidOperationException("Conflicting advance change");
                return retry.Journal;
            }
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            var original=FindSealed(session,company,AdvanceKey(draftId,false))??throw new InvalidOperationException("Initial advance required");
            long before=prior?.Net??0;
            if(delta==0||delta < -before||delta>Math.Min(1000000000L,draft.TotalCents)-before||
               reference==draftId||reference==AdvanceKey(draftId,true)||changes.Count>=1000||
               FindSealed(session,company,draftId)!=null||FindSealed(session,company,reference)!=null)
                throw new InvalidOperationException("Invalid advance change or issued invoice");
            int rate=prior?.RateBps??int.Parse(original.Memo.Split(' ')[3],System.Globalization.CultureInfo.InvariantCulture);
            var lines=ChangeLines(before,delta,rate);
            using var tx=db.BeginTransaction();var now=PurchaseNow();
            foreach(var account in lines.Select(x=>x.Account))
            {
                using var cmd=db.CreateCommand();cmd.Transaction=tx;
                cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
                cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",account);cmd.ExecuteNonQuery();
            }
            var journal=PostJournalInTransaction(db,tx,session,company,reference,"SP04D "+draftId+" "+reference,lines,now);
            AppendAudit(db,tx,company,session.UserId,"advance.change.v1",PurchaseArchive(new AdvanceChange(draftId,reference,delta,before,journal)),now);
            tx.Commit();return journal;
        }
    }

    internal int? OriginalAdvanceRate(Session session,string company,string draftId)
    {
        var entry=FindSealed(session,ValidateUuid(company),AdvanceKey(draftId,false));
        return entry is null?null:int.Parse(entry.Value.Memo.Split(' ')[3],System.Globalization.CultureInfo.InvariantCulture);
    }

    internal AdvanceReceipt? ReadAdvance(Session session,string company,string draftId)
    {
        company=ValidateUuid(company);draftId=ValidateUuid(draftId);
        lock(receivableGate)
        {
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            var entry=FindSealed(session,company,AdvanceKey(draftId,false));
            if(entry is null)return null;
            var fields=entry.Value.Memo.Split(' ');
            if(fields.Length!=4 || fields[0]!="SP04A" || fields[1]!=draftId ||
                !long.TryParse(fields[2],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var net) ||
                !int.TryParse(fields[3],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var rate) ||
                net<=0 || net>draft.TotalCents || net>1000000000 || rate is <0 or >10000 ||
                entry.Value.Memo!=FormattableString.Invariant($"SP04A {draftId} {net} {rate}"))
                throw new InvalidDataException("Invalid advance evidence");
            var a=new AdvanceReceipt(entry.Value.Id,net,checked((net*rate+5000)/10000),rate,null);
            if(!Lines(session,company,a.JournalId).SequenceEqual(AdvanceLines(a,false)) || !VerifyAudit(session,company))
                throw new InvalidDataException("Advance evidence changed");
            var used=new HashSet<string>();
            foreach(var change in AdvanceChanges(session,company,draftId))
            {
                if(change.Previous!=net||change.Delta==0||change.Delta < -net||
                   change.Delta>Math.Min(1000000000L,draft.TotalCents)-net||!used.Add(change.Reference))
                    throw new InvalidDataException("Invalid advance movement");
                var record=FindSealed(session,company,change.Reference);
                if(record is null||record.Value.Id!=change.Journal||record.Value.Memo!="SP04D "+draftId+" "+change.Reference||
                   !Lines(session,company,change.Journal).SequenceEqual(ChangeLines(net,change.Delta,rate)))
                    throw new InvalidDataException("Advance journal mismatch");
                net+=change.Delta;
            }
            a=a with {Net=net,Vat=checked((net*rate+5000)/10000)};
            var applied=FindSealed(session,company,AdvanceKey(draftId,true));
            if(net==0&&applied is null)return null;
            if(applied is null)return a;
            var invoice=FindSealed(session,company,draftId);
            if(invoice is null || !invoice.Value.Memo.StartsWith("SP04C ",StringComparison.Ordinal) ||
               applied.Value.Memo!=$"SP04U {draftId} {a.JournalId} {invoice.Value.Id}" ||
               !Lines(session,company,applied.Value.Id).SequenceEqual(AdvanceLines(a,true)))
                throw new InvalidDataException("Advance allocation evidence changed");
            return a with {AppliedJournalId=applied.Value.Id};
        }
    }

    internal string ReceiveAdvance(Session session,string company,string draftId,long net,int rate)
    {
        company=ValidateUuid(company);draftId=ValidateUuid(draftId);
        lock(receivableGate)
        {
            using(var db=OpenDb())RequireRole(db,session,company,write:true);
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            _=ReadAdvance(session,company,draftId);
            var first=FindSealed(session,company,AdvanceKey(draftId,false));
            if(first is not null)
            {
                if(first.Value.Memo!=FormattableString.Invariant($"SP04A {draftId} {net} {rate}"))
                    throw new InvalidOperationException("Conflicting advance retry");
                return first.Value.Id;
            }
            if(net<=0 || net>draft.TotalCents || net>1000000000 || rate is <0 or >10000)
                throw new ArgumentOutOfRangeException(nameof(net));
            if(FindSealed(session,company,draftId) is not null)throw new InvalidOperationException("Invoice already exists");
            var a=new AdvanceReceipt("",net,checked((net*rate+5000)/10000),rate,null);
            var lines=AdvanceLines(a,false);
            using(var db=OpenDb())
            {
                RequireRole(db,session,company,write:true);
                using var tx=db.BeginTransaction();
                foreach(var code in lines.Select(l=>l.Account).Distinct())
                {
                    using var cmd=db.CreateCommand();cmd.Transaction=tx;
                    cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
                    cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",code);cmd.ExecuteNonQuery();
                }
                tx.Commit();
            }
            return Post(session,company,AdvanceKey(draftId,false),
                FormattableString.Invariant($"SP04A {draftId} {net} {rate}"),lines);
        }
    }

    internal string ApplyAdvance(Session session,string company,string draftId)
    {
        company=ValidateUuid(company);draftId=ValidateUuid(draftId);
        lock(receivableGate)
        {
            using(var db=OpenDb())RequireRole(db,session,company,write:true);
            var invoice=ReadCreditDraft(session,company,draftId)??throw new InvalidOperationException("Credit invoice required");
            var a=invoice.Advance??throw new InvalidOperationException("Advance required");
            if(a.AppliedJournalId is string prior)return prior;
            if(a.Gross>invoice.Outstanding)throw new InvalidOperationException("Advance exceeds outstanding invoice");
            return Post(session,company,AdvanceKey(draftId,true),
                $"SP04U {draftId} {a.JournalId} {invoice.JournalId}",AdvanceLines(a,true));
        }
    }

    private static IReadOnlyList<Line> CreditEntries(PaidSale sale)
    {
        // CalculatePaidSale ends with only the customer's cash settlement.
        var lines=sale.Entries.Take(sale.Entries.Count-2).ToArray();
        CheckLines(lines);
        return lines;
    }
    private static IReadOnlyList<Line> SettlementEntries(long cents) =>
        [new Line("9108",cents,0),new Line("9104",0,cents)];

    private static string SettlementKey(string draftId,string reference) =>
        new Guid(System.Security.Cryptography.SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
            "finai.synthetic.settlement.v1:"+ValidateUuid(draftId)+":"+ValidateUuid(reference))).AsSpan(0,16)).ToString("D");


    private static string CreditNoteKey(string draftId,string reference) =>
        new Guid(System.Security.Cryptography.SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(
            "finai.synthetic.creditnote.v1:"+ValidateUuid(draftId)+":"+ValidateUuid(reference))).AsSpan(0,16)).ToString("D");

    // Cumulative VAT rounding guarantees that returning the final unit reverses
    // exactly the original VAT, even where individual units round differently.
    internal static CreditNote CalculateCreditNote(CreditReceipt invoice,int units)
    {
        int prior=invoice.ReturnedUnits;
        if(units<=0 || units>invoice.TotalUnits-prior) throw new ArgumentOutOfRangeException(nameof(units));
        checked
        {
            long price=invoice.Sale.Revenue/invoice.TotalUnits;
            long VatAt(int count)=>(price*count*invoice.RateBps+5000)/10000;
            return new CreditNote("","",units,price*units,VatAt(prior+units)-VatAt(prior),invoice.UnitCostCents*units);
        }
    }

    private static IReadOnlyList<Line> NoteEntries(CreditNote note)
    {
        var lines=new List<Line> { new("9105",note.Net,0),new("9104",0,note.Net) };
        if(note.Vat>0) { lines.Add(new("9106",note.Vat,0)); lines.Add(new("9104",0,note.Vat)); }
        lines.Add(new("9101",note.Cost,0)); lines.Add(new("9107",0,note.Cost));
        CheckLines(lines);
        return lines;
    }

    internal string PostCreditNote(Session session,string company,string draftId,string reference,int units)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId); reference=ValidateUuid(reference);
        lock(receivableGate)
        {
            using(var db=OpenDb()) RequireRole(db,session,company,write:true);
            var invoice=ReadCreditDraft(session,company,draftId) ?? throw new InvalidOperationException("No credit invoice");
            var previous=invoice.Credits.SingleOrDefault(c=>c.Reference==reference);
            if(previous is not null)
            {
                if(previous.Units!=units) throw new InvalidOperationException("Conflicting credit note retry");
                return previous.JournalId;
            }
            if(invoice.Advance is {AppliedJournalId:null})throw new InvalidOperationException("Apply advance before credits");
            var note=CalculateCreditNote(invoice,units);
            if(note.Gross>invoice.Outstanding)
                throw new InvalidOperationException("Credit exceeds outstanding receivable; cash refunds not supported here");
            return Post(session,company,CreditNoteKey(draftId,reference),
                FormattableString.Invariant($"SP04N {draftId} {reference} {invoice.ReturnedUnits} {units}"),NoteEntries(note));
        }
    }

    internal CreditReceipt? ReadCreditDraft(Session session,string company,string draftId)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId);
        lock(receivableGate)
        {
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            using var db=OpenDb();
            RequireRole(db,session,company,write:false);
            string id,memo;
            using(var cmd=db.CreateCommand())
            {
                cmd.CommandText="SELECT journal_id,memo,sealed FROM journals WHERE company_id=$c AND idempotency_key=$k";
                cmd.Parameters.AddWithValue("$c",company); cmd.Parameters.AddWithValue("$k",draftId);
                using var reader=cmd.ExecuteReader();
                if(!reader.Read()) return null;
                id=reader.GetString(0); memo=reader.GetString(1);
                if(reader.GetInt64(2)!=1) throw new InvalidDataException("Unsealed invoice");
            }
            if(memo.StartsWith("SP02 ",StringComparison.Ordinal)) return null;
            var parts=memo.Split(' ');
            if(parts.Length!=5 || parts[0]!="SP04C" || parts[1]!=draftId || parts[2]!=draft.Sku ||
                !long.TryParse(parts[3],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var cost) ||
                !int.TryParse(parts[4],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var rate) ||
                memo!=FormattableString.Invariant($"SP04C {draftId} {draft.Sku} {cost} {rate}"))
                throw new InvalidDataException("Conflicting synthetic invoice");
            var sale=CalculatePaidSale(draft.Quantity,cost,draft.UnitPriceCents,rate);
            if(!Lines(session,company,id).SequenceEqual(CreditEntries(sale)) || !VerifyAudit(session,company))
                throw new InvalidDataException("Invoice evidence changed");
            var payments=new List<CreditPayment>();
            var prefix=$"SP04P {draftId} ";
            using(var cmd=db.CreateCommand())
            {
                cmd.CommandText="SELECT journal_id,idempotency_key,memo,sealed FROM journals WHERE company_id=$c AND substr(memo,1,length($p))=$p ORDER BY created_utc,journal_id";
                cmd.Parameters.AddWithValue("$c",company); cmd.Parameters.AddWithValue("$p",prefix);
                using var reader=cmd.ExecuteReader();
                while(reader.Read())
                {
                    var fields=reader.GetString(2).Split(' ');
                    if(fields.Length!=4 || !Guid.TryParseExact(fields[2],"D",out var reference) ||
                       !long.TryParse(fields[3],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var cents) ||
                       cents<=0 || reader.GetInt64(3)!=1 ||
                       reader.GetString(1)!=SettlementKey(draftId,reference.ToString("D")) ||
                       reader.GetString(2)!=FormattableString.Invariant($"SP04P {draftId} {reference:D} {cents}"))
                        throw new InvalidDataException("Invalid settlement evidence");
                    payments.Add(new CreditPayment(reference.ToString("D"),reader.GetString(0),cents));
                }
            }
            foreach(var payment in payments)
                if(!Lines(session,company,payment.JournalId).SequenceEqual(SettlementEntries(payment.Cents)))
                    throw new InvalidDataException("Settlement lines changed");
            var notes=new List<CreditNote>();
            var advance=ReadAdvance(session,company,draftId);
            if(advance is not null && (advance.RateBps!=rate || advance.Gross>sale.Revenue+sale.OutputTax))
                throw new InvalidDataException("Advance and invoice disagree");
            var receipt=new CreditReceipt(id,cost,rate,sale,payments.AsReadOnly(),draft.Quantity,notes.AsReadOnly(),advance);
            var notePrefix=$"SP04N {draftId} ";
            var rawNotes=new List<(string Journal,string Key,string Memo,long Sealed)>();
            using(var cmd=db.CreateCommand())
            {
                cmd.CommandText="SELECT journal_id,idempotency_key,memo,sealed FROM journals WHERE company_id=$c AND substr(memo,1,length($p))=$p ORDER BY rowid";
                cmd.Parameters.AddWithValue("$c",company); cmd.Parameters.AddWithValue("$p",notePrefix);
                using var reader=cmd.ExecuteReader();
                while(reader.Read()) rawNotes.Add((reader.GetString(0),reader.GetString(1),reader.GetString(2),reader.GetInt64(3)));
            }
            foreach(var raw in rawNotes)
            {
                var fields=raw.Memo.Split(' ');
                if(fields.Length!=5 || !Guid.TryParseExact(fields[2],"D",out var reference) ||
                   !int.TryParse(fields[3],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var prior) ||
                   !int.TryParse(fields[4],System.Globalization.NumberStyles.None,System.Globalization.CultureInfo.InvariantCulture,out var units) ||
                   prior!=receipt.ReturnedUnits || raw.Sealed!=1 || raw.Key!=CreditNoteKey(draftId,reference.ToString("D")) ||
                   raw.Memo!=FormattableString.Invariant($"SP04N {draftId} {reference:D} {prior} {units}"))
                    throw new InvalidDataException("Credit note evidence changed");
                var note=CalculateCreditNote(receipt,units) with {Reference=reference.ToString("D"),JournalId=raw.Journal};
                if(!Lines(session,company,raw.Journal).SequenceEqual(NoteEntries(note)))
                    throw new InvalidDataException("Credit note lines changed");
                notes.Add(note);
            }
            if(receipt.Outstanding<0) throw new InvalidDataException("Overpaid synthetic invoice");
            return receipt;
        }
    }

    internal string PostCreditDraft(Session session,string company,string draftId,long cost,int rate)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId);
        lock(receivableGate)
        {
            using(var db=OpenDb()) RequireRole(db,session,company,write:true);
            var prior=ReadCreditDraft(session,company,draftId);
            if(prior is not null)
            {
                if(prior.UnitCostCents!=cost || prior.RateBps!=rate) throw new InvalidOperationException("Invoice parameters changed");
                return prior.JournalId;
            }
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            var sale=CalculatePaidSale(draft.Quantity,cost,draft.UnitPriceCents,rate);
            var advance=ReadAdvance(session,company,draftId);
            if(advance is not null && (advance.RateBps!=rate || advance.Gross>sale.Revenue+sale.OutputTax))
                throw new InvalidOperationException("Advance and invoice disagree");
            var lines=CreditEntries(sale);
            using(var db=OpenDb())
            {
                RequireRole(db,session,company,write:true);
                using var tx=db.BeginTransaction();
                foreach(var code in lines.Select(l=>l.Account).Distinct())
                {
                    using var cmd=db.CreateCommand(); cmd.Transaction=tx;
                    cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
                    cmd.Parameters.AddWithValue("$c",company); cmd.Parameters.AddWithValue("$a",code);
                    cmd.ExecuteNonQuery();
                }
                tx.Commit();
            }
            // Same unique draft key as paid sale: no second original invoice.
            return Post(session,company,draftId,FormattableString.Invariant($"SP04C {draftId} {draft.Sku} {cost} {rate}"),lines);
        }
    }

    internal string PostCreditPayment(Session session,string company,string draftId,string reference,long cents)
    {
        company=ValidateUuid(company); draftId=ValidateUuid(draftId); reference=ValidateUuid(reference);
        if(cents<=0) throw new ArgumentOutOfRangeException(nameof(cents));
        // The vault has a process-exclusive file lock. Within that process,
        // serialize receipt checks and sealed journal writes to reject overpayment.
        lock(receivableGate)
        {
            using(var db=OpenDb()) RequireRole(db,session,company,write:true);
            var invoice=ReadCreditDraft(session,company,draftId) ?? throw new InvalidOperationException("No credit invoice");
            var previous=invoice.Payments.SingleOrDefault(p=>p.Reference==reference);
            if(previous is not null)
            {
                if(previous.Cents!=cents) throw new InvalidOperationException("Conflicting settlement retry");
                return previous.JournalId;
            }
            if(invoice.Advance is {AppliedJournalId:null})throw new InvalidOperationException("Apply advance before payment");
            if(cents>invoice.Outstanding) throw new InvalidOperationException("Settlement exceeds open balance");
            return Post(session,company,SettlementKey(draftId,reference),
                FormattableString.Invariant($"SP04P {draftId} {reference} {cents}"),SettlementEntries(cents));
        }
    }

    private static bool VerifyPaidSale(EncryptedLedgerStore store, Session admin, Session viewer, string company, string other)
    {
        using var stream = typeof(EncryptedLedgerStore).Assembly.GetManifestResourceStream("FinAI.QA.SP02")!;
        using var document = JsonDocument.Parse(stream);
        var data = document.RootElement;
        var expected = data.GetProperty("expected");
        int Count(string key) => data.GetProperty(key).GetInt32();
        long Value(string key) => expected.GetProperty(key).GetInt64();
        int units=Count("quantity"), price=Count("unit_price_cents"), cost=Count("unit_cost_cents"), rate=Count("vat_bps");
        var sale=CalculatePaidSale(units,cost,price,rate);
        if (!data.GetProperty("syntheticOnly").GetBoolean() || data.GetProperty("currency").GetString()!="EUR" ||
            sale.Cost!=Value("purchase_cents") || sale.Revenue!=Value("revenue_cents") ||
            sale.InputTax!=Value("input_tax_cents") || sale.OutputTax!=Value("output_tax_cents") ||
            sale.Cash!=Value("net_cash_cents") || sale.Result!=Value("result_cents") ||
            sale.TaxDue!=Value("tax_due_cents") || sale.Turnover!=Value("debit_cents") ||
            CalculatePaidSale(1,1,5,1000).OutputTax!=1) return false;
        var id=store.SaveSyntheticOrderDraft(admin,company,Guid.NewGuid().ToString("D"),"SYN-TAB-10070",units,price);
        if (store.ReadPaidDraft(viewer,company,id) is not null ||
            !Rejected(()=>store.ReadPaidDraft(viewer,other,id)) ||
            !Rejected(()=>store.PostPaidDraft(viewer,company,id,cost,rate)) ||
            !Rejected(()=>store.PostPaidDraft(admin,other,id,cost,rate))) return false;
        var journal=store.PostPaidDraft(admin,company,id,cost,rate);
        var balance=store.ReadTrialBalance(admin,company);
        var receipt=store.ReadPaidDraft(viewer,company,id);
        if (receipt is null || receipt.JournalId!=journal || receipt.UnitCostCents!=cost ||
            receipt.RateBps!=rate || receipt.Sale.Cash!=Value("net_cash_cents") ||
            receipt.Sale.Result!=Value("result_cents") || receipt.Sale.TaxDue!=Value("tax_due_cents") ||
            !Rejected(()=>store.ReadPaidDraft(admin,other,id))) return false;
        return store.PostPaidDraft(admin,company,id,cost,rate)==journal &&
            Rejected(()=>store.PostPaidDraft(admin,company,id,cost+1,rate)) &&
            balance.DebitCents==Value("debit_cents") && balance.CreditCents==Value("credit_cents") &&
            store.Lines(admin,company,journal).SequenceEqual(sale.Entries) && store.VerifyAudit(admin,company);
    }
}
