using System.Security.Cryptography;
using System.Text;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // A group is a real multi-line order. Each partial receipt reserves a
    // quantity in the group and creates one existing v1 purchase slice.
    // The slice uses exactly the existing stock, invoice, payable and GL path.
    internal sealed record PurchaseLine(string Id,string Sku,string Lot,string Warehouse,int Quantity,long UnitCents,int RateBps);
    internal sealed record PurchaseGroup(string Id,string Supplier,string Document,PurchaseLine[] Lines);
    internal sealed record PurchaseAllocation(string GroupId,string LineId,string SliceId);
    internal sealed record PurchaseGroupView(PurchaseGroup Group,IReadOnlyList<(PurchaseAllocation Allocation,PurchaseView Slice)> Slices)
    {
        public int Reserved(string line)=>Slices.Where(x=>x.Allocation.LineId==line).Sum(x=>x.Slice.Order.Receipt.Quantity);
        public int Received(string line)=>Slices.Where(x=>x.Allocation.LineId==line && x.Slice.Receipt is not null).Sum(x=>x.Slice.Order.Receipt.Quantity);
    }
    private const string GroupAction="purchase.group.v1",AllocationAction="purchase.allocation.v1",AttachmentAction="purchase.attachment.v1";
    internal sealed record PurchaseAttachment(string Id,string SourceId,string Name,string Hash,string Base64);

    private static void ValidateGroup(PurchaseGroup group)
    {
        if(ValidateUuid(group.Id)!=group.Id||!StockToken(group.Supplier,"SYN-SUP-")||
           !StockToken(group.Document,"SYN-PO-")||group.Lines is null||group.Lines.Length is <1 or >20||
           group.Lines.Select(x=>x.Id).Distinct().Count()!=group.Lines.Length)
            throw new ArgumentException("Invalid multi-line synthetic purchase");
        foreach(var line in group.Lines)
        {
            if(line.Id==group.Id||ValidateUuid(line.Id)!=line.Id)throw new ArgumentException("Invalid line ID");
            ValidPurchaseOrder(new(group.Id,group.Supplier,group.Document,
                new(line.Id,line.Sku,line.Lot,"-","-",line.Warehouse,line.Quantity,"SYN-DOC-VALIDATE"),
                line.UnitCents,line.RateBps));
        }
    }

    private static List<(string Action,string Payload)> GroupEvents(SqliteConnection db,string company)
    {
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT action,subject_id FROM audit_events WHERE company_id=$c AND action IN ('purchase.group.v1','purchase.allocation.v1','purchase.attachment.v1') ORDER BY event_id";
        cmd.Parameters.AddWithValue("$c",company);
        using var reader=cmd.ExecuteReader();
        var rows=new List<(string,string)>();
        while(reader.Read())
        {
            if(rows.Count>=10000)throw new InvalidOperationException("Synthetic group history limit");
            rows.Add((reader.GetString(0),reader.GetString(1)));
        }
        return rows;
    }
    internal IReadOnlyList<PurchaseGroupView> ReadPurchaseGroups(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var prior=ReadPurchases(session,company).ToDictionary(x=>x.Order.Id);
            var groups=new Dictionary<string,PurchaseGroupView>();
            var usedSlices=new HashSet<string>();
            var documents=new HashSet<string>();
            foreach(var e in GroupEvents(db,company))
            {
                if(e.Action==GroupAction)
                {
                    var g=ReadPurchaseArchive<PurchaseGroup>(e.Payload);ValidateGroup(g);
                    if(!documents.Add(g.Document)||prior.ContainsKey(g.Id)||!groups.TryAdd(g.Id,new(g,Array.Empty<(PurchaseAllocation,PurchaseView)>())))
                        throw new InvalidDataException("Duplicate group");
                }
                else if(e.Action==AllocationAction)
                {
                    var a=ReadPurchaseArchive<PurchaseAllocation>(e.Payload);
                    if(!groups.TryGetValue(a.GroupId,out var g)||!prior.TryGetValue(a.SliceId,out var slice)||!usedSlices.Add(a.SliceId))
                        throw new InvalidDataException("Invalid purchase allocation");
                    var line=g.Group.Lines.SingleOrDefault(x=>x.Id==a.LineId);
                    var o=slice.Order;var m=o.Receipt;
                    if(line is null||o.Supplier!=g.Group.Supplier||m.Sku!=line.Sku||m.Lot!=line.Lot||m.To!=line.Warehouse||
                        m.Serial!="-"||o.UnitCents!=line.UnitCents||o.RateBps!=line.RateBps||
                        m.Quantity>line.Quantity-g.Reserved(line.Id))
                        throw new InvalidDataException("Purchase allocation mismatch");
                    groups[a.GroupId]=g with {Slices=g.Slices.Append((a,slice)).ToList().AsReadOnly()};
                }
            }
            return groups.Values.ToList().AsReadOnly();
        }
    }
    internal PurchaseGroup CreatePurchaseGroup(Session session,string company,PurchaseGroup group)
    {
        company=ValidateUuid(company);ValidateGroup(group);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var groups=ReadPurchaseGroups(session,company);
            var prior=groups.SingleOrDefault(x=>x.Group.Id==group.Id);
            if(prior is not null)
            {
                if(PurchaseArchive(prior.Group)!=PurchaseArchive(group))throw new InvalidOperationException("Conflicting group replay");
                return prior.Group;
            }
            if(groups.Any(x=>x.Group.Document==group.Document)||PurchaseReferenceUsed(ReadPurchases(session,company),group.Id)||ReadPurchases(session,company).Any(x=>x.Order.Document==group.Document))
                throw new InvalidOperationException("Duplicate purchase group");
            if(GroupEvents(db,company).Count>=10000)throw new InvalidOperationException("Synthetic group history limit");
            using var tx=db.BeginTransaction();var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            AppendAudit(db,tx,company,session.UserId,GroupAction,PurchaseArchive(group),now);
            tx.Commit();return group;
        }
    }
    internal PurchaseOrder ReservePurchaseSlice(Session session,string company,string groupId,string lineId,string sliceId,string receiptId,
        string sliceDocument,string receiptDocument,int quantity)
    {
        company=ValidateUuid(company);groupId=ValidateUuid(groupId);lineId=ValidateUuid(lineId);
        sliceId=ValidateUuid(sliceId);receiptId=ValidateUuid(receiptId);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var groups=ReadPurchaseGroups(session,company);
            var group=groups.Single(x=>x.Group.Id==groupId);
            var line=group.Group.Lines.Single(x=>x.Id==lineId);
            var order=new PurchaseOrder(sliceId,group.Group.Supplier,sliceDocument,
                new(receiptId,line.Sku,line.Lot,"-","-",line.Warehouse,quantity,receiptDocument),line.UnitCents,line.RateBps);
            ValidPurchaseOrder(order);
            var existing=group.Slices.SingleOrDefault(x=>x.Allocation.SliceId==sliceId);
            if(existing.Slice is not null)
            {
                if(existing.Allocation.LineId!=lineId||existing.Slice.Order!=order)throw new InvalidOperationException("Conflicting allocation replay");
                return existing.Slice.Order;
            }
            if(quantity>line.Quantity-group.Reserved(lineId)||groups.Any(x=>x.Group.Id==sliceId||x.Group.Document==sliceDocument)||
               ReadPurchases(session,company).Any(x=>x.Order.Id==sliceId)||GroupEvents(db,company).Count>=10000)
                throw new InvalidOperationException("Quantity exceeds unreserved order balance or reference already used");
            return CreatePurchaseOrderCore(session,company,order,new(groupId,lineId,sliceId));
        }
    }
    private static bool ValidAttachment(PurchaseAttachment a)
    {
        if(ValidateUuid(a.Id)!=a.Id||ValidateUuid(a.SourceId)!=a.SourceId||!StockToken(a.Name,"SYN-DOC-")||a.Base64.Length>11000)return false;
        var bytes=Convert.FromBase64String(a.Base64);
        if(bytes.Length is <1 or >6000||Convert.ToBase64String(bytes)!=a.Base64||Convert.ToHexString(SHA256.HashData(bytes))!=a.Hash)return false;
        var content=new UTF8Encoding(false,true).GetString(bytes);
        return content.StartsWith("FINAI SYNTHETIC QA\n",StringComparison.Ordinal)&&!content.Contains('\0');
    }
    internal IReadOnlyList<PurchaseAttachment> ReadPurchaseAttachments(Session session,string company,string sourceId)
    {
        company=ValidateUuid(company);sourceId=ValidateUuid(sourceId);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var sources=ReadPurchases(session,company).SelectMany(x=>new[]{x.Order.Id,x.Receipt?.Move.Reference,x.Invoice?.Id}.Concat(x.Payments.Select(p=>p.Id)).Concat(x.Corrections.Select(c=>c.Id)))
                .Concat(ReadPurchaseGroups(session,company).Select(x=>x.Group.Id)).ToHashSet();
            if(!sources.Contains(sourceId))throw new InvalidOperationException("Unknown purchase source");
            var rows=new List<PurchaseAttachment>();var ids=new HashSet<string>();
            foreach(var e in GroupEvents(db,company).Where(x=>x.Action==AttachmentAction))
            {
                var a=ReadPurchaseArchive<PurchaseAttachment>(e.Payload);
                if(!ValidAttachment(a)||!ids.Add(a.Id)||!sources.Contains(a.SourceId))throw new InvalidDataException("Attachment integrity or link failure");
                if(a.SourceId==sourceId)rows.Add(a);
            }
            return rows.AsReadOnly();
        }
    }
    internal PurchaseAttachment ImportPurchaseAttachment(Session session,string company,string sourceId,string id,string name,byte[] content)
    {
        company=ValidateUuid(company);sourceId=ValidateUuid(sourceId);id=ValidateUuid(id);
        if(content.Length is <1 or >6000)throw new ArgumentException("Synthetic attachment size limit");
        var attachment=new PurchaseAttachment(id,sourceId,name,Convert.ToHexString(SHA256.HashData(content)),Convert.ToBase64String(content));
        if(!ValidAttachment(attachment))throw new ArgumentException("Only bounded explicitly marked synthetic UTF-8 documents are supported");
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var prior=ReadPurchaseAttachments(session,company,sourceId);
            var existing=prior.SingleOrDefault(x=>x.Id==id);
            if(existing is not null)
            {
                if(existing!=attachment)throw new InvalidOperationException("Conflicting attachment replay");
                return existing;
            }
            var events=GroupEvents(db,company);
            if(events.Count>=10000||events.Where(x=>x.Action==AttachmentAction).Select(x=>ReadPurchaseArchive<PurchaseAttachment>(x.Payload))
                .Any(x=>x.Id==id||(x.SourceId==sourceId&&x.Name==name)))throw new InvalidOperationException("Duplicate attachment");
            using var tx=db.BeginTransaction();var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            AppendAudit(db,tx,company,session.UserId,AttachmentAction,PurchaseArchive(attachment),now);
            tx.Commit();return attachment;
        }
    }
}
