using System.Globalization;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // One full receipt and one matching invoice per synthetic order. No real VAT,
    // bank connector, supplier directory or external document import.
    internal sealed record PurchaseOrder(string Id,string Supplier,string Document,StockMove Receipt,long UnitCents,int RateBps);
    internal sealed record SupplierInvoice(string Id,string OrderId,string Document,long Net,long Tax,string Journal)
    {
        public long Gross => checked(Net+Tax);
    }
    internal sealed record SupplierPayment(string Id,string OrderId,string InvoiceId,string Document,long Amount,string Journal);
    internal sealed record PurchaseView(PurchaseOrder Order,ValuedMove? Receipt,SupplierInvoice? Invoice,
        IReadOnlyList<SupplierPayment> Payments)
    {
        public SupplierBatch? Batch {get;init;}
        public SupplierCorrection[] Corrections {get;init;}=[];
        public int Returned => Corrections.Sum(x=>x.Quantity);
        public long Balance => Invoice is null?0:checked(Invoice.Gross-Payments.Sum(x=>x.Amount)-Corrections.Sum(x=>x.Net+x.Tax-x.Refund));
        public long Outstanding => Math.Max(0,Balance);
        public long RefundDue => Math.Max(0,-Balance);
    }

    private const string OrderAction="purchase.order.v1", InvoiceAction="purchase.invoice.v1",
        PaymentAction="purchase.payment.v1";

    // The exact canonical generated JSON document bytes and their SHA256 are
    // retained in the encrypted store's existing authenticated audit chain.
    private static string PurchaseArchive<T>(T value)
    {
        var bytes=JsonSerializer.SerializeToUtf8Bytes(value);
        return Convert.ToHexString(SHA256.HashData(bytes))+" "+Convert.ToBase64String(bytes);
    }
    private static T ReadPurchaseArchive<T>(string payload) where T:class
    {
        var parts=payload.Split(' ');
        if(parts.Length!=2 || parts[1].Length>16384)throw new InvalidDataException("Malformed purchase archive");
        var bytes=Convert.FromBase64String(parts[1]);
        var value=JsonSerializer.Deserialize<T>(bytes) ?? throw new InvalidDataException("Empty purchase archive");
        if(PurchaseArchive(value)!=payload)throw new InvalidDataException("Purchase archive integrity failure");
        return value;
    }
    private static void ValidPurchaseOrder(PurchaseOrder order)
    {
        ValidateStockMove(order.Receipt);
        if(ValidateUuid(order.Id)!=order.Id || order.Id==order.Receipt.Reference ||
           !StockToken(order.Supplier,"SYN-SUP-") || !StockToken(order.Document,"SYN-PO-") ||
           order.Receipt.From!="-" || order.UnitCents is <1 or >10000000 ||
           order.RateBps is <0 or >10000)
            throw new ArgumentException("Invalid synthetic purchase order");
    }
    private static long PurchaseNet(PurchaseOrder o)=>checked(o.Receipt.Quantity*o.UnitCents);
    private static long PurchaseTax(PurchaseOrder o)=>checked((PurchaseNet(o)*o.RateBps+5000)/10000);
    private static IReadOnlyList<Line> InvoiceLines(SupplierInvoice i)
    {
        var result=new List<Line>{new("9192",i.Net,0)};
        if(i.Tax>0)result.Add(new("9194",i.Tax,0));
        result.Add(new("9195",0,i.Gross));
        return result;
    }
    private static IReadOnlyList<Line> SupplierPaymentLines(SupplierPayment p)=>
        [new("9195",p.Amount,0),new("9196",0,p.Amount)];

    private static List<(string Action,string Payload)> PurchaseEvents(SqliteConnection db,string company,SqliteTransaction? tx=null)
    {
        using var cmd=db.CreateCommand();cmd.Transaction=tx;
        cmd.CommandText="SELECT action,subject_id FROM audit_events WHERE company_id=$c AND action IN ('purchase.order.v1','purchase.invoice.v1','purchase.payment.v1','purchase.batch.v1','purchase.correction.v1') ORDER BY event_id";
        cmd.Parameters.AddWithValue("$c",company);
        using var reader=cmd.ExecuteReader();
        var result=new List<(string,string)>();
        while(reader.Read())
        {
            if(result.Count>=30000)throw new InvalidOperationException("Synthetic purchase history limit");
            result.Add((reader.GetString(0),reader.GetString(1)));
        }
        return result;
    }
    // Called by the existing valued-stock posting path: a reserved receipt
    // cannot be silently posted against a different price, lot or quantity.
    private void CheckPurchaseReceiptReservation(SqliteConnection db,string company,StockMove move,long unit,SqliteTransaction? tx=null)
    {
        foreach(var e in PurchaseEvents(db,company,tx).Where(x=>x.Action==OrderAction))
        {
            var order=ReadPurchaseArchive<PurchaseOrder>(e.Payload);
            ValidPurchaseOrder(order);
            if((order.Receipt.Reference==move.Reference || order.Receipt.Document==move.Document) &&
                (order.Receipt!=move || order.UnitCents!=unit))
                throw new InvalidOperationException("Purchase receipt differs from reserved order");
        }
    }

    private void VerifyPurchaseJournal(SqliteConnection db,Session session,string company,
        string reference,string journal,IReadOnlyList<Line> expected)
    {
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT COUNT(*) FROM journals WHERE company_id=$c AND journal_id=$j AND idempotency_key=$k AND sealed=1";
        cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$j",journal);
        cmd.Parameters.AddWithValue("$k",reference);
        if((long)cmd.ExecuteScalar()! !=1 || !Lines(session,company,journal).SequenceEqual(expected))
            throw new InvalidDataException("Purchase journal mismatch");
    }

    internal IReadOnlyList<PurchaseView> ReadPurchases(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var stock=ReadValuedStock(session,company); // includes audit and receipt journal verification
            var orders=new Dictionary<string,PurchaseView>(StringComparer.Ordinal);
            var refs=new HashSet<string>(StringComparer.Ordinal);
            var receiptRefs=new HashSet<string>(StringComparer.Ordinal);
            var orderDocs=new HashSet<string>(StringComparer.Ordinal);
            var receiptDocs=new HashSet<string>(StringComparer.Ordinal);
            var invoiceDocs=new HashSet<(string,string)>();
            var paymentDocs=new HashSet<string>(StringComparer.Ordinal);
            foreach(var e in PurchaseEvents(db,company))
            {
                if(e.Action==OrderAction)
                {
                    var o=ReadPurchaseArchive<PurchaseOrder>(e.Payload);ValidPurchaseOrder(o);
                    if(!refs.Add(o.Id)||!refs.Add(o.Receipt.Reference)||!receiptRefs.Add(o.Receipt.Reference)||
                       !orderDocs.Add(o.Document)||!receiptDocs.Add(o.Receipt.Document))
                        throw new InvalidDataException("Duplicate purchase order");
                    var receipt=stock.Moves.SingleOrDefault(x=>x.Move.Reference==o.Receipt.Reference);
                    if(receipt is not null && (receipt.Move!=o.Receipt || receipt.UnitCents!=o.UnitCents))
                        throw new InvalidDataException("Receipt differs from purchase order");
                    orders.Add(o.Id,new PurchaseView(o,receipt,null,Array.Empty<SupplierPayment>()));
                }
                else if(e.Action==BatchAction)
                {
                    var batch=ReadPurchaseArchive<SupplierBatch>(e.Payload);
                    var slices=batch.Orders.Select(id=>orders[id]).ToArray();
                    var parts=MatchBatch(slices,batch);
                    if(!refs.Add(batch.Id)||!invoiceDocs.Add((slices[0].Order.Supplier,batch.Document)))
                        throw new InvalidDataException("Duplicate combined invoice");
                    VerifyPurchaseJournal(db,session,company,batch.Id,batch.Journal,BatchLines(batch));
                    foreach(var part in parts)
                        orders[part.OrderId]=orders[part.OrderId] with {Invoice=part,Batch=batch};
                }
                else if(e.Action==CorrectionAction)
                {
                    var c=ReadPurchaseArchive<SupplierCorrection>(e.Payload);
                    var v=orders[c.OrderId];
                    var expected=PrepareCorrection(v,c.Id,c.Document,c.Quantity,c.Refund,c.Issue?.Reference,c.Issue?.Document);
                    if(!refs.Add(c.Id)||!paymentDocs.Add(c.Document)||c!= (expected with {Journal=c.Journal}))
                        throw new InvalidDataException("Invalid supplier correction");
                    if(c.Issue is {} issue)
                    {
                        var move=stock.Moves.Single(x=>x.Move.Reference==issue.Reference);
                        if(!refs.Add(issue.Reference)||move.Move!=issue||move.UnitCents!=v.Order.UnitCents)
                            throw new InvalidDataException("Return stock mismatch");
                    }
                    VerifyPurchaseJournal(db,session,company,c.Id,c.Journal,CorrectionLines(c));
                    orders[c.OrderId]=v with {Corrections=[..v.Corrections,c]};
                }
                else if(e.Action==InvoiceAction)
                {
                    var i=ReadPurchaseArchive<SupplierInvoice>(e.Payload);
                    if(!orders.TryGetValue(i.OrderId,out var v) || v.Receipt is null || v.Invoice is not null ||
                       ValidateUuid(i.Id)!=i.Id || ValidateUuid(i.Journal)!=i.Journal || !refs.Add(i.Id) ||
                       !StockToken(i.Document,"SYN-INV-") || !invoiceDocs.Add((v.Order.Supplier,i.Document)) ||
                       i.Net!=PurchaseNet(v.Order)||i.Tax!=PurchaseTax(v.Order))
                        throw new InvalidDataException("Invalid supplier invoice link");
                    VerifyPurchaseJournal(db,session,company,i.Id,i.Journal,InvoiceLines(i));
                    orders[i.OrderId]=v with {Invoice=i};
                }
                else
                {
                    var p=ReadPurchaseArchive<SupplierPayment>(e.Payload);
                    if(!orders.TryGetValue(p.OrderId,out var v) || v.Invoice is null || v.Invoice.Id!=p.InvoiceId ||
                       ValidateUuid(p.Id)!=p.Id || ValidateUuid(p.Journal)!=p.Journal || !refs.Add(p.Id) ||
                       !StockToken(p.Document,"SYN-PAY-")||!paymentDocs.Add(p.Document)||p.Amount<=0||p.Amount>v.Outstanding)
                        throw new InvalidDataException("Invalid supplier payment link");
                    VerifyPurchaseJournal(db,session,company,p.Id,p.Journal,SupplierPaymentLines(p));
                    orders[p.OrderId]=v with {Payments=v.Payments.Append(p).ToList().AsReadOnly()};
                }
            }
            return orders.Values.ToList().AsReadOnly();
        }
    }
    private static void CheckPurchasePeriod(SqliteConnection db,SqliteTransaction tx,string company,string now)
    {
        var closed=PeriodClosedThrough(db,tx,company);
        if(closed is not null && string.CompareOrdinal(now[..7],closed)<=0)
            throw new InvalidOperationException("Synthetic accounting period is closed");
    }
    private static string PurchaseNow()=>DateTimeOffset.UtcNow.ToString("O",CultureInfo.InvariantCulture);
    private static void EnsurePurchaseAccounts(SqliteConnection db,SqliteTransaction tx,string company)
    {
        foreach(var code in new[]{"9192","9194","9195","9196"})
        {
            using var cmd=db.CreateCommand();cmd.Transaction=tx;
            cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
            cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",code);
            cmd.ExecuteNonQuery();
        }
    }
    private static bool PurchaseReferenceUsed(IEnumerable<PurchaseView> prior,string id)=>
        prior.Any(x=>x.Order.Id==id||x.Order.Receipt.Reference==id||x.Invoice?.Id==id||x.Payments.Any(p=>p.Id==id)||x.Corrections.Any(c=>c.Id==id||c.Issue?.Reference==id));

    internal PurchaseOrder CreatePurchaseOrder(Session session,string company,PurchaseOrder order) =>
        CreatePurchaseOrderCore(session,company,order,null);

    private PurchaseOrder CreatePurchaseOrderCore(Session session,string company,PurchaseOrder order,PurchaseAllocation? allocation)
    {
        company=ValidateUuid(company);ValidPurchaseOrder(order);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchases(session,company);
            var existing=prior.SingleOrDefault(x=>x.Order.Id==order.Id);
            if(existing is not null)
            {
                if(existing.Order!=order)throw new InvalidOperationException("Conflicting purchase order replay");
                return existing.Order;
            }
            if(GroupEvents(db,company).Where(x=>x.Action==GroupAction).Select(x=>ReadPurchaseArchive<PurchaseGroup>(x.Payload))
                    .Any(x=>x.Id==order.Id||x.Id==order.Receipt.Reference||x.Document==order.Document)||
                PurchaseReferenceUsed(prior,order.Id)||PurchaseReferenceUsed(prior,order.Receipt.Reference)||
                prior.Any(x=>x.Order.Document==order.Document||x.Order.Receipt.Document==order.Receipt.Document)||
                ReadValuedStock(session,company).Moves.Any(x=>x.Move.Reference==order.Receipt.Reference||
                    x.Move.Reference==order.Id||x.Move.Document==order.Receipt.Document))
                throw new InvalidOperationException("Purchase reference already used");
            if(prior.Count>=10000 || PurchaseEvents(db,company).Count>=30000)throw new InvalidOperationException("Synthetic purchase limit");
            using var tx=db.BeginTransaction();var now=PurchaseNow();
            CheckPurchasePeriod(db,tx,company,now);
            AppendAudit(db,tx,company,session.UserId,OrderAction,PurchaseArchive(order),now);
            if(allocation is not null)AppendAudit(db,tx,company,session.UserId,AllocationAction,PurchaseArchive(allocation),now);
            tx.Commit();return order;
        }
    }

    internal ValuedMove ReceivePurchase(Session session,string company,string orderId)
    {
        company=ValidateUuid(company);orderId=ValidateUuid(orderId);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var order=ReadPurchases(session,company).Single(x=>x.Order.Id==orderId).Order;
            return PostValuedStock(session,company,order.Receipt,order.UnitCents);
        }
    }

    internal SupplierInvoice PostSupplierInvoice(Session session,string company,string orderId,string id,
        string document,long net,long tax)
    {
        company=ValidateUuid(company);orderId=ValidateUuid(orderId);id=ValidateUuid(id);
        if(!StockToken(document,"SYN-INV-"))throw new ArgumentException("Invalid synthetic invoice document");
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchases(session,company);var v=prior.Single(x=>x.Order.Id==orderId);
            if(v.Invoice is not null)
            {
                if(v.Batch is null&&v.Invoice.Id==id&&v.Invoice.Document==document&&v.Invoice.Net==net&&v.Invoice.Tax==tax)return v.Invoice;
                throw new InvalidOperationException("Order already invoiced");
            }
            if(v.Receipt is null||net!=PurchaseNet(v.Order)||tax!=PurchaseTax(v.Order)||
               PurchaseReferenceUsed(prior,id)||prior.Any(x=>x.Order.Supplier==v.Order.Supplier&&x.Invoice?.Document==document))
                throw new InvalidOperationException("Invoice must match the received order and unique supplier document");
            if(PurchaseEvents(db,company).Count>=30000)throw new InvalidOperationException("Purchase history limit");
            using var tx=db.BeginTransaction();var now=PurchaseNow();EnsurePurchaseAccounts(db,tx,company);
            var invoice=new SupplierInvoice(id,orderId,document,net,tax,"-");
            var journal=PostJournalInTransaction(db,tx,session,company,id,"SYNTHETIC SUPPLIER INVOICE "+document,InvoiceLines(invoice),now);
            invoice=invoice with {Journal=journal};
            AppendAudit(db,tx,company,session.UserId,InvoiceAction,PurchaseArchive(invoice),now);
            tx.Commit();return invoice;
        }
    }

    internal SupplierPayment PaySupplierInvoice(Session session,string company,string orderId,string id,string document,long amount)
    {
        company=ValidateUuid(company);orderId=ValidateUuid(orderId);id=ValidateUuid(id);
        if(!StockToken(document,"SYN-PAY-")||amount<=0)throw new ArgumentException("Invalid synthetic payment");
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchases(session,company);var v=prior.Single(x=>x.Order.Id==orderId);
            var existing=v.Payments.SingleOrDefault(x=>x.Id==id);
            if(existing is not null)
            {
                if(existing.Document!=document||existing.Amount!=amount)throw new InvalidOperationException("Conflicting supplier payment replay");
                return existing;
            }
            if(v.Invoice is null||amount>v.Outstanding||PurchaseReferenceUsed(prior,id)||
                prior.Any(x=>x.Payments.Any(p=>p.Document==document)))
                throw new InvalidOperationException("Payment exceeds open payable or duplicates a reference");
            if(PurchaseEvents(db,company).Count>=30000)throw new InvalidOperationException("Purchase history limit");
            using var tx=db.BeginTransaction();var now=PurchaseNow();
            var payment=new SupplierPayment(id,orderId,v.Invoice.Id,document,amount,"-");
            var journal=PostJournalInTransaction(db,tx,session,company,id,"SYNTHETIC SUPPLIER PAYMENT "+document,SupplierPaymentLines(payment),now);
            payment=payment with {Journal=journal};
            AppendAudit(db,tx,company,session.UserId,PaymentAction,PurchaseArchive(payment),now);
            tx.Commit();return payment;
        }
    }

    internal string ReadPurchaseDocument(Session session,string company,string reference)
    {
        company=ValidateUuid(company);reference=ValidateUuid(reference);
        foreach(var v in ReadPurchases(session,company))
        {
            if(v.Order.Id==reference)return PurchaseArchive(v.Order);
            if(v.Batch?.Id==reference)return PurchaseArchive(v.Batch);
            if(v.Invoice?.Id==reference)return PurchaseArchive(v.Invoice);
            var correction=v.Corrections.SingleOrDefault(x=>x.Id==reference);
            if(correction is not null)return PurchaseArchive(correction);
            var payment=v.Payments.SingleOrDefault(x=>x.Id==reference);
            if(payment is not null)return PurchaseArchive(payment);
        }
        throw new InvalidOperationException("Purchase document not found");
    }
}
