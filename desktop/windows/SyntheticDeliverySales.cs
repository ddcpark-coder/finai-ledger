using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // One immutable draft -> accepted customer order -> valued dispatches ->
    // invoices per dispatch -> settlements per invoice. No implicit purchase.
    private const string SaleFlow="sale.flow.v1", SaleHold="sale.flow.key.v1";
    internal sealed record SaleStep(string Id,string Draft,string Kind,string Document,string Parent,
        string Customer,int Rate,int Units,long Amount,StockMove? Issue=null,string Journal="-");
    internal sealed record DispatchBook(string Draft,string Sku,int Quantity,long Price,SaleStep[] Steps)
    {
        public int Shipped=>Steps.Where(s=>s.Kind=="ship").Sum(s=>s.Units);
        public int Invoiced=>Steps.Where(s=>s.Kind=="invoice").Sum(Counted);
        private int Counted(SaleStep bill)=>Steps.Any(x=>x.Kind=="void"&&x.Parent==bill.Id)?0:bill.Units;
        public StockMove Receipt(SaleStep note,string id,string doc,int units)
        {
            var move=Origin(note);
            return move with {From="-",To=move.From,Reference=ReturnKey(move,id),Document=doc,Quantity=units};
        }
        // Each advance retains its own rounded tax basis. Apply oldest first.
        public Dictionary<string,long> Deposits()
        {
            var amounts=new Dictionary<string,long>();
            foreach(var step in Steps)
            {
                if(step.Kind=="advance")amounts.Add(step.Id,step.Amount);
                if(step.Kind=="release")amounts[step.Parent]-=step.Amount;
                if(step.Kind=="apply")
                {
                    long due=step.Amount;
                    foreach(var payment in amounts.Keys.ToArray())
                    {
                        long used=Math.Min(due,amounts[payment]);
                        amounts[payment]-=used;
                        due-=used;
                        if(due==0)break;
                    }
                    if(due!=0)throw new InvalidDataException("Neusklajen avans.");
                }
            }
            return amounts;
        }
        public bool AcceptsDeposit(long amount,int rate)=>amount>0&&Shipped==0&&amount<=Gross(Quantity,rate)-Advance;
        public bool CanMatch(SaleStep source,long amount,bool incoming)=>
            (incoming?source.Kind is "pay" or "advance":source.Kind is "refund" or "release")&&
            amount==source.Amount&&!Steps.Any(x=>x.Kind=="bank"&&x.Parent==source.Id);
        public long Outstanding=>Steps.Where(s=>s.Kind=="invoice").Sum(Remaining);
        public long Advance=>Steps.Where(s=>s.Kind=="advance").Sum(s=>s.Amount)
            -Steps.Where(s=>s.Kind is "apply" or "release").Sum(s=>s.Amount);
        public int Creditable(SaleStep invoice)=>invoice.Units-Steps.Where(x=>x.Parent==invoice.Id&&
            (x.Kind is "credit" or "void")).Sum(x=>x.Units);
        public long Gross(int units,int rate)
        {
            long net=checked(Price*units);
            return checked(net+(net*rate+5000)/10000);
        }
        // Reverse the original rounded total, even for many one-unit notes.
        public long CreditAmount(SaleStep invoice,int units)
        {
            int left=Creditable(invoice);
            return units>0&&units<=left?Gross(left,invoice.Rate)-Gross(left-units,invoice.Rate):0;
        }
        public long Remaining(SaleStep source)=>source.Kind switch {
            "order"=>Quantity-Shipped,
            "ship"=>source.Units-Steps.Where(x=>x.Parent==source.Id).Sum(Counted),
            "credit"=>source.Units-Steps.Where(x=>x.Parent==source.Id).Sum(x=>x.Units),
            "invoice"=>source.Amount-Steps.Where(x=>x.Parent==source.Id).Sum(x=>x.Kind=="refund"?-x.Amount:x.Amount),
            "advance"=>Deposits()[source.Id],
            _=>0};
        public StockMove Origin(SaleStep note)
        {
            var invoice=Steps.Single(x=>x.Id==note.Parent);
            return Steps.Single(x=>x.Id==invoice.Parent).Issue!;
        }
    }

    private static string ReturnKey(StockMove outbound,string noteId)=>
        AdvanceKey(outbound.Serial=="-"?noteId:outbound.Reference,true);

    private static IReadOnlyList<Line> AdjustSale(DispatchBook book,SaleStep e,SaleStep parent,long left)
    {
        if(e.Kind=="return"&&parent.Kind=="credit"&&e.Units>0&&e.Units<=left&&e.Issue is {} receipt)
        {
            var outbound=book.Origin(parent);
            ValidateStockMove(receipt);
            if(receipt==(outbound with {From="-",To=outbound.From,Reference=ReturnKey(outbound,e.Id),
                Document=e.Document,Quantity=e.Units})&&e.Amount>0)
                return [new("9192",e.Amount,0),new("9193",0,e.Amount)];
        }
        if(e.Issue!=null)throw new InvalidOperationException("Neveljavna vrnitev na LOT.");
        if(parent.Kind=="invoice"&&(e.Kind is "credit" or "void")&&e.Units>0&&
            e.Amount>0&&e.Amount==book.CreditAmount(parent,e.Units)&&
            (e.Kind=="credit"?StockToken(e.Document,"SYN-CN-"):
              StockToken(e.Document,"SYN-VOID-")&&e.Units==parent.Units&&!book.Steps.Any(x=>x.Parent==parent.Id)))
        {
            long net=checked(book.Price*e.Units);
            var lines=new List<Line>{new("9105",net,0),new("9104",0,e.Amount)};
            if(e.Amount>net)lines.Add(new("9106",e.Amount-net,0));
            return lines;
        }
        if(e.Units==0&&e.Amount>0)
        {
            if(e.Kind=="refund"&&parent.Kind=="invoice"&&e.Amount<=-left&&StockToken(e.Document,"SYN-REF-"))
                return [new("9104",e.Amount,0),new("9108",0,e.Amount)];
            bool receive=e.Kind=="advance"&&parent.Kind=="order"&&book.AcceptsDeposit(e.Amount,e.Rate)&&StockToken(e.Document,"SYN-ADV-");
            bool apply=e.Kind=="apply"&&parent.Kind=="invoice"&&e.Amount<=left&&StockToken(e.Document,"SYN-USE-");
            bool release=e.Kind=="release"&&parent.Kind=="advance"&&e.Amount<=left&&StockToken(e.Document,"SYN-REL-");
            if(receive||((apply||release)&&e.Amount<=book.Advance))
            {
                long Net(long gross)=>checked((gross*10000+(10000+e.Rate)/2)/(10000+e.Rate));
                long net=Net(e.Amount);
                if(release)net=Net(left)-Net(left-e.Amount);
                if(apply)
                {
                    var balances=book.Deposits();
                    long due=e.Amount;
                    net=0;
                    foreach(var payment in book.Steps.Where(x=>x.Kind=="advance"))
                    {
                        long balance=balances[payment.Id];
                        long used=Math.Min(balance,due);
                        net+=Net(balance)-Net(balance-used);
                        due-=used;
                        if(due==0)break;
                    }
                    if(due!=0)throw new InvalidOperationException("Neusklajena poraba avansa.");
                }
                long vat=e.Amount-net;
                var lines=new List<Line>{receive?new("9108",e.Amount,0):new(apply?"9104":"9108",0,e.Amount)};
                if(net>0)lines.Add(receive?new("9109",0,net):new("9109",net,0));
                if(vat>0)lines.Add(receive?new("9106",0,vat):new("9106",vat,0));
                return lines;
            }
        }
        throw new InvalidOperationException("Neveljavna povezava, količina ali znesek.");
    }

    private static IReadOnlyList<Line> SalesLines(DispatchBook book,SaleStep e)
    {
        if(ValidateUuid(e.Id)!=e.Id||e.Draft!=book.Draft||e.Id==book.Draft||e.Id==AdvanceKey(e.Draft,false)||
            !StockToken(e.Customer,"SYN-CUST-")||e.Rate is not (0 or 950 or 2200))
            throw new InvalidOperationException("Neveljavna prodajna listina.");
        if(e.Kind=="order")
        {
            if(book.Steps.Length!=0||e.Parent!=book.Draft||!StockToken(e.Document,"SYN-SO-")||
                e.Amount!=0||e.Units!=book.Quantity||e.Issue!=null||e.Journal!="-")
                throw new InvalidOperationException("Naročilo ni veljavno.");
            return [];
        }
        var parent=book.Steps.Single(x=>x.Id==e.Parent);
        if(e.Customer!=parent.Customer||e.Rate!=parent.Rate)throw new InvalidOperationException("Neskladen kupec ali DDV.");
        long left=book.Remaining(parent);
        if(e.Kind=="ship"&&parent.Kind=="order"&&e.Issue is {} move&&e.Units>0&&e.Units<=left&&
           e.Amount==0&&move.Reference==e.Id&&move.Document==e.Document&&move.To=="-"&&
           move.Sku==book.Sku&&move.Quantity==e.Units)
        {
            ValidateStockMove(move);
            return []; // AppendValued books the inventory issue and expense.
        }
        // Evidence against an existing journal only. One company-wide statement line,
        // one settlement. Never create a second cash posting from reconciliation.
        if(e.Kind=="bank"&&e.Issue==null&&e.Journal=="-"&&e.Units==0&&
           e.Document.StartsWith("SYN-BANK-",StringComparison.Ordinal)&&e.Document.Length==21&&
           e.Document[9..].All(char.IsAsciiDigit)&&e.Document[9..]!="000000000000"&&
           book.CanMatch(parent,e.Amount,parent.Kind is "pay" or "advance"))
            return [];
        if(e.Kind=="return")return AdjustSale(book,e,parent,left);
        if(e.Issue!=null)throw new InvalidOperationException("Neveljavna dobava.");
        if(e.Kind=="invoice"&&parent.Kind=="ship"&&e.Units>0&&e.Units<=left&&StockToken(e.Document,"SYN-INV-"))
        {
            long net=checked(book.Price*e.Units);
            long vat=checked((net*e.Rate+5000)/10000);
            if(e.Amount!=net+vat)throw new InvalidOperationException("Napačna vrednost računa.");
            var lines=new List<Line>{new("9104",e.Amount,0),new("9105",0,net)};
            if(vat>0)lines.Add(new("9106",0,vat));
            return lines;
        }
        if(e.Kind=="pay"&&parent.Kind=="invoice"&&e.Units==0&&e.Amount>0&&e.Amount<=left&&StockToken(e.Document,"SYN-PAY-"))
            return SettlementEntries(e.Amount);
        return AdjustSale(book,e,parent,left);
    }

    private static List<SaleStep> FlowEvents(SqliteConnection db,SqliteTransaction? tx,string company)
    {
        using var cmd=db.CreateCommand();cmd.Transaction=tx;
        cmd.CommandText="SELECT subject_id FROM audit_events WHERE company_id=$c AND action=$a ORDER BY event_id";
        cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",SaleFlow);
        using var reader=cmd.ExecuteReader();
        var rows=new List<SaleStep>();
        while(reader.Read())rows.Add(ReadPurchaseArchive<SaleStep>(reader.GetString(0)));
        return rows;
    }
    private static bool FlowKey(SqliteConnection db,SqliteTransaction tx,string company,string key)
    {
        using var cmd=db.CreateCommand();cmd.Transaction=tx;
        cmd.CommandText="SELECT EXISTS(SELECT 1 FROM audit_events WHERE company_id=$c AND action=$a AND subject_id=$k)";
        cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",SaleHold);cmd.Parameters.AddWithValue("$k",key);
        return (long)cmd.ExecuteScalar()! !=0;
    }
    internal DispatchBook ReadDispatch(Session session,string company,string draftId)
    {
        company=ValidateUuid(company);draftId=ValidateUuid(draftId);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:false);
            var draft=ListSyntheticOrderDrafts(session,company).Single(d=>d.DraftId==draftId);
            var book=new DispatchBook(draftId,draft.Sku,draft.Quantity,draft.UnitPriceCents,[]);
            var stock=ReadValuedStock(session,company).Moves.ToDictionary(x=>x.Move.Reference);
            var events=FlowEvents(db,null,company);
            if(events.Select(x=>x.Id).Distinct().Count()!=events.Count||events.Select(x=>x.Document).Distinct().Count()!=events.Count)
                throw new InvalidDataException("Podvojena prodajna listina.");
            foreach(var e in events.Where(x=>x.Draft==draftId))
            {
                var lines=SalesLines(book,e);
                if(lines.Count>0)VerifyPurchaseJournal(db,session,company,e.Id,e.Journal,lines);
                if(e.Issue!=null&&(!stock.TryGetValue(e.Issue.Reference,out var saved)||saved.Move!=e.Issue||
                    (e.Kind=="return"?checked(saved.UnitCents*e.Units)!=e.Amount:saved.Journal!=e.Journal)))
                    throw new InvalidDataException("Povezava dobavnice in izdaje se ne ujema.");
                book=book with {Steps=[..book.Steps,e]};
            }
            if(book.Steps.Length>0&&(FindSealed(session,company,draftId)!=null||FindSealed(session,company,AdvanceKey(draftId,false))!=null))
                throw new InvalidDataException("Podvojena prodajna pot.");
            return book;
        }
    }

    internal SaleStep RecordDispatch(Session session,string company,SaleStep request,int? expectedSteps=null)
    {
        company=ValidateUuid(company);
        lock(stockGate)
        {
            using var db=OpenDb();RequireRole(db,session,company,write:true);
            var book=ReadDispatch(session,company,request.Draft);
            var e=request with {Journal="-"};
            using var tx=db.BeginTransaction();
            var events=FlowEvents(db,tx,company);
            if(!events.Where(x=>x.Draft==book.Draft).SequenceEqual(book.Steps))
                throw new InvalidOperationException("Osveži naročilo.");
            var prior=events.SingleOrDefault(x=>x.Id==e.Id);
            if(prior!=null)
            {
                if((prior with {Journal="-"})!=e)throw new InvalidOperationException("Neskladna ponovitev.");
                return prior;
            }
            if(expectedSteps!=null&&expectedSteps!=book.Steps.Length)throw new InvalidOperationException("Osveži naročilo.");
            if(events.Any(x=>x.Document==e.Document))throw new InvalidOperationException("Številka je že uporabljena.");
            var lines=SalesLines(book,e);
            var now=PurchaseNow();CheckPurchasePeriod(db,tx,company,now);
            if(e.Kind=="order")
            {
                foreach(var key in new[]{book.Draft,AdvanceKey(book.Draft,false)})
                {
                    using var cmd=db.CreateCommand();cmd.Transaction=tx;
                    cmd.CommandText="SELECT COUNT(*) FROM journals WHERE company_id=$c AND idempotency_key=$k";
                    cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$k",key);
                    if((long)cmd.ExecuteScalar()! !=0||FlowKey(db,tx,company,key))
                        throw new InvalidOperationException("Osnutek že ima račun, avans ali delne dobave.");
                    AppendAudit(db,tx,company,session.UserId,SaleHold,key,now);
                }
            }
            if(e.Issue is {} move)
            {
                var unit=Production(db,tx,company).Stock.First(x=>Key(x.Move)==Key(move)).UnitCents;
                CheckPurchaseReceiptReservation(db,company,move,unit,tx);
                if(e.Kind=="return"&&checked(unit*e.Units)!=e.Amount)throw new InvalidOperationException("Napačna vrednost LOT.");
                e=e with {Journal=AppendValued(db,tx,session,company,move,unit,now,salesReturn:e.Kind=="return").Journal};
            }
            if(lines.Count>0)
            {
                foreach(var line in lines)
                {
                    using var cmd=db.CreateCommand();cmd.Transaction=tx;
                    cmd.CommandText="INSERT OR IGNORE INTO accounts(company_id,code) VALUES($c,$a)";
                    cmd.Parameters.AddWithValue("$c",company);cmd.Parameters.AddWithValue("$a",line.Account);cmd.ExecuteNonQuery();
                }
                e=e with {Journal=PostJournalInTransaction(db,tx,session,company,e.Id,"SYNTHETIC SALES "+e.Document,lines,now)};
            }
            AppendAudit(db,tx,company,session.UserId,SaleFlow,PurchaseArchive(e),now);
            tx.Commit();return e;
        }
    }
}
