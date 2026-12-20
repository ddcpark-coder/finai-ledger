using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    private const string BatchAction="purchase.batch.v1",CorrectionAction="purchase.correction.v1";
    internal sealed record SupplierBatch(string Id,string Document,string[] Orders,long Net,long Tax,string Journal);
    internal sealed record SupplierCorrection(string Id,string OrderId,string InvoiceId,string Document,
        int Quantity,long Net,long Tax,long Applied,long Refund,StockMove? Issue,string Journal);

    // Allocate the rounded VAT by cumulative net within each tax rate.
    private static SupplierInvoice[] MatchBatch(PurchaseView[] slices,SupplierBatch b)
    {
        if(slices.Length is <2 or >100||!StockToken(b.Document,"SYN-INV-")||ValidateUuid(b.Id)!=b.Id||
           !slices.Select(x=>x.Order.Id).SequenceEqual(b.Orders)||b.Orders.Distinct().Count()!=slices.Length||
           slices.Any(x=>x.Receipt is null||x.Invoice is not null||x.Order.Supplier!=slices[0].Order.Supplier))
            throw new InvalidOperationException("Select distinct, received and unbilled orders of one supplier");
        var bases=new Dictionary<int,long>();
        var parts=new List<SupplierInvoice>();
        foreach(var v in slices)
        {
            var rate=v.Order.RateBps;
            long Vat(long cents)=>checked((long)(((Int128)cents*rate+5000)/10000));
            long net=PurchaseNet(v.Order),before=bases.GetValueOrDefault(rate);
            bases[rate]=checked(before+net);
            parts.Add(new(b.Id,v.Order.Id,b.Document,net,Vat(bases[rate])-Vat(before),b.Journal));
        }
        if(parts.Sum(x=>x.Net)!=b.Net||parts.Sum(x=>x.Tax)!=b.Tax)
            throw new InvalidOperationException("Supplier totals differ from receipt values");
        return parts.ToArray();
    }
    private static IReadOnlyList<Line> BatchLines(SupplierBatch b)=>
        InvoiceLines(new(b.Id,b.Orders[0],b.Document,b.Net,b.Tax,b.Journal));

    internal SupplierBatch InvoiceReceipts(Session session,string company,string id,string document,
        IEnumerable<string> orders,long net,long tax)
    {
        company=ValidateUuid(company);id=ValidateUuid(id);
        var b=new SupplierBatch(id,document,orders.Select(x=>ValidateUuid(x)).Order(StringComparer.Ordinal).ToArray(),net,tax,"-");
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchases(session,company);
            var old=prior.FirstOrDefault(x=>x.Batch?.Id==id)?.Batch;
            if(old is not null)
            {
                if(PurchaseArchive(old with {Journal="-"})!=PurchaseArchive(b))throw new InvalidOperationException("Conflicting invoice retry");
                return old;
            }
            var slices=b.Orders.Select(key=>prior.Single(x=>x.Order.Id==key)).ToArray();
            MatchBatch(slices,b);
            if(PurchaseReferenceUsed(prior,id)||prior.Any(x=>x.Order.Supplier==slices[0].Order.Supplier&&x.Invoice?.Document==document)||
               PurchaseEvents(db,company).Count>=30000)throw new InvalidOperationException("Duplicate invoice or history limit");
            using var tx=db.BeginTransaction();var now=PurchaseNow();EnsurePurchaseAccounts(db,tx,company);
            b=b with {Journal=PostJournalInTransaction(db,tx,session,company,id,"SYNTHETIC COMBINED "+document,BatchLines(b),now)};
            AppendAudit(db,tx,company,session.UserId,BatchAction,PurchaseArchive(b),now);
            tx.Commit();return b;
        }
    }

    private static SupplierCorrection PrepareCorrection(PurchaseView v,string id,string document,int quantity,long refund,
        string? issueId,string? issueDoc)
    {
        var invoice=v.Invoice??throw new InvalidOperationException("Invoice required");
        var m=v.Order.Receipt;
        if(ValidateUuid(id)!=id)throw new ArgumentException("Correction ID");
        if(refund>0)
        {
            if(quantity!=0||refund>v.RefundDue||issueId!=null||issueDoc!=null||!StockToken(document,"SYN-RF-"))
                throw new InvalidOperationException("Invalid refund");
            return new(id,v.Order.Id,invoice.Id,document,0,0,0,0,refund,null,"-");
        }
        if(refund!=0||quantity<=0||quantity>m.Quantity-v.Returned||!StockToken(document,"SYN-CN-")||
            issueId is null||issueDoc is null||issueId==id)throw new InvalidOperationException("Invalid supplier credit");
        var issue=m with {Reference=issueId,Document=issueDoc,Quantity=quantity,From=m.To,To="-"};
        ValidateStockMove(issue);
        long net=checked(quantity*v.Order.UnitCents);
        long tax=checked((long)(((Int128)invoice.Tax*(v.Returned+quantity)+m.Quantity/2)/m.Quantity)-v.Corrections.Sum(x=>x.Tax));
        return new(id,v.Order.Id,invoice.Id,document,quantity,net,tax,Math.Min(v.Outstanding,checked(net+tax)),0,issue,"-");
    }
    private static IReadOnlyList<Line> CorrectionLines(SupplierCorrection c)
    {
        if(c.Refund>0)return [new("9196",c.Refund,0),new("9197",0,c.Refund)];
        // The atomic stock issue already debits 9193 and credits inventory.
        var lines=new List<Line>();
        if(c.Applied>0)lines.Add(new("9195",c.Applied,0));
        long due=checked(c.Net+c.Tax-c.Applied);
        if(due>0)lines.Add(new("9197",due,0));
        lines.Add(new("9193",0,c.Net));
        if(c.Tax>0)lines.Add(new("9194",0,c.Tax));
        return lines;
    }
    internal SupplierCorrection CorrectSupplier(Session session,string company,string orderId,string id,string document,
        int quantity,long refund,string? issueId=null,string? issueDoc=null)
    {
        company=ValidateUuid(company);id=ValidateUuid(id);orderId=ValidateUuid(orderId);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchases(session,company);
            var v=prior.Single(x=>x.Order.Id==orderId);
            var old=v.Corrections.SingleOrDefault(x=>x.Id==id);
            if(old is not null)
            {
                if(old.Document!=document||old.Quantity!=quantity||old.Refund!=refund||old.Issue?.Reference!=issueId||old.Issue?.Document!=issueDoc)
                    throw new InvalidOperationException("Conflicting correction retry");
                return old;
            }
            var c=PrepareCorrection(v,id,document,quantity,refund,issueId,issueDoc);
            if(PurchaseReferenceUsed(prior,id)||prior.Any(x=>x.Corrections.Any(y=>y.Document==document))||
               PurchaseEvents(db,company).Count>=30000)throw new InvalidOperationException("Correction already recorded or history full");
            if(c.Issue is {} issue)
            {
                var stock=ReadValuedStock(session,company);
                if(stock.Moves.Count>=10000||PurchaseReferenceUsed(prior,issue.Reference))throw new InvalidOperationException("Invalid return reference");
                CheckPurchaseReceiptReservation(db,company,issue,v.Order.UnitCents);
                ReplayValued([..stock.Moves,new ValuedMove(issue,v.Order.UnitCents,"-","","")]);
            }
            using var tx=db.BeginTransaction();var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            using(var cmd=db.CreateCommand())
            {
                cmd.Transaction=tx;cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,'9197')";
                cmd.Parameters.AddWithValue("$c",company);cmd.ExecuteNonQuery();
            }
            if(c.Issue is {} move)AppendValued(db,tx,session,company,move,v.Order.UnitCents,now);
            c=c with {Journal=PostJournalInTransaction(db,tx,session,company,id,"SYNTHETIC CORRECTION "+document,CorrectionLines(c),now)};
            AppendAudit(db,tx,company,session.UserId,CorrectionAction,PurchaseArchive(c),now);
            tx.Commit();return c;
        }
    }
}
