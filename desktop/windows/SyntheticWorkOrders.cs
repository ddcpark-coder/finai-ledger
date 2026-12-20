namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record WorkOrder(string Id,string Document,StockMove[] Materials,StockMove Product,long Cost,string Journal);
    private static IReadOnlyList<Line> WorkLines(long cost)=>[new("9192",cost,0),new("9193",0,cost)];

    private static void ValidateWork(WorkOrder w)
    {
        if(ValidateUuid(w.Id)!=w.Id||!StockToken(w.Document,"SYN-WO-")||w.Materials.Length is <1 or >16||
           w.Product.From!="-"||w.Materials.Any(m=>m.To!="-"||m.Sku==w.Product.Sku)||
           w.Materials.Append(w.Product).Select(x=>x.Reference).Append(w.Id).Distinct().Count()!=w.Materials.Length+2||
           w.Product.Quantity<=0||w.Cost<=0||w.Cost%w.Product.Quantity!=0||w.Cost/w.Product.Quantity>10000000)
            throw new InvalidOperationException("Invalid bill of materials or fractional unit cost");
        foreach(var move in w.Materials.Append(w.Product))ValidateStockMove(move);
    }

    internal IReadOnlyList<WorkOrder> ReadWorkOrders(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var moves=ReadValuedStock(session,company).Moves.ToDictionary(x=>x.Move.Reference);
            var rows=new List<WorkOrder>();
            using(var cmd=db.CreateCommand())
            {
                cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='production.complete.v1' ORDER BY event_id";
                cmd.Parameters.AddWithValue("$c",company);
                using var reader=cmd.ExecuteReader();
                while(reader.Read())rows.Add(ReadPurchaseArchive<WorkOrder>(reader.GetString(0)));
            }
            var used=new HashSet<string>();
            foreach(var w in rows)
            {
                ValidateWork(w);
                if(!used.Add(w.Document)||!used.Add(w.Id)||w.Materials.Append(w.Product).Any(m=>!used.Add(m.Reference)||moves[m.Reference].Move!=m)||
                    w.Materials.Sum(m=>checked(m.Quantity*moves[m.Reference].UnitCents))!=w.Cost||
                    moves[w.Product.Reference].UnitCents!=w.Cost/w.Product.Quantity)
                    throw new InvalidDataException("Production links or values differ");
                VerifyPurchaseJournal(db,session,company,w.Id,w.Journal,WorkLines(w.Cost));
            }
            return rows.AsReadOnly();
        }
    }

    internal WorkOrder CompleteWork(Session session,string company,WorkOrder request)
    {
        company=ValidateUuid(company);
        var w=request with {Materials=request.Materials.ToArray(),Journal="-"};
        ValidateWork(w);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var orders=ReadWorkOrders(session,company);
            var old=orders.SingleOrDefault(x=>x.Id==w.Id);
            if(old is not null)
            {
                if(PurchaseArchive(old with {Journal="-"})!=PurchaseArchive(w))throw new InvalidOperationException("Conflicting work order");
                return old;
            }
            var prior=ReadValuedStock(session,company);
            if(orders.Any(x=>x.Document==w.Document)||prior.Moves.Count+w.Materials.Length+1>10000||
               prior.Moves.Any(x=>Key(x.Move)==Key(w.Product)))throw new InvalidOperationException("Use a new finished lot and work order");
            var moves=w.Materials.Select(m=>new ValuedMove(m,prior.Moves.First(x=>Key(x.Move)==Key(m)).UnitCents,"-","","")).ToList();
            if(moves.Sum(x=>checked(x.UnitCents*x.Move.Quantity))!=w.Cost)throw new InvalidOperationException("Material cost changed");
            moves.Add(new(w.Product,w.Cost/w.Product.Quantity,"-","",""));
            foreach(var move in moves)CheckPurchaseReceiptReservation(db,company,move.Move,move.UnitCents);
            ReplayValued([..prior.Moves,..moves]);
            using var tx=db.BeginTransaction();var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            foreach(var move in moves)AppendValued(db,tx,session,company,move.Move,move.UnitCents,now);
            w=w with {Journal=PostJournalInTransaction(db,tx,session,company,w.Id,"SYNTHETIC WORK "+w.Document,WorkLines(w.Cost),now)};
            AppendAudit(db,tx,company,session.UserId,"production.complete.v1",PurchaseArchive(w),now);
            tx.Commit();return w;
        }
    }
}
