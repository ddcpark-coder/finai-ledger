namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record WorkOrder(string Id,string Document,StockMove[] Materials,StockMove Product,long Cost,string Journal);
    internal sealed record WorkPlan(WorkOrder Job,long Labor,long Overhead);

    // Keep v1 completion payloads byte-compatible with existing archives.
    private static IReadOnlyList<Line> WorkLines(WorkOrder job,WorkPlan? plan)
    {
        long labor=plan?.Labor??0, overhead=plan?.Overhead??0;
        if(labor is <0 or >1000000000||overhead is <0 or >1000000000||
           labor+overhead>=job.Cost||plan!=null&&PurchaseArchive(plan.Job)!=PurchaseArchive(job with {Journal="-"}))
            throw new InvalidDataException("Production allocation or plan mismatch");
        var lines=new List<Line>{new("9192",job.Cost,0),new("9193",0,job.Cost-labor-overhead)};
        if(labor>0)lines.Add(new("9198",0,labor));
        if(overhead>0)lines.Add(new("9199",0,overhead));
        return lines;
    }

    internal IReadOnlyList<WorkPlan> ReadWorkPlans(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            using var cmd=db.CreateCommand();
            cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='production.plan.v1' ORDER BY event_id";
            cmd.Parameters.AddWithValue("$c",company);
            using var reader=cmd.ExecuteReader();
            var plans=new List<WorkPlan>();
            var seen=new HashSet<string>();
            while(reader.Read())
            {
                var plan=ReadPurchaseArchive<WorkPlan>(reader.GetString(0));
                ValidateWork(plan.Job);
                WorkLines(plan.Job,plan);
                if(!seen.Add(plan.Job.Id)||!seen.Add(plan.Job.Document))
                    throw new InvalidDataException("Duplicate production plan");
                plans.Add(plan);
            }
            return plans.AsReadOnly();
        }
    }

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
            var plans=ReadWorkPlans(session,company).ToDictionary(x=>x.Job.Id);
            var cancelled=ReadCancelledWorkIds(db,company);
            if(cancelled.Any(id=>!plans.ContainsKey(id))||rows.Any(w=>cancelled.Contains(w.Id)))
                throw new InvalidDataException("Invalid production cancellation history");
            var used=new HashSet<string>();
            foreach(var w in rows)
            {
                ValidateWork(w);
                var plan=plans.GetValueOrDefault(w.Id);
                if(!used.Add(w.Document)||!used.Add(w.Id)||w.Materials.Append(w.Product).Any(m=>!used.Add(m.Reference)||moves[m.Reference].Move!=m)||
                    w.Materials.Sum(m=>checked(m.Quantity*moves[m.Reference].UnitCents))!=w.Cost-(plan?.Labor??0)-(plan?.Overhead??0)||
                    moves[w.Product.Reference].UnitCents!=w.Cost/w.Product.Quantity)
                    throw new InvalidDataException("Production links or values differ");
                VerifyPurchaseJournal(db,session,company,w.Id,w.Journal,WorkLines(w,plan));
            }
            return rows.AsReadOnly();
        }
    }

    private static HashSet<string> ReadCancelledWorkIds(Microsoft.Data.Sqlite.SqliteConnection db,string company)
    {
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action='production.cancel.v1' ORDER BY event_id";
        cmd.Parameters.AddWithValue("$c",company);
        using var reader=cmd.ExecuteReader();
        var ids=new HashSet<string>();
        while(reader.Read())
        {
            var id=reader.GetString(0);
            if(ValidateUuid(id)!=id||!ids.Add(id))
                throw new InvalidDataException("Invalid or duplicate production cancellation");
        }
        return ids;
    }

    internal IReadOnlyList<string> ReadCancelledWork(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            ReadWorkOrders(session,company);
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            return ReadCancelledWorkIds(db,company).OrderBy(x=>x,StringComparer.Ordinal).ToArray();
        }
    }

    private static bool IsWorkCancelled(Microsoft.Data.Sqlite.SqliteConnection db,string company,string id)
    {
        using var cmd=db.CreateCommand();
        cmd.CommandText="SELECT COUNT(*) FROM audit_events WHERE company_id=$c AND action='production.cancel.v1' AND subject_id=$id";
        cmd.Parameters.AddWithValue("$c",company);
        cmd.Parameters.AddWithValue("$id",id);
        return Convert.ToInt64(cmd.ExecuteScalar())>0;
    }

    internal void CancelWork(Session session,string company,string id)
    {
        company=ValidateUuid(company);id=ValidateUuid(id);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            if(!ReadWorkPlans(session,company).Any(x=>x.Job.Id==id))
                throw new InvalidOperationException("Unknown production plan");
            if(ReadWorkOrders(session,company).Any(x=>x.Id==id))
                throw new InvalidOperationException("Posted production cannot be cancelled");
            if(IsWorkCancelled(db,company,id))return;
            using var tx=db.BeginTransaction();var now=PurchaseNow();
            CheckPurchasePeriod(db,tx,company,now);
            var state=Production(db,tx,company).Jobs[id];
            if(state.Closed||state.Started>0)throw new InvalidOperationException("Close active work explicitly");
            AppendAudit(db,tx,company,session.UserId,"production.cancel.v1",id,now);
            tx.Commit();
        }
    }

    internal WorkOrder CompleteWork(Session session,string company,WorkOrder request)
        =>ProcessWork(session,company,request,null);

    internal WorkOrder PlanWork(Session session,string company,WorkOrder request,long labor,long overhead)
        =>ProcessWork(session,company,request,new WorkPlan(request,labor,overhead));

    private WorkOrder ProcessWork(Session session,string company,WorkOrder request,WorkPlan? draft)
    {
        company=ValidateUuid(company);
        var w=request with {Materials=request.Materials.ToArray(),Journal="-"};
        ValidateWork(w);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            if(IsWorkCancelled(db,company,w.Id))
                throw new InvalidOperationException("Production plan cancelled");
            var orders=ReadWorkOrders(session,company);
            var plans=ReadWorkPlans(session,company);
            var plan=plans.SingleOrDefault(x=>x.Job.Id==w.Id);
            if(plans.Any(x=>x.Job.Document==w.Document&&x.Job.Id!=w.Id))
                throw new InvalidOperationException("Work number already planned");
            if(draft!=null)
            {
                draft=draft with {Job=w};
                if(plan!=null)
                {
                    if(PurchaseArchive(plan)!=PurchaseArchive(draft))throw new InvalidOperationException("Conflicting plan");
                    return plan.Job;
                }
                if(orders.Any(x=>x.Id==w.Id))throw new InvalidOperationException("Order already posted");
                plan=draft;
            }
            var old=orders.SingleOrDefault(x=>x.Id==w.Id);
            if(old is not null)
            {
                if(PurchaseArchive(old with {Journal="-"})!=PurchaseArchive(w))throw new InvalidOperationException("Conflicting work order");
                return old;
            }
            if(plan!=null&&PurchaseArchive(plan.Job)!=PurchaseArchive(w))throw new InvalidOperationException("Plan changed");
            WorkLines(w,plan);
            var prior=ReadValuedStock(session,company);
            if(orders.Any(x=>x.Document==w.Document)||prior.Moves.Count+w.Materials.Length+1>10000||
               prior.Moves.Any(x=>Key(x.Move)==Key(w.Product)))throw new InvalidOperationException("Use a new finished lot and work order");
            var moves=w.Materials.Select(m=>new ValuedMove(m,prior.Moves.First(x=>Key(x.Move)==Key(m)).UnitCents,"-","","")).ToList();
            if(moves.Sum(x=>checked(x.UnitCents*x.Move.Quantity))!=w.Cost-(plan?.Labor??0)-(plan?.Overhead??0))throw new InvalidOperationException("Material cost changed");
            moves.Add(new(w.Product,w.Cost/w.Product.Quantity,"-","",""));
            foreach(var move in moves)CheckPurchaseReceiptReservation(db,company,move.Move,move.UnitCents);
            ReplayValued([..prior.Moves,..moves]);
            using var tx=db.BeginTransaction();var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            if(draft!=null)
            {
                var book=Production(db,tx,company);
                if(book.Jobs.Values.Any(j=>j.Plan.Job.Id==w.Id||j.Plan.Job.Document==w.Document||
                    j.Reserved&&!j.Closed&&(Key(j.Plan.Job.Product)==Key(w.Product)||
                    w.Product.Serial!="-"&&j.Plan.Job.Product.Serial==w.Product.Serial)))
                    throw new InvalidOperationException("Duplicate work number or reserved output");
                ReplayValued([..book.Stock,..moves]);
                var payload=PurchaseArchive(draft);
                ReadPurchaseArchive<WorkPlan>(payload);
                AppendAudit(db,tx,company,session.UserId,"production.plan.v1",payload,now);
                AppendAudit(db,tx,company,session.UserId,ReserveAction,w.Id,now);
                CheckCommittedStock(Production(db,tx,company));
                tx.Commit();return w;
            }
            var current=Production(db,tx,company);
            if(current.Jobs.TryGetValue(w.Id,out var stage)&&(stage.Closed||stage.Started!=0||plan==null))
                throw new InvalidOperationException("Work already advanced");
            if(plan!=null)
            {
                using var cmd=db.CreateCommand();cmd.Transaction=tx;
                cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,'9198'),($c,'9199')";
                cmd.Parameters.AddWithValue("$c",company);cmd.ExecuteNonQuery();
            }
            foreach(var move in moves)AppendValued(db,tx,session,company,move.Move,move.UnitCents,now,w.Id);
            w=w with {Journal=PostJournalInTransaction(db,tx,session,company,w.Id,"SYNTHETIC WORK "+w.Document,WorkLines(w,plan),now)};
            AppendAudit(db,tx,company,session.UserId,"production.complete.v1",PurchaseArchive(w),now);
            CheckCommittedStock(Production(db,tx,company));
            tx.Commit();return w;
        }
    }
}
