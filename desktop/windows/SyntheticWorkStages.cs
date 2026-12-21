using Microsoft.Data.Sqlite;
using System.Security.Cryptography;
using System.Text;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // Plans written by older versions do not silently acquire a reservation.
    private const string ReserveAction="production.reserve.v1", StageAction="production.stage.v1";
    internal sealed record WorkProgress(WorkPlan Plan,bool Reserved=false,int Started=0,int Finished=0,
        long Material=0,long Labor=0,long Overhead=0,long ReleasedCost=0,bool Closed=false,long Variance=0)
    {
        public long Wip=>checked(Material+Labor+Overhead-ReleasedCost-Variance);
    }
    private sealed record WorkStep(string Id,string Order,int StartTo,int FinishTo,bool Stop,string Journal);
    private sealed record StageResult(WorkProgress State,List<ValuedMove> Moves,List<Line> Lines);
    private sealed class ProductionBook
    {
        public Dictionary<string,WorkProgress> Jobs {get;}=new();
        public Dictionary<string,WorkStep> Steps {get;}=new();
        public Dictionary<StockKey,long> Held {get;}=new();
        public List<ValuedMove> Stock {get;}=new();
    }
    private static StockKey SourceKey(StockMove m)=>new(m.Sku,m.Lot,m.Serial,m.From);
    // Whole components are issued up front. Any rounding surplus stays in WIP
    // until the last unit or an explicit early close. No floating point.
    private static long Used(long total,int units,int target)=>checked((total*units+target-1)/target);
    private static StageResult CalculateStage(WorkProgress old,WorkStep step,Dictionary<CostKey,long> costs)
    {
        var p=old.Plan;var job=p.Job;int n=job.Product.Quantity;
        int a=step.StartTo,b=step.FinishTo;
        if(!old.Reserved||old.Closed||a<old.Started||b<old.Finished||a>n||b>a||
           (step.Stop ? a!=old.Started||b!=old.Finished||a==0 : a==old.Started&&b==old.Finished))
            throw new InvalidOperationException("Neveljavna faza proizvodnje.");
        var moves=new List<ValuedMove>();var lines=new List<Line>();
        void Move(StockMove source,int qty,long unit,int index)
        {
            if(qty==0)return;
            var bytes=SHA256.HashData(Encoding.ASCII.GetBytes(step.Id+"/"+index.ToString(System.Globalization.CultureInfo.InvariantCulture)));
            var m=source with {Quantity=qty,Reference=new Guid(bytes.AsSpan(0,16)).ToString("D"),
                Document="SYN-DOC-"+Convert.ToHexString(bytes.AsSpan(0,16))};
            moves.Add(new(m,unit,"-","",""));
        }
        long material=0;
        for(int i=0;i<job.Materials.Length;i++)
        {
            var m=job.Materials[i];var unit=costs[Key(m)];
            int qty=checked((int)(Used(m.Quantity,a,n)-Used(m.Quantity,old.Started,n)));
            Move(m,qty,unit,i);
            material=checked(material+unit*qty);
        }
        long labor=Used(p.Labor,a,n)-old.Labor,overhead=Used(p.Overhead,a,n)-old.Overhead;
        long incurred=checked(material+labor+overhead);
        long unitCost=job.Cost/n,output=checked((b-old.Finished)*unitCost);
        Move(job.Product,b-old.Finished,unitCost,job.Materials.Length);
        if(incurred>0)lines.Add(new("9200",incurred,0));
        if(material>0)lines.Add(new("9193",0,material));
        if(labor>0)lines.Add(new("9198",0,labor));
        if(overhead>0)lines.Add(new("9199",0,overhead));
        if(output>0){lines.Add(new("9192",output,0));lines.Add(new("9200",0,output));}
        long variance=step.Stop?old.Wip:0;
        if(variance>0){lines.Add(new("9201",variance,0));lines.Add(new("9200",0,variance));}
        var next=old with {Started=a,Finished=b,Material=checked(old.Material+material),Labor=old.Labor+labor,
            Overhead=old.Overhead+overhead,ReleasedCost=checked(old.ReleasedCost+output),Closed=step.Stop||b==n,Variance=variance};
        if(next.Wip<0||next.Closed&&next.Wip!=0)throw new InvalidOperationException("Unreconciled WIP");
        return new(next,moves,lines);
    }

    // Rebuild commitments inside the same SQLite write transaction as the issue.
    // Read-side reconciliation also verifies every linked journal after restore.
    private ProductionBook Production(SqliteConnection db,SqliteTransaction? tx,string company,Session? verify=null)
    {
        var book=new ProductionBook();
        var events=new List<(string Action,string Payload)>();
        using(var cmd=db.CreateCommand())
        {
            cmd.Transaction=tx;
            cmd.CommandText="SELECT action,subject_id FROM audit_events WHERE company_id=$c AND (action LIKE 'production.%' OR action='stock.value.v1') ORDER BY event_id";
            cmd.Parameters.AddWithValue("$c",company);
            using var r=cmd.ExecuteReader();
            while(r.Read())events.Add((r.GetString(0),r.GetString(1)));
        }
        var moves=new Dictionary<string,ValuedMove>();var costs=new Dictionary<CostKey,long>();
        foreach(var (action,data) in events)
        {
            switch(action)
            {
                case "stock.value.v1":
                    var v=ParseValued(data);book.Stock.Add(v);moves.Add(v.Move.Reference,v);
                    costs.TryAdd(Key(v.Move),v.UnitCents);break;
                case "production.plan.v1":
                    var p=ReadPurchaseArchive<WorkPlan>(data);ValidateWork(p.Job);WorkLines(p.Job,p);
                    book.Jobs.Add(p.Job.Id,new(p));break;
                case ReserveAction:
                    var plan=book.Jobs[data];
                    if(plan.Reserved||plan.Closed)throw new InvalidDataException("Invalid reservation");
                    book.Jobs[data]=plan with {Reserved=true};break;
                case "production.cancel.v1":
                    var cancelled=book.Jobs[data];
                    if(cancelled.Started>0||cancelled.Closed)throw new InvalidDataException("Invalid cancellation");
                    book.Jobs[data]=cancelled with {Closed=true};break;
                case "production.complete.v1":
                    var done=ReadPurchaseArchive<WorkOrder>(data);
                    if(book.Jobs.TryGetValue(done.Id,out var planned))
                    {
                        if(planned.Started>0||planned.Closed)throw new InvalidDataException("Duplicate completion");
                        var t=planned.Plan;
                        book.Jobs[done.Id]=planned with {Closed=true,Started=done.Product.Quantity,Finished=done.Product.Quantity,
                            Labor=t.Labor,Overhead=t.Overhead,Material=done.Cost-t.Labor-t.Overhead,ReleasedCost=done.Cost};
                    }
                    break;
                case StageAction:
                    var step=ReadPurchaseArchive<WorkStep>(data);book.Steps.Add(step.Id,step);
                    var result=CalculateStage(book.Jobs[step.Order],step,costs);
                    foreach(var expected in result.Moves)
                        if(!moves.TryGetValue(expected.Move.Reference,out var saved)||expected.Move!=saved.Move||expected.UnitCents!=saved.UnitCents)
                            throw new InvalidDataException("Production movement mismatch");
                    if(result.Lines.Count==0&&step.Journal!="-")throw new InvalidDataException("Unexpected posting");
                    if(verify!=null&&result.Lines.Count>0)VerifyPurchaseJournal(db,verify,company,step.Id,step.Journal,result.Lines);
                    book.Jobs[step.Order]=result.State;break;
                default:throw new InvalidDataException("Unsupported production event");
            }
        }
        foreach(var state in book.Jobs.Values.Where(j=>j.Reserved&&!j.Closed))
        foreach(var m in state.Plan.Job.Materials)
        {
            var key=SourceKey(m);
            book.Held[key]=checked(book.Held.GetValueOrDefault(key)+m.Quantity-Used(m.Quantity,state.Started,state.Plan.Job.Product.Quantity));
        }
        return book;
    }

    private static void CheckCommittedStock(ProductionBook book,ValuedMove? extra=null)
    {
        if(extra!=null)book.Stock.Add(extra);
        if(book.Stock.Count>10000)throw new InvalidOperationException("Synthetic stock history limit");
        var balances=ReplayValued(book.Stock).Balances.ToDictionary(x=>new StockKey(x.Stock.Sku,x.Stock.Lot,x.Stock.Serial,x.Stock.Warehouse),x=>x.Stock.Quantity);
        if(book.Held.Any(k=>balances.GetValueOrDefault(k.Key)<k.Value))
            throw new InvalidOperationException("Zaloga je rezervirana za proizvodnjo.");
    }

    internal IReadOnlyList<WorkProgress> ReadProduction(Session session,string company)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            ReadWorkOrders(session,company);
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var book=Production(db,null,company,session);CheckCommittedStock(book);
            return book.Jobs.Values.ToArray();
        }
    }

    internal void StageWork(Session session,string company,string order,string key,int startTo,int finishTo,bool stop=false)
    {
        company=ValidateUuid(company);order=ValidateUuid(order);key=ValidateUuid(key);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            ReadProduction(session,company);
            using var tx=db.BeginTransaction();
            var book=Production(db,tx,company);
            var step=new WorkStep(key,order,startTo,finishTo,stop,"-");
            if(book.Steps.TryGetValue(key,out var prior))
            {
                if((prior with {Journal="-"})!=step)throw new InvalidOperationException("Conflicting phase retry");
                return;
            }
            if(!book.Jobs.TryGetValue(order,out var state))throw new InvalidOperationException("Unknown plan");
            var costs=book.Stock.GroupBy(x=>Key(x.Move)).ToDictionary(g=>g.Key,g=>g.First().UnitCents);
            var result=CalculateStage(state,step,costs);
            var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            foreach(var move in result.Moves)
            {
                // Check reserved purchase references before any posting.
                CheckPurchaseReceiptReservation(db,company,move.Move,move.UnitCents,tx);
                AppendValued(db,tx,session,company,move.Move,move.UnitCents,now,order);
            }
            if(result.Lines.Count>0)
            {
                using var cmd=db.CreateCommand();cmd.Transaction=tx;
                cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,'9198'),($c,'9199'),($c,'9200'),($c,'9201')";
                cmd.Parameters.AddWithValue("$c",company);cmd.ExecuteNonQuery();
                step=step with {Journal=PostJournalInTransaction(db,tx,session,company,key,"SYNTHETIC PHASE "+state.Plan.Job.Document,result.Lines,now)};
            }
            AppendAudit(db,tx,company,session.UserId,StageAction,PurchaseArchive(step),now);
            CheckCommittedStock(Production(db,tx,company));
            tx.Commit();
        }
    }
}
