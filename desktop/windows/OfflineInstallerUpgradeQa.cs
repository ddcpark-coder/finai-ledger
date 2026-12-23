using System;
using System.IO;
using System.Linq;
using System.Security.Cryptography;
using System.Text;

namespace EIntegrator.Desktop;

/// <summary>
/// Test-only installed EXE entrypoint. First install seeds an encrypted SQLite3MC
/// ledger in disposable GitHub runner storage, then an Inno Setup
/// version upgrade MUST preserve the same ledger, company and portable recovery.
/// Never accepts an arbitrary filesystem path and never runs outside CI.
/// </summary>
internal static class OfflineInstallerUpgradeQa
{
    private const string Admin = "qa.installer";
    private const string Password = "SYNTHETIC-QA-UPGRADE-PASSPHRASE-NOT-REAL-2026";
    private const string Viewer = "qa.installer.viewer";
    private const string ViewerPassword = "SYNTHETIC-QA-VIEWER-UPGRADE-NOT-REAL-2026";
    private const string RecoveryPhrase = "SYNTHETIC-QA-PORTABLE-RECOVERY-NOT-REAL-2026";

    private static string RequireIsolatedRoot()
    {
        if (Environment.GetEnvironmentVariable("GITHUB_ACTIONS") != "true" ||
            Environment.GetEnvironmentVariable("CI") != "true")
            throw new UnauthorizedAccessException("Only isolated GitHub QA runner may seed upgrade fixture");
        var runnerTemp = Environment.GetEnvironmentVariable("RUNNER_TEMP");
        if (string.IsNullOrWhiteSpace(runnerTemp) ||
            !Directory.Exists(runnerTemp) ||
            new DirectoryInfo(runnerTemp).Attributes.HasFlag(FileAttributes.ReparsePoint))
            throw new IOException("Isolated runner temporary storage unavailable");
        return Path.Combine(Path.GetFullPath(runnerTemp), "finai-synthetic-installer-upgrade-v1");
    }

    public static bool Seed()
    {
        var root = RequireIsolatedRoot();
        if (Directory.Exists(root) || File.Exists(root))
            throw new IOException("Never replace an existing isolated test fixture");
        Directory.CreateDirectory(root);
        var original = Path.Combine(root, "encrypted-vault");
        var backup = Path.Combine(root, "recovery.finai");
        using (var ledger = EncryptedLedgerStore.CreateNew(original, Admin, Password))
        {
            var admin = ledger.Authenticate(Admin, Password);
            if (admin is null) return false;
            var company = ledger.CreateCompany(admin, "SYNTHETIC-UPGRADE-COMPANY-A");
            var other = ledger.CreateCompany(admin, "SYNTHETIC-UPGRADE-COMPANY-B");
            var id = ledger.SaveSyntheticOrderDraft(admin, company,
                Guid.Parse("0165a476-1da8-480b-8958-2126b0dd1a16").ToString("D"),
                "SYN-UPGRADE-001", 2, 7500);
            ledger.AddUser(admin, company, Viewer, ViewerPassword, "viewer");
            var journal = ledger.PostPaidDraft(admin, company, id, 5000, 2200);
            if (!CheckPaidSale(ledger, admin, [company, other, id, "", journal])) return false;
            if (ledger.ListSyntheticOrderDrafts(admin, other).Count != 0 ||
                !ledger.VerifyRecoveryIntegrity() || !ledger.VerifyAudit(admin, company))
                return false;
            PortableEncryptedLedgerBackup.Export(ledger, backup, RecoveryPhrase);
            // Only IDs and checksums of strictly synthetic data, never raw keys.
            var digest = Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(backup)));
            File.WriteAllLines(Path.Combine(root, "expected.txt"), [company, other, id, digest, journal],
                Encoding.ASCII);
        }
        return File.Exists(Path.Combine(original, "secure-ledger.db")) &&
            File.Exists(backup);
    }

    public static bool VerifyAfterReinstall()
    {
        var root = RequireIsolatedRoot();
        var original = Path.Combine(root, "encrypted-vault");
        var backup = Path.Combine(root, "recovery.finai");
        var expectedPath = Path.Combine(root, "expected.txt");
        if (!File.Exists(expectedPath) || !File.Exists(backup))
            return false;
        var expected = File.ReadAllLines(expectedPath, Encoding.ASCII);
        if (expected.Length != 5 || expected.Any(string.IsNullOrWhiteSpace))
            return false;
        var digest = Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(backup)));
        if (!CryptographicOperations.FixedTimeEquals(
            Convert.FromHexString(digest), Convert.FromHexString(expected[3])))
            return false;

        using (var ledger = EncryptedLedgerStore.OpenExisting(original))
        {
            var admin = ledger.Authenticate(Admin, Password);
            if (admin is null || !ledger.VerifyRecoveryIntegrity() ||
                !ledger.VerifyAudit(admin, expected[0]) ||
                ledger.ListSyntheticCompanies(admin).Count != 2 ||
                ledger.ListSyntheticOrderDrafts(admin, expected[1]).Count != 0)
                return false;
            var rows = ledger.ListSyntheticOrderDrafts(admin, expected[0]);
            if (rows.Count != 1 || rows[0].DraftId != expected[2] ||
                rows[0].Sku != "SYN-UPGRADE-001" ||
                rows[0].Quantity != 2 || rows[0].TotalCents != 15000 ||
                !CheckPaidSale(ledger, admin, expected))
                return false;
        }

        // Portable recovery must remain usable after setup reinstall, with
        // zero overwrites of existing encrypted databases or other profiles.
        var wrong = Path.Combine(root, "wrong-recovery-vault");
        try
        {
            PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup, wrong, RecoveryPhrase + "-wrong");
            return false;
        }
        catch (CryptographicException) { }
        if (Directory.Exists(wrong) || File.Exists(wrong)) return false;
        var restored = Path.Combine(root, "restored-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup, restored, RecoveryPhrase);
        using var opened = EncryptedLedgerStore.OpenExisting(restored);
        var recoveredAdmin = opened.Authenticate(Admin, Password);
        if (recoveredAdmin is null || !opened.VerifyRecoveryIntegrity()) return false;
        var recovered = opened.ListSyntheticOrderDrafts(recoveredAdmin, expected[0]);
        if (recovered.Count != 1 || recovered[0].DraftId != expected[2] ||
            !CheckPaidSale(opened, recoveredAdmin, expected)) return false;
        // Test a new customer return on the restored copy, preserving the original sale and archive.
        var viewer=opened.Authenticate(Viewer,ViewerPassword);
        if (viewer is null || opened.ReadPaidReturn(viewer,expected[0],expected[2]) is not null) return false;
        try { opened.PostPaidReturn(viewer,expected[0],expected[2]); return false; }
        catch(UnauthorizedAccessException) { }
        try { opened.ReadPaidReturn(viewer,expected[1],expected[2]); return false; }
        catch(UnauthorizedAccessException) { }
        var returned=opened.PostPaidReturn(recoveredAdmin,expected[0],expected[2]);
        if (opened.PostPaidReturn(recoveredAdmin,expected[0],expected[2])!=returned || returned==expected[4] ||
            opened.ReadPaidReturn(viewer,expected[0],expected[2])!=returned ||
            opened.ReadPaidDraft(viewer,expected[0],expected[2])?.JournalId!=expected[4] ||
            !CheckReturnBalance(opened,viewer,expected[0])) return false;
        var returnBackup=Path.Combine(root,"return-recovery.finai");
        PortableEncryptedLedgerBackup.Export(opened,returnBackup,RecoveryPhrase);
        var returnRoot=Path.Combine(root,"restored-return-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(returnBackup,returnRoot,RecoveryPhrase);
        using var reopened=EncryptedLedgerStore.OpenExisting(returnRoot);
        var reader=reopened.Authenticate(Viewer,ViewerPassword);
        return reader is not null && reopened.VerifyRecoveryIntegrity() &&
            reopened.ReadPaidReturn(reader,expected[0],expected[2])==returned &&
            CheckReturnBalance(reopened,reader,expected[0]) && VerifyCreditReceivable(reopened,root,expected[1]);
    }


    private static bool VerifyCreditReceivable(EncryptedLedgerStore store,string root,string company)
    {
        var admin=store.Authenticate(Admin,Password);
        var foreign=store.Authenticate(Viewer,ViewerPassword);
        if(admin is null || foreign is null) return false;
        const string login="qa.credit.viewer";
        const string phrase="SYNTHETIC-CREDIT-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null) return false;
        var id=store.SaveSyntheticOrderDraft(admin,company,Guid.NewGuid().ToString("D"),"SYN-CREDIT-001",2,7500);
        bool Denied(Action operation)
        {
            try { operation(); return false; }
            catch(UnauthorizedAccessException) { return true; }
        }
        bool Rejected(Action operation)
        {
            try { operation(); return false; }
            catch(InvalidOperationException) { return true; }
            catch(ArgumentOutOfRangeException) { return true; }
            catch(Microsoft.Data.Sqlite.SqliteException e) when(e.SqliteErrorCode==19) { return true; }
            catch(InvalidDataException) { return true; }
        }
        bool Balances(long outstanding,long bank,long turnover)
        {
            var b=store.ReadTrialBalance(viewer,company);
            long Net(string code)=>b.Accounts.Single(x=>x.Account==code).NetCents;
            return b.Balanced && b.DebitCents==turnover && b.CreditCents==turnover &&
                Net("9104")==outstanding && Net("9108")==bank && Net("9101")==0 &&
                Net("9105")==-15000 && Net("9106")==-3300 && Net("9103")==2200;
        }
        if(!Denied(()=>store.PostCreditDraft(viewer,company,id,5000,2200)) ||
           !Denied(()=>store.ReadCreditDraft(foreign,company,id))) return false;
        var invoice=store.PostCreditDraft(admin,company,id,5000,2200);
        if(store.PostCreditDraft(admin,company,id,5000,2200)!=invoice ||
           !Rejected(()=>store.PostCreditDraft(admin,company,id,5001,2200)) ||
           !Rejected(()=>store.PostPaidDraft(admin,company,id,5000,2200)) ||
           !Balances(18300,-12200,52700)) return false;
        var ref1=Guid.NewGuid().ToString("D");
        if(!Denied(()=>store.PostCreditPayment(viewer,company,id,ref1,6000)) ||
           !Denied(()=>store.PostCreditPayment(foreign,company,id,ref1,6000)) ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,ref1,0))) return false;
        var first=store.PostCreditPayment(admin,company,id,ref1,6000);
        if(store.PostCreditPayment(admin,company,id,ref1,6000)!=first ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,ref1,6001)) ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,Guid.NewGuid().ToString("D"),12301)) ||
           !Balances(12300,-6200,58700)) return false;
        var ref2=Guid.NewGuid().ToString("D");
        var final=store.PostCreditPayment(admin,company,id,ref2,12300);
        var receipt=store.ReadCreditDraft(viewer,company,id);
        if(receipt is null || receipt.JournalId!=invoice || receipt.Outstanding!=0 || receipt.Paid!=18300 ||
           receipt.Payments.Count!=2 || !Balances(0,6100,71000) ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,Guid.NewGuid().ToString("D"),1)) ||
           store.ReadJournalHistory(viewer,company).Count!=3 || !store.VerifyAudit(viewer,company)) return false;
        var backup=Path.Combine(root,"credit-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,backup,RecoveryPhrase);
        var destination=Path.Combine(root,"restored-credit-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup,destination,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(destination);
        var recovered=restored.Authenticate(login,phrase);
        if(recovered is null || !restored.VerifyRecoveryIntegrity()) return false;
        var after=restored.ReadCreditDraft(recovered,company,id);
        return after is not null && after.JournalId==invoice && after.Outstanding==0 &&
            after.Payments.Count==2 && after.Payments.Any(p=>p.JournalId==final) &&
            restored.ReadTrialBalance(recovered,company).DebitCents==71000 && VerifyCreditNotesAndClose(restored,root);
    }


    private static bool VerifyCreditNotesAndClose(EncryptedLedgerStore store,string root)
    {
        var admin=store.Authenticate(Admin,Password);
        if(admin is null)return false;
        var company=store.CreateCompany(admin,"SYNTHETIC-CREDIT-NOTE");
        var other=store.CreateCompany(admin,"SYNTHETIC-OPEN-PERIOD");
        const string login="qa.note.viewer";
        const string phrase="SYNTHETIC-NOTE-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null)return false;
        bool Denied(Action operation)
        { try{operation();return false;}catch(UnauthorizedAccessException){return true;} }
        bool Rejected(Action operation)
        { try{operation();return false;}catch(InvalidOperationException){return true;}catch(ArgumentException){return true;} }
        var id=store.SaveSyntheticOrderDraft(admin,company,Guid.NewGuid().ToString("D"),"SYN-NOTE-001",3,7501);
        var original=store.PostCreditDraft(admin,company,id,5000,2200);
        var reference=Guid.NewGuid().ToString("D");
        if(!Denied(()=>store.PostCreditNote(viewer,company,id,reference,1)) ||
           !Denied(()=>store.ReadClosedThrough(viewer,other)) ||
           !Rejected(()=>store.PostCreditNote(admin,company,id,reference,4)))return false;
        var first=store.PostCreditNote(admin,company,id,reference,1);
        if(store.PostCreditNote(admin,company,id,reference,1)!=first ||
          !Rejected(()=>store.PostCreditNote(admin,company,id,reference,2)))return false;
        var second=store.PostCreditNote(admin,company,id,Guid.NewGuid().ToString("D"),1);
        var receipt=store.ReadCreditDraft(viewer,company,id);
        if(receipt is null || receipt.JournalId!=original || receipt.Gross!=27454 ||
          receipt.Credited!=18302 || receipt.Outstanding!=9152 || receipt.ReturnedUnits!=2 ||
          receipt.Credits[0].Vat!=1650 || receipt.Credits[1].Vat!=1650 ||
          EncryptedLedgerStore.CalculateCreditNote(receipt,1).Vat!=1651)return false;
        var payment=Guid.NewGuid().ToString("D");
        store.PostCreditPayment(admin,company,id,payment,9152);
        if(!Rejected(()=>store.PostCreditNote(admin,company,id,Guid.NewGuid().ToString("D"),1)))return false;
        var balance=store.ReadTrialBalance(viewer,company);
        long Net(string code)=>balance.Accounts.Single(a=>a.Account==code).NetCents;
        if(!balance.Balanced || balance.DebitCents!=116508 || balance.CreditCents!=116508 ||
          Net("9101")!=10000 || Net("9104")!=0 || Net("9108")!=-9148 || Net("9105")!=-7501 ||
          Net("9106")!=-1651 || Net("9103")!=3300 || Net("9107")!=5000)return false;
        var month=DateTime.UtcNow.ToString("yyyy-MM",System.Globalization.CultureInfo.InvariantCulture);
        var prior=DateTime.UtcNow.AddMonths(-1).ToString("yyyy-MM",System.Globalization.CultureInfo.InvariantCulture);
        if(!Denied(()=>store.ClosePeriod(viewer,company,month)) ||
          !Rejected(()=>store.ClosePeriod(admin,company,"9999-12")))return false;
        store.ClosePeriod(admin,company,month);store.ClosePeriod(admin,company,month);
        if(store.ReadClosedThrough(viewer,company)!=month || store.ReadClosedThrough(admin,other)!=null ||
          !Rejected(()=>store.ClosePeriod(admin,company,prior)) ||
          !Rejected(()=>store.Post(admin,company,Guid.NewGuid().ToString("D"),"SYN CLOSED",[
             new EncryptedLedgerStore.Line("9108",100,0),new EncryptedLedgerStore.Line("9104",0,100)])))return false;
        var newId=store.SaveSyntheticOrderDraft(admin,other,Guid.NewGuid().ToString("D"),"SYN-OPEN-001",1,100);
        store.PostCreditDraft(admin,other,newId,50,2200);
        if(!store.VerifyAudit(viewer,company) || store.ReadJournalHistory(viewer,company).Count!=4)return false;
        var backup=Path.Combine(root,"notes-close-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,backup,RecoveryPhrase);
        var dest=Path.Combine(root,"restored-notes-close-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup,dest,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(dest);
        var recovered=restored.Authenticate(login,phrase);
        var recoveredAdmin=restored.Authenticate(Admin,Password);
        if(recovered is null || recoveredAdmin is null || !restored.VerifyRecoveryIntegrity())return false;
        var after=restored.ReadCreditDraft(recovered,company,id);
        return after is not null && after.Paid==9152 && after.Outstanding==0 &&
           after.Credits.Count==2 && after.Credits.Any(n=>n.JournalId==second) &&
           restored.ReadClosedThrough(recovered,company)==month &&
           Rejected(()=>restored.Post(recoveredAdmin,company,Guid.NewGuid().ToString("D"),"SYN CLOSED RESTORE",[
              new EncryptedLedgerStore.Line("9108",100,0),new EncryptedLedgerStore.Line("9104",0,100)])) && VerifyAdvance(restored,root);
    }


    private static bool VerifyAdvance(EncryptedLedgerStore store,string root)
    {
        var admin=store.Authenticate(Admin,Password);
        if(admin is null)return false;
        var company=store.CreateCompany(admin,"SYNTHETIC-ADVANCE");
        const string login="qa.advance.viewer";
        const string phrase="SYNTHETIC-ADVANCE-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null)return false;
        bool Denied(Action operation)
        {try{operation();return false;}catch(UnauthorizedAccessException){return true;}}
        bool Rejected(Action operation)
        {try{operation();return false;}catch(InvalidOperationException){return true;}catch(ArgumentException){return true;}}
        var id=store.SaveSyntheticOrderDraft(admin,company,Guid.NewGuid().ToString("D"),"SYN-ADV-001",2,7500);
        if(!Denied(()=>store.ReceiveAdvance(viewer,company,id,5000,2200)) ||
          !Rejected(()=>store.ReceiveAdvance(admin,company,id,15001,2200)))return false;
        var received=store.ReceiveAdvance(admin,company,id,5000,2200);
        var a=store.ReadAdvance(viewer,company,id);
        if(a is null || a.JournalId!=received || a.Gross!=6100 || a.Vat!=1100 || a.AppliedJournalId is not null ||
           store.ReceiveAdvance(admin,company,id,5000,2200)!=received ||
           !Rejected(()=>store.ReceiveAdvance(admin,company,id,5001,2200)) ||
           !Rejected(()=>store.PostPaidDraft(admin,company,id,5000,2200)) ||
           !Rejected(()=>store.ApplyAdvance(admin,company,id)) ||
           !Rejected(()=>store.PostCreditDraft(admin,company,id,5000,1000)))return false;
        var invoice=store.PostCreditDraft(admin,company,id,5000,2200);
        var payment=Guid.NewGuid().ToString("D");
        if(!Denied(()=>store.ApplyAdvance(viewer,company,id)) ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,payment,100)) ||
           !Rejected(()=>store.PostCreditNote(admin,company,id,Guid.NewGuid().ToString("D"),1)))return false;
        long Net(string code)=>store.ReadTrialBalance(viewer,company).Accounts.Single(x=>x.Account==code).NetCents;
        if(Net("9108")!=-6100 || Net("9109")!=-5000 || Net("9106")!=-4400)return false;
        var applied=store.ApplyAdvance(admin,company,id);
        var interim=store.ReadCreditDraft(viewer,company,id);
        if(interim is null || interim.JournalId!=invoice || interim.AppliedAdvance!=6100 || interim.Outstanding!=12200 ||
           store.ApplyAdvance(admin,company,id)!=applied || Net("9108")!=-6100 ||
           Net("9109")!=0 || Net("9106")!=-3300 ||
           !Rejected(()=>store.PostCreditPayment(admin,company,id,payment,12201)))return false;
        store.PostCreditPayment(admin,company,id,payment,12200);
        var after=store.ReadCreditDraft(viewer,company,id);
        var balance=store.ReadTrialBalance(viewer,company);
        if(after is null || after.Paid!=12200 || after.AppliedAdvance!=6100 || after.Outstanding!=0 ||
           !balance.Balanced || balance.DebitCents!=77100 || balance.CreditCents!=77100 ||
           Net("9108")!=6100 || Net("9109")!=0 || Net("9104")!=0 || !store.VerifyAudit(viewer,company))return false;
        var multi=store.SaveSyntheticOrderDraft(admin,company,Guid.NewGuid().ToString("D"),"SYN-ADV-002",2,7500);
        string NewRef()=>Guid.NewGuid().ToString("D");
        var first=store.ReceiveAdvance(admin,company,multi,5001,2200);
        var key=NewRef();var add=store.ChangeAdvance(admin,company,multi,key,2499);
        if(store.ChangeAdvance(admin,company,multi,key,2499)!=add||
           store.ReceiveAdvance(admin,company,multi,5001,2200)!=first||
           !Rejected(()=>store.ChangeAdvance(admin,company,multi,key,2498))||
           !Rejected(()=>store.ChangeAdvance(admin,company,multi,NewRef(),-7501))||
           !Denied(()=>store.ChangeAdvance(viewer,company,multi,NewRef(),1)))return false;
        store.ChangeAdvance(admin,company,multi,NewRef(),-7500);
        if(store.ReadAdvance(viewer,company,multi)!=null)return false;
        store.ChangeAdvance(admin,company,multi,NewRef(),5000);
        store.ChangeAdvance(admin,company,multi,NewRef(),2500);
        store.ChangeAdvance(admin,company,multi,NewRef(),-1000);
        if(store.ReadAdvance(viewer,company,multi)?.Gross!=7930)return false;
        store.PostCreditDraft(admin,company,multi,5000,2200);
        if(!Rejected(()=>store.ChangeAdvance(admin,company,multi,NewRef(),1)))return false;
        store.ApplyAdvance(admin,company,multi);
        store.PostCreditPayment(admin,company,multi,NewRef(),10370);
        if(Net("9109")!=0||Net("9104")!=0||!store.ReadTrialBalance(viewer,company).Balanced)return false;
        long turnover=store.ReadTrialBalance(viewer,company).DebitCents;
        var file=Path.Combine(root,"advance-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,file,RecoveryPhrase);
        var target=Path.Combine(root,"restored-advance-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(file,target,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(target);
        var recovered=restored.Authenticate(login,phrase);
        if(recovered is null || !restored.VerifyRecoveryIntegrity())return false;
        var receipt=restored.ReadCreditDraft(recovered,company,id);
        return receipt is not null && receipt.Advance?.AppliedJournalId==applied && receipt.Outstanding==0 &&
            restored.ReadTrialBalance(recovered,company).DebitCents==turnover &&
            restored.ReadCreditDraft(recovered,company,multi) is {AppliedAdvance:7930,Outstanding:0} && VerifyStock(restored,root);
    }


    private static bool VerifyStock(EncryptedLedgerStore store,string root)
    {
        var admin=store.Authenticate(Admin,Password);
        if(admin is null)return false;
        var company=store.CreateCompany(admin,"SYNTHETIC-STOCK");
        var other=store.CreateCompany(admin,"SYNTHETIC-STOCK-OTHER");
        const string login="qa.stock.viewer";
        const string phrase="SYNTHETIC-STOCK-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null)return false;
        bool Denied(Action operation)
        {try{operation();return false;}catch(UnauthorizedAccessException){return true;}}
        bool Rejected(Action operation)
        {try{operation();return false;}catch(InvalidOperationException){return true;}catch(ArgumentException){return true;}}
        const string sku="SYN-ART-01",lot="SYN-LOT-01",a="SYN-WH-A",b="SYN-WH-B";
        EncryptedLedgerStore.StockMove Move(string serial,string from,string to,int qty,string doc) =>
            new(Guid.NewGuid().ToString("D"),sku,lot,serial,from,to,qty,doc);
        var receive=Move("-","-",a,10,"SYN-DOC-IN");
        if(!Denied(()=>store.PostStockMove(viewer,company,receive)) ||
           !Denied(()=>store.ReadStock(viewer,other)) ||
           !Rejected(()=>store.PostStockMove(admin,company,receive with {Quantity=0})))return false;
        if(store.PostStockMove(admin,company,receive)!=receive.Reference ||
           store.PostStockMove(admin,company,receive)!=receive.Reference ||
           !Rejected(()=>store.PostStockMove(admin,company,receive with {Quantity=11})))return false;
        var transfer=Move("-",a,b,4,"SYN-DOC-MOVE");
        store.PostStockMove(admin,company,transfer);
        store.PostStockMove(admin,company,Move("-",b,"-",1,"SYN-DOC-OUT"));
        if(!Rejected(()=>store.PostStockMove(admin,company,Move("-",a,b,7,"SYN-DOC-OVER"))) ||
           !Rejected(()=>store.PostStockMove(admin,company,Move("-",a,a,1,"SYN-DOC-SAME"))))return false;
        var serialized=Move("SYN-SN-001","-",a,1,"SYN-DOC-SERIAL");
        store.PostStockMove(admin,company,serialized);
        if(!Rejected(()=>store.PostStockMove(admin,company,Move("SYN-SN-001","-",b,1,"SYN-DOC-DUP"))) ||
           !Rejected(()=>store.PostStockMove(admin,company,Move("SYN-SN-002","-",a,2,"SYN-DOC-QTY"))))return false;
        store.PostStockMove(admin,company,Move("SYN-SN-001",a,b,1,"SYN-DOC-SERIAL-MOVE"));
        store.PostStockMove(admin,company,Move("SYN-SN-001",b,"-",1,"SYN-DOC-SERIAL-OUT"));
        if(!Rejected(()=>store.PostStockMove(admin,company,Move("SYN-SN-001","-",a,1,"SYN-DOC-REUSE"))))return false;
        store.PostStockMove(admin,other,serialized);
        var snapshot=store.ReadStock(viewer,company);
        if(snapshot.Moves.Count!=6 || snapshot.Balances.Count!=2 ||
           snapshot.Balances.Single(x=>x.Warehouse==a).Quantity!=6 ||
           snapshot.Balances.Single(x=>x.Warehouse==b).Quantity!=3 ||
           store.ReadStock(admin,other).Balances.Single().Quantity!=1 ||
           store.ReadJournalHistory(viewer,company).Count!=0 || !store.VerifyAudit(viewer,company))return false;
        var month=DateTime.UtcNow.ToString("yyyy-MM",System.Globalization.CultureInfo.InvariantCulture);
        store.ClosePeriod(admin,company,month);
        if(!Rejected(()=>store.PostStockMove(admin,company,Move("-",a,b,1,"SYN-DOC-CLOSED"))))return false;
        var backup=Path.Combine(root,"stock-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,backup,RecoveryPhrase);
        var target=Path.Combine(root,"restored-stock-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup,target,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(target);
        var recovered=restored.Authenticate(login,phrase);
        if(recovered is null || !restored.VerifyRecoveryIntegrity())return false;
        var after=restored.ReadStock(recovered,company);
        return after.Moves.SequenceEqual(snapshot.Moves) && after.Balances.SequenceEqual(snapshot.Balances) &&
           restored.ReadClosedThrough(recovered,company)==month && VerifyValuedStock(restored,root);
    }

    private static bool VerifyValuedStock(EncryptedLedgerStore store,string root)
    {
        var admin=store.Authenticate(Admin,Password);
        if(admin is null)return false;
        var company=store.CreateCompany(admin,"SYNTHETIC-VALUED-STOCK");
        var other=store.CreateCompany(admin,"SYNTHETIC-VALUED-OTHER");
        const string login="qa.valued.viewer",phrase="SYNTHETIC-VALUED-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null)return false;
        bool Denied(Action operation)
        {try{operation();return false;}catch(UnauthorizedAccessException){return true;}}
        bool Rejected(Action operation)
        {try{operation();return false;}catch(InvalidOperationException){return true;}catch(ArgumentException){return true;}}
        const string sku="SYN-ART-02",lot="SYN-LOT-02",a="SYN-WH-A",b="SYN-WH-B";
        EncryptedLedgerStore.StockMove Move(string from,string to,int qty,string doc) =>
            new(Guid.NewGuid().ToString("D"),sku,lot,"-",from,to,qty,doc);
        var receipt=Move("-",a,10,"SYN-DOC-PURCHASE");
        if(!Denied(()=>store.PostValuedStock(viewer,company,receipt,1250)) ||
           !Denied(()=>store.ReadValuedStock(viewer,other)))return false;
        var received=store.PostValuedStock(admin,company,receipt,1250);
        if(received.Journal=="-" || store.PostValuedStock(admin,company,receipt,1250)!=received ||
           !Rejected(()=>store.PostValuedStock(admin,company,receipt,1300)) ||
           !Rejected(()=>store.PostValuedStock(admin,company,Move("-",a,1,"SYN-DOC-PRICE"),1300)) ||
           !Rejected(()=>store.PostValuedStock(admin,company,Move("-",a,1,receipt.Document),1250)) ||
           !Rejected(()=>store.PostStockMove(admin,company,Move("-",a,1,"SYN-DOC-LEGACY"))))return false;
        var transfer=store.PostValuedStock(admin,company,Move(a,b,4,"SYN-DOC-MOVE"),0);
        var issue=store.PostValuedStock(admin,company,Move(b,"-",1,"SYN-DOC-ISSUE"),0);
        if(transfer.Journal!="-" || issue.UnitCents!=1250 || issue.Journal=="-" ||
           !Rejected(()=>store.PostValuedStock(admin,company,Move(a,b,7,"SYN-DOC-OVER"),0)) ||
           !Rejected(()=>store.PostValuedStock(admin,company,Move(a,b,1,"SYN-DOC-COST"),1)))return false;
        store.PostStockMove(admin,other,receipt);
        if(!Rejected(()=>store.PostValuedStock(admin,other,receipt,1250)))return false;
        var snapshot=store.ReadValuedStock(viewer,company);
        bool Balances(EncryptedLedgerStore ledger,EncryptedLedgerStore.Session session)
        {
            var trial=ledger.ReadTrialBalance(session,company);
            long Net(string code)=>trial.Accounts.Single(x=>x.Account==code).NetCents;
            return trial.Balanced && trial.DebitCents==13750 && trial.CreditCents==13750 &&
                Net("9191")==11250 && Net("9192")==-12500 && Net("9193")==1250 &&
                ledger.ReadJournalHistory(session,company).Count==2;
        }
        if(snapshot.Moves.Count!=3 || snapshot.Balances.Count!=2 ||
           snapshot.Balances.Single(x=>x.Stock.Warehouse==a).ValueCents!=7500 ||
           snapshot.Balances.Single(x=>x.Stock.Warehouse==b).ValueCents!=3750 ||
           !snapshot.Moves.All(x=>Convert.ToHexString(SHA256.HashData(Convert.FromBase64String(x.DocumentBase64)))==x.DocumentHash) ||
           !Balances(store,viewer))return false;
        var month=DateTime.UtcNow.ToString("yyyy-MM",System.Globalization.CultureInfo.InvariantCulture);
        store.ClosePeriod(admin,company,month);
        if(!Rejected(()=>store.PostValuedStock(admin,company,Move(a,b,1,"SYN-DOC-CLOSED"),0)))return false;
        var backup=Path.Combine(root,"valued-stock-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,backup,RecoveryPhrase);
        var target=Path.Combine(root,"restored-valued-stock-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup,target,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(target);
        var recovered=restored.Authenticate(login,phrase);
        if(recovered is null || !restored.VerifyRecoveryIntegrity())return false;
        var after=restored.ReadValuedStock(recovered,company);
        return after.Moves.SequenceEqual(snapshot.Moves) && after.Balances.SequenceEqual(snapshot.Balances) &&
           Balances(restored,recovered) && restored.ReadClosedThrough(recovered,company)==month && VerifyProcurement(restored,root);
    }

    private static bool VerifyProcurement(EncryptedLedgerStore store,string root)
    {
        var admin=store.Authenticate(Admin,Password);
        if(admin is null)return false;
        var company=store.CreateCompany(admin,"SYNTHETIC-PURCHASE-CHAIN");
        var other=store.CreateCompany(admin,"SYNTHETIC-PURCHASE-CLOSED");
        const string login="qa.procurement.viewer",phrase="SYNTHETIC-PROCUREMENT-VIEWER-NOT-REAL-2026";
        store.AddUser(admin,company,login,phrase,"viewer");
        var viewer=store.Authenticate(login,phrase);
        if(viewer is null)return false;
        string Id()=>Guid.NewGuid().ToString("D");
        EncryptedLedgerStore.PurchaseOrder Order(string suffix)=>new(Id(),"SYN-SUP-01","SYN-PO-"+suffix,
            new(Id(),"SYN-ART-02","SYN-LOT-"+suffix,"-","-","SYN-WH-A",10,"SYN-DOC-"+suffix),1250,2200);
        bool Reject(Action operation)
        {try{operation();return false;}catch(InvalidOperationException){return true;}catch(ArgumentException){return true;}}
        bool Deny(Action operation)
        {try{operation();return false;}catch(UnauthorizedAccessException){return true;}}
        var order=Order("FIRST");var invoiceId=Id();var paymentId=Id();
        if(!Deny(()=>store.CreatePurchaseOrder(viewer,company,order))||!Deny(()=>store.ReadPurchases(viewer,other)))return false;
        if(store.CreatePurchaseOrder(admin,company,order)!=order||store.CreatePurchaseOrder(admin,company,order)!=order||
            !Reject(()=>store.CreatePurchaseOrder(admin,company,order with {UnitCents=1300}))||
            !Reject(()=>store.PostSupplierInvoice(admin,company,order.Id,invoiceId,"SYN-INV-01",12500,2750))||
            !Reject(()=>store.PostValuedStock(admin,company,order.Receipt with {Quantity=9},1250))||
            !Reject(()=>store.PostValuedStock(admin,company,order.Receipt,1300))||
            !Deny(()=>store.ReceivePurchase(viewer,company,order.Id))||
            store.ReadJournalHistory(admin,company).Count!=0)return false;
        var receipt=store.ReceivePurchase(admin,company,order.Id);
        if(store.ReceivePurchase(admin,company,order.Id)!=receipt||
            !Reject(()=>store.PostSupplierInvoice(admin,company,order.Id,invoiceId,"SYN-INV-01",12501,2750))||
            !Reject(()=>store.PostSupplierInvoice(admin,company,order.Id,invoiceId,"SYN-INV-01",12500,2749))||
            !Deny(()=>store.PostSupplierInvoice(viewer,company,order.Id,invoiceId,"SYN-INV-01",12500,2750)))return false;
        var invoice=store.PostSupplierInvoice(admin,company,order.Id,invoiceId,"SYN-INV-01",12500,2750);
        if(invoice.Gross!=15250||store.PostSupplierInvoice(admin,company,order.Id,invoiceId,"SYN-INV-01",12500,2750)!=invoice||
            !Reject(()=>store.PostSupplierInvoice(admin,company,order.Id,Id(),"SYN-INV-02",12500,2750))||
            !Reject(()=>store.PaySupplierInvoice(admin,company,order.Id,Id(),"SYN-PAY-OVER",15251))||
            !Deny(()=>store.PaySupplierInvoice(viewer,company,order.Id,paymentId,"SYN-PAY-01",5000)))return false;
        var payment=store.PaySupplierInvoice(admin,company,order.Id,paymentId,"SYN-PAY-01",5000);
        if(store.PaySupplierInvoice(admin,company,order.Id,paymentId,"SYN-PAY-01",5000)!=payment||
           !Reject(()=>store.PaySupplierInvoice(admin,company,order.Id,paymentId,"SYN-PAY-01",5001))||
           !Reject(()=>store.PaySupplierInvoice(admin,company,order.Id,Id(),"SYN-PAY-01",5000))||
           store.ReadPurchases(viewer,company).Single().Outstanding!=10250)return false;
        var final=store.PaySupplierInvoice(admin,company,order.Id,Id(),"SYN-PAY-02",10250);
        if(!Reject(()=>store.PaySupplierInvoice(admin,company,order.Id,Id(),"SYN-PAY-03",1)))return false;
        bool Verify(EncryptedLedgerStore ledger,EncryptedLedgerStore.Session reader)
        {
            var view=ledger.ReadPurchases(reader,company).Single();
            var stock=ledger.ReadValuedStock(reader,company);
            var trial=ledger.ReadTrialBalance(reader,company);
            long Net(string code)=>trial.Accounts.Single(x=>x.Account==code).NetCents;
            if(view.Order!=order||view.Receipt!=receipt||view.Invoice!=invoice||
               !view.Payments.SequenceEqual(new[]{payment,final})||view.Outstanding!=0||
               stock.Moves.Count!=1||stock.Balances.Single().ValueCents!=12500||stock.Balances.Single().Stock.Quantity!=10||
               !trial.Balanced||trial.DebitCents!=43000||trial.CreditCents!=43000||
               Net("9191")!=12500||Net("9192")!=0||Net("9194")!=2750||Net("9195")!=0||Net("9196")!=-15250||
               ledger.ReadJournalHistory(reader,company).Count!=4||!ledger.VerifyAudit(reader,company))return false;
            foreach(var id in new[]{order.Id,invoice.Id,payment.Id,final.Id})
            {
                var parts=ledger.ReadPurchaseDocument(reader,company,id).Split(' ');
                if(parts.Length!=2||Convert.ToHexString(SHA256.HashData(Convert.FromBase64String(parts[1])))!=parts[0])return false;
            }
            return true;
        }
        if(!Verify(store,viewer))return false;
        // A separate synthetic company proves duplicate supplier documents,
        // closed-period invoice/payment rejection and tenant scoping.
        var open=Order("OPEN");var pending=Order("PENDING");var unreceived=Order("UNRECEIVED");
        store.CreatePurchaseOrder(admin,other,open);store.ReceivePurchase(admin,other,open.Id);
        store.PostSupplierInvoice(admin,other,open.Id,Id(),"SYN-INV-01",12500,2750);
        store.CreatePurchaseOrder(admin,other,pending);store.ReceivePurchase(admin,other,pending.Id);
        store.CreatePurchaseOrder(admin,other,unreceived);
        if(!Reject(()=>store.PostSupplierInvoice(admin,other,pending.Id,Id(),"SYN-INV-01",12500,2750))||
           !Deny(()=>store.ReadPurchaseDocument(viewer,other,open.Id)))return false;
        string month=DateTime.UtcNow.ToString("yyyy-MM",System.Globalization.CultureInfo.InvariantCulture);
        store.ClosePeriod(admin,other,month);
        if(!Reject(()=>store.PostSupplierInvoice(admin,other,pending.Id,Id(),"SYN-INV-02",12500,2750))||
           !Reject(()=>store.PaySupplierInvoice(admin,other,open.Id,Id(),"SYN-PAY-CLOSED",100))||
           !Reject(()=>store.ReceivePurchase(admin,other,unreceived.Id))||
           !Reject(()=>store.CreatePurchaseOrder(admin,other,Order("CLOSED")))||
           store.ReadJournalHistory(admin,other).Count!=3)return false;
        var grouped=store.CreateCompany(admin,"SYNTHETIC-GROUP-PURCHASE");
        var group=new EncryptedLedgerStore.PurchaseGroup(Id(),"SYN-SUP-02","SYN-PO-GROUP",[
            new(Id(),"SYN-ART-02","SYN-LOT-GROUP-A","SYN-WH-A",10,1250,2200),
            new(Id(),"SYN-ART-03","SYN-LOT-GROUP-B","SYN-WH-A",3,1000,950)]);
        if(!Deny(()=>store.CreatePurchaseGroup(viewer,other,group)))return false;
        store.CreatePurchaseGroup(admin,grouped,group);
        store.CreatePurchaseGroup(admin,grouped,group);
        var firstId=Id();var firstReceipt=Id();
        EncryptedLedgerStore.PurchaseOrder Reserve(string line,int qty,string suffix,string? id=null,string? receiptId=null)=>
            store.ReservePurchaseSlice(admin,grouped,group.Id,line,id??Id(),receiptId??Id(),"SYN-PO-SLICE-"+suffix,"SYN-DOC-SLICE-"+suffix,qty);
        var a=Reserve(group.Lines[0].Id,4,"A",firstId,firstReceipt);
        if(Reserve(group.Lines[0].Id,4,"A",firstId,firstReceipt)!=a||
            !Reject(()=>Reserve(group.Lines[0].Id,7,"OVER"))||
            !Reject(()=>Reserve(group.Lines[0].Id,5,"A",firstId,firstReceipt))||
            !Reject(()=>store.PostValuedStock(admin,grouped,a.Receipt with {Quantity=5},1250)))return false;
        var b=Reserve(group.Lines[0].Id,6,"B");var c=Reserve(group.Lines[1].Id,3,"C");
        if(store.ReadPurchaseGroups(admin,grouped).Single().Received(group.Lines[0].Id)!=0)return false;
        foreach(var slice in new[]{a,b,c})
        {
            store.ReceivePurchase(admin,grouped,slice.Id);
            var net=slice.Receipt.Quantity*slice.UnitCents;var tax=(net*slice.RateBps+5000)/10000;
            var suffix=slice.Document[^1..];
            store.PostSupplierInvoice(admin,grouped,slice.Id,Id(),"SYN-INV-GROUP-"+suffix,net,tax);
            store.PaySupplierInvoice(admin,grouped,slice.Id,Id(),"SYN-PAY-GROUP-"+suffix,net+tax);
        }
        byte[] attachmentBytes=System.Text.Encoding.UTF8.GetBytes("FINAI SYNTHETIC QA\nSupplier document sample");
        var attachmentId=Id();
        var attachment=store.ImportPurchaseAttachment(admin,grouped,group.Id,attachmentId,"SYN-DOC-ATTACH",attachmentBytes);
        if(store.ImportPurchaseAttachment(admin,grouped,group.Id,attachmentId,"SYN-DOC-ATTACH",attachmentBytes)!=attachment||
            !Reject(()=>store.ImportPurchaseAttachment(admin,grouped,group.Id,Id(),"SYN-DOC-NONQA",[1,2,3]))||
            !Deny(()=>store.ReadPurchaseAttachments(viewer,other,group.Id)))return false;
        bool VerifyGroup(EncryptedLedgerStore ledger,EncryptedLedgerStore.Session reader)
        {
            var g=ledger.ReadPurchaseGroups(reader,grouped).Single();var trial=ledger.ReadTrialBalance(reader,grouped);
            long Net(string code)=>trial.Accounts.Single(x=>x.Account==code).NetCents;
            return g.Slices.Count==3&&g.Reserved(group.Lines[0].Id)==10&&g.Received(group.Lines[0].Id)==10&&
                g.Received(group.Lines[1].Id)==3&&g.Slices.All(x=>x.Slice.Outstanding==0)&&
                ledger.ReadValuedStock(reader,grouped).Balances.Sum(x=>x.ValueCents)==15500&&
                trial.Balanced&&Net("9192")==0&&Net("9195")==0&&Net("9194")==3035&&Net("9196")==-18535&&
                ledger.ReadPurchaseAttachments(reader,grouped,group.Id).Single()==attachment&&ledger.VerifyAudit(reader,grouped);
        }
        if(!VerifyGroup(store,admin))return false;
        var plant=store.CreateCompany(admin,"SYNTHETIC-PLANT");
        var raw=Order("RAW");var extra=Order("EXTRA") with {RateBps=950,UnitCents=500};
        extra=extra with {Receipt=extra.Receipt with {Sku="SYN-ART-03",Quantity=4}};
        foreach(var item in new[]{raw,extra})
        {
            store.CreatePurchaseOrder(admin,plant,item);
            store.ReceivePurchase(admin,plant,item.Id);
        }
        var batchId=Id();string[] keys=[raw.Id,extra.Id];
        if(!Reject(()=>store.InvoiceReceipts(admin,plant,batchId,"SYN-INV-MIX",keys,14500,2941))||
           !Reject(()=>store.InvoiceReceipts(admin,plant,batchId,"SYN-INV-MIX",[raw.Id,raw.Id],25000,5500))||
           !Deny(()=>store.InvoiceReceipts(viewer,plant,batchId,"SYN-INV-MIX",keys,14500,2940)))return false;
        var batch=store.InvoiceReceipts(admin,plant,batchId,"SYN-INV-MIX",keys,14500,2940);
        if(store.InvoiceReceipts(admin,plant,batchId,batch.Document,keys.Reverse(),14500,2940).Journal!=batch.Journal||
           !Reject(()=>store.PostSupplierInvoice(admin,plant,raw.Id,Id(),"SYN-INV-OTHER",12500,2750)))return false;
        store.PaySupplierInvoice(admin,plant,raw.Id,Id(),"SYN-PAY-RAW",15250);
        var creditId=Id();var stockId=Id();
        var note=store.CorrectSupplier(admin,plant,raw.Id,creditId,"SYN-CN-RAW",2,0,stockId,"SYN-DOC-BACK");
        if(note.Tax!=550||note.Applied!=0||
           store.CorrectSupplier(admin,plant,raw.Id,creditId,"SYN-CN-RAW",2,0,stockId,"SYN-DOC-BACK")!=note||
           !Reject(()=>store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-RF-OVER",0,3051)))return false;
        store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-RF-A",0,1000);
        store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-RF-B",0,2050);
        var unpaid=store.CorrectSupplier(admin,plant,extra.Id,Id(),"SYN-CN-EXTRA",4,0,Id(),"SYN-DOC-EXTRA-RETURN");
        if(unpaid.Applied!=2190||!Reject(()=>store.CorrectSupplier(admin,plant,extra.Id,Id(),"SYN-CN-OVER",1,0,Id(),"SYN-DOC-OVER")))return false;
        var material=raw.Receipt with {Quantity=4,From=raw.Receipt.To,To="-",Reference=Id(),Document="SYN-DOC-USE"};
        var job=new EncryptedLedgerStore.WorkOrder(Id(),"SYN-WO-01",[material],
            new(Id(),"SYN-PRINT-0001","SYN-LOT-FINAL","-","-","SYN-WH-A",2,"SYN-DOC-FINAL"),5000,"-");
        if(!Reject(()=>store.CompleteWork(admin,plant,job with {Cost=4998}))||
           !Deny(()=>store.CompleteWork(viewer,plant,job)))return false;
        job=job with {Cost=6000};
        var journalCount=store.ReadJournalHistory(admin,plant).Count;
        if(!Deny(()=>store.PlanWork(viewer,plant,job,800,200))||
           !Reject(()=>store.PlanWork(admin,plant,job,700,200)))return false;
        store.PlanWork(admin,plant,job,800,200);
        store.PlanWork(admin,plant,job,800,200);
        if(store.ReadJournalHistory(admin,plant).Count!=journalCount||
           !Reject(()=>store.PlanWork(admin,plant,job,900,100))||
           !Reject(()=>store.CompleteWork(admin,plant,job with {Cost=5000})))return false;
        var posted=store.CompleteWork(admin,plant,store.ReadWorkPlans(admin,plant).Single().Job);
        if(store.CompleteWork(admin,plant,job).Journal!=posted.Journal||
           !Reject(()=>store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-CN-SHORT",5,0,Id(),"SYN-DOC-SHORT")))return false;
        var cancelledJob=job with {Id=Id(),Document="SYN-WO-CANCEL",
            Materials=[material with {Reference=Id(),Document="SYN-DOC-CANCEL-USE"}],
            Product=job.Product with {Reference=Id(),Lot="SYN-LOT-CANCEL",Document="SYN-DOC-CANCEL-FINAL"}};
        var beforeCancel=store.ReadJournalHistory(admin,plant).Count;
        store.PlanWork(admin,plant,cancelledJob,800,200);
        if(!Deny(()=>store.CancelWork(viewer,plant,cancelledJob.Id))||
           !Reject(()=>store.CancelWork(admin,plant,job.Id))||
           !Reject(()=>store.CancelWork(admin,plant,Id())))return false;
        store.CancelWork(admin,plant,cancelledJob.Id);
        store.CancelWork(admin,plant,cancelledJob.Id);
        if(store.ReadCancelledWork(admin,plant).Single()!=cancelledJob.Id||
           store.ReadJournalHistory(admin,plant).Count!=beforeCancel||
           !Reject(()=>store.CompleteWork(admin,plant,cancelledJob))||
           !Reject(()=>store.PlanWork(admin,plant,cancelledJob,800,200)))return false;
        EncryptedLedgerStore.WorkOrder PhaseJob(string tag,int qty=2)=>job with {
            Id=Id(),Document="SYN-WO-"+tag,Cost=1250L*qty+1000,
            Materials=[material with {Quantity=qty,Reference=Id(),Document="SYN-DOC-U-"+tag}],
            Product=job.Product with {Reference=Id(),Lot="SYN-LOT-"+tag,Document="SYN-DOC-F-"+tag}};
        var phaseA=PhaseJob("A1");var phaseB=PhaseJob("B1");
        store.PlanWork(admin,plant,phaseA,801,199);store.PlanWork(admin,plant,phaseB,801,199);
        var blockedMove=material with {Reference=Id(),Document="SYN-DOC-BLOCKED",Quantity=1};
        if(store.ReadValuedStock(admin,plant).Balances.Single(v=>v.Stock.Sku==material.Sku).Available!=0||
           !Reject(()=>store.PostValuedStock(admin,plant,blockedMove,0))||
           !Reject(()=>store.PostValuedStock(admin,plant,blockedMove with {To="SYN-WH-B"},0))||
           !Reject(()=>store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-CN-LOCK",1,0,Id(),"SYN-DOC-LOCK"))||
           !Reject(()=>store.PlanWork(admin,plant,PhaseJob("C1"),801,199))||
           !Reject(()=>store.CompleteWork(admin,plant,PhaseJob("D1") with {Cost=2500}))||
           !Deny(()=>store.StageWork(viewer,plant,phaseA.Id,Id(),1,0))||
           !Reject(()=>store.StageWork(admin,other,phaseA.Id,Id(),1,0)))return false;
        var stepKey=Id();
        store.StageWork(admin,plant,phaseA.Id,stepKey,1,0);
        store.StageWork(admin,plant,phaseA.Id,stepKey,1,0);
        if(store.ReadProduction(admin,plant).Single(x=>x.Plan.Job.Id==phaseA.Id).Wip!=1751||
           !Reject(()=>store.StageWork(admin,plant,phaseA.Id,stepKey,1,1))||
           !Reject(()=>store.StageWork(admin,plant,phaseA.Id,Id(),1,2))||
           !Reject(()=>store.CancelWork(admin,plant,phaseA.Id))||
           !Reject(()=>store.CompleteWork(admin,plant,phaseA)))return false;
        store.StageWork(admin,plant,phaseA.Id,Id(),1,1);
        store.StageWork(admin,plant,phaseA.Id,Id(),1,1,true);
        store.StageWork(admin,plant,phaseB.Id,Id(),1,1);
        store.StageWork(admin,plant,phaseB.Id,Id(),2,2);
        if(!Reject(()=>store.StageWork(admin,plant,phaseB.Id,Id(),2,2))||
           store.ReadValuedStock(admin,plant).Balances.Single(v=>v.Stock.Sku==material.Sku).Available!=1)return false;
        var phaseC=PhaseJob("C2",1);
        store.PlanWork(admin,plant,phaseC,801,199);
        // Consume two real produced lots. Per-document VAT rounds 1650.22 to 1650 cents.
        var saleId=store.SaveSyntheticOrderDraft(admin,plant,Id(),job.Product.Sku,3,7501);
        var saleOrder=new EncryptedLedgerStore.SaleStep(Id(),saleId,"order","SYN-SO-001",saleId,"SYN-CUST-001",2200,3,0);
        if(!Deny(()=>store.RecordDispatch(viewer,plant,saleOrder))||
           !Reject(()=>store.RecordDispatch(admin,company,saleOrder)))return false;
        store.RecordDispatch(admin,plant,saleOrder);
        if(!Reject(()=>store.PostPaidDraft(admin,plant,saleId,1750,2200))||
           !Reject(()=>store.PostCreditDraft(admin,plant,saleId,1750,2200))||
           !Reject(()=>store.ReceiveAdvance(admin,plant,saleId,1000,2200)))return false;
        EncryptedLedgerStore.SaleStep Ship(EncryptedLedgerStore.WorkOrder source,int qty,string suffix)
        {
            var code=Id();var doc="SYN-DOC-SHIP-"+suffix;
            var move=source.Product with {Reference=code,Document=doc,From=source.Product.To,To="-",Quantity=qty};
            return saleOrder with {Id=code,Kind="ship",Document=doc,Parent=saleOrder.Id,Units=qty,Issue=move};
        }
        EncryptedLedgerStore.SaleStep Change(string kind,string prefix,string parent,long amount,int units=0)=>
            saleOrder with {Id=Id(),Kind=kind,Document="SYN-"+prefix+"-QA",Parent=parent,Amount=amount,Units=units};
        var deposit=store.RecordDispatch(admin,plant,Change("advance","ADV",saleOrder.Id,1830));
        store.RecordDispatch(admin,plant,Change("release","REL",deposit.Id,610));
        var secondAdvance=store.RecordDispatch(admin,plant,Change("advance","ADV-B",saleOrder.Id,611));
        if(!Reject(()=>store.RecordDispatch(admin,plant,Change("release","REL-X",secondAdvance.Id,612)))||
           !Reject(()=>store.RecordDispatch(admin,plant,Change("advance","ADV-X",saleOrder.Id,27454))))return false;
        store.RecordDispatch(admin,plant,Change("release","REL-B",deposit.Id,611));
        var shipB=Ship(phaseB,2,"B");
        var delivery=store.RecordDispatch(admin,plant,shipB);
        if(store.RecordDispatch(admin,plant,shipB)!=delivery||
           !Reject(()=>store.RecordDispatch(admin,plant,Ship(job,2,"OVER"))))return false;
        var shipA=store.RecordDispatch(admin,plant,Ship(phaseA,1,"A"));
        EncryptedLedgerStore.SaleStep Bill(string parent,string suffix)=>saleOrder with {
            Id=Id(),Kind="invoice",Document="SYN-INV-FLOW-"+suffix,Parent=parent,Units=1,Amount=9151};
        var invoiceB=store.RecordDispatch(admin,plant,Bill(shipB.Id,"B1"));
        if(store.RecordDispatch(admin,plant,invoiceB)!=invoiceB||
           !Reject(()=>store.RecordDispatch(admin,plant,Bill(shipB.Id,"BAD") with {Amount=9152})))return false;
        var secondBill=store.RecordDispatch(admin,plant,Bill(shipB.Id,"B2"));
        store.RecordDispatch(admin,plant,Change("void","VOID",secondBill.Id,9151,1));
        var corrected=store.RecordDispatch(admin,plant,Bill(shipB.Id,"B3"));
        if(!Reject(()=>store.RecordDispatch(admin,plant,Change("apply","USE",corrected.Id,1221))))return false;
        store.RecordDispatch(admin,plant,Change("apply","USE",corrected.Id,1220));
        store.RecordDispatch(admin,plant,Bill(shipA.Id,"A"));
        var paidPart=saleOrder with {Id=Id(),Kind="pay",Document="SYN-PAY-PART",Parent=invoiceB.Id,Units=0,Amount=1000};
        store.RecordDispatch(admin,plant,paidPart);
        if(!Reject(()=>store.RecordDispatch(admin,plant,paidPart with {Amount=1001}))||
           !Reject(()=>store.RecordDispatch(admin,plant,Bill(shipB.Id,"DUP")))||
           !Reject(()=>store.RecordDispatch(admin,plant,paidPart with {Id=Id(),Document="SYN-PAY-OVER",Amount=8152})))return false;
        store.RecordDispatch(admin,plant,paidPart with {Id=Id(),Document="SYN-PAY-FINAL",Amount=8151});
        var bankLine=Change("bank","BANK",paidPart.Id,1000) with {Document="SYN-BANK-000000000017"};
        var journalBeforeMatch=store.ReadJournalHistory(admin,plant).Count;
        if(!Reject(()=>store.RecordDispatch(admin,plant,bankLine with {Amount=1001}))||
           !Reject(()=>store.RecordDispatch(admin,plant,bankLine with {Parent=invoiceB.Id})))return false;
        store.RecordDispatch(admin,plant,bankLine);
        if(store.RecordDispatch(admin,plant,bankLine)!=bankLine||
           !Reject(()=>store.RecordDispatch(admin,plant,bankLine with {Id=Id(),Document="SYN-BANK-000000000018"}))||
           !Reject(()=>store.RecordDispatch(admin,plant,bankLine with {Id=Id(),Parent=deposit.Id,Amount=deposit.Amount}))||
           store.ReadJournalHistory(admin,plant).Count!=journalBeforeMatch)return false;
        var salesNote=store.RecordDispatch(admin,plant,Change("credit","CN",invoiceB.Id,9151,1));
        if(!Reject(()=>store.RecordDispatch(admin,plant,Change("credit","CN-X",invoiceB.Id,9151,1)))||
           !Reject(()=>store.RecordDispatch(admin,plant,Change("refund","REF-X",invoiceB.Id,9152))))return false;
        store.RecordDispatch(admin,plant,Change("refund","REF",invoiceB.Id,9151));
        var back=Change("return","DOC",salesNote.Id,1750,1);
        back=back with {Issue=store.ReadDispatch(admin,plant,saleId).Receipt(salesNote,back.Id,back.Document,1)};
        if(!Reject(()=>store.RecordDispatch(admin,plant,back with {Amount=1749})))return false;
        var returnedLot=store.RecordDispatch(admin,plant,back);
        if(store.RecordDispatch(admin,plant,back)!=returnedLot)return false;
        var serialCompany=store.CreateCompany(admin,"SYNTHETIC-SERIAL");
        var sn=order.Receipt with {Reference=Id(),Quantity=1,Serial="SYN-SN-RET"};
        store.PostValuedStock(admin,serialCompany,sn,1250);
        string serialDraft=store.SaveSyntheticOrderDraft(admin,serialCompany,Id(),sn.Sku,1,7501);
        EncryptedLedgerStore.SaleStep SaveSerial(EncryptedLedgerStore.SaleStep e)=>
            store.RecordDispatch(admin,serialCompany,e with {Draft=serialDraft});
        var so=SaveSerial(saleOrder with {Id=Id(),Parent=serialDraft,Units=1});
        var outbound=sn with {Reference=Id(),Document="SYN-DOC-SN-OUT",From=sn.To,To="-"};
        var sent=SaveSerial(so with {Id=outbound.Reference,Parent=so.Id,Kind="ship",Document=outbound.Document,Issue=outbound});
        var billed=SaveSerial(Bill(sent.Id,"SN"));
        var credited=SaveSerial(Change("credit","CN-SN",billed.Id,9151,1));
        var incoming=Change("return","DOC-SN",credited.Id,1250,1);
        var original=store.ReadDispatch(admin,serialCompany,serialDraft).Receipt(credited,incoming.Id,incoming.Document,1);
        if(!Reject(()=>store.PostValuedStock(admin,serialCompany,original,1250))||
           !Reject(()=>SaveSerial(incoming with {Issue=original with {Serial="SYN-SN-WRONG"}})))return false;
        SaveSerial(incoming with {Issue=original});
        if(!Reject(()=>SaveSerial(incoming with {Id=Id(),Document="SYN-DOC-AGAIN",Issue=original with {Document="SYN-DOC-AGAIN"}})))return false;
        var rounding=new EncryptedLedgerStore.DispatchBook(saleId,saleOrder.Customer,2,2,[]);
        var small=invoiceB with {Units=2,Amount=5};
        if(rounding.CreditAmount(small,1)!=3||rounding.CreditAmount(small,2)!=5)return false;
        store.ClosePeriod(admin,plant,month);
        if(!Reject(()=>store.RecordDispatch(admin,plant,paidPart with {Id=Id(),Document="SYN-PAY-CLOSED",
            Parent=store.ReadDispatch(admin,plant,saleId).Steps.Last(x=>x.Kind=="invoice").Id})))return false;
        if(!Reject(()=>store.StageWork(admin,plant,phaseC.Id,Id(),1,0)))return false;
        if(!Reject(()=>store.CorrectSupplier(admin,plant,raw.Id,Id(),"SYN-CN-CLOSED",1,0,Id(),"SYN-DOC-CLOSED")))return false;
        bool VerifyPlant(EncryptedLedgerStore ledger,EncryptedLedgerStore.Session reader)
        {
            var views=ledger.ReadPurchases(reader,plant);
            var balances=ledger.ReadValuedStock(reader,plant).Balances;
            var trial=ledger.ReadTrialBalance(reader,plant);
            long Net(string code)=>trial.Accounts.Single(x=>x.Account==code).NetCents;
            return views.Count==2&&views.All(x=>x.Batch?.Journal==batch.Journal&&x.Balance==0)&&
                ledger.ReadProduction(reader,plant).Single(x=>x.Plan.Job.Id==phaseA.Id) is {Closed:true,Variance:1,ReleasedCost:1750,Wip:0}&&
                ledger.ReadProduction(reader,plant).Single(x=>x.Plan.Job.Id==phaseB.Id) is {Closed:true,Finished:2,Material:2500,Labor:801,Overhead:199,ReleasedCost:3500,Wip:0}&&
                balances.Single(x=>x.Stock.Sku==material.Sku) is {Reserved:1,Available:0}&&
                ledger.ReadWorkPlans(reader,plant).Count==5&&ledger.ReadWorkPlans(reader,plant).Any(x=>x.Job.Id==job.Id)&&
                ledger.ReadCancelledWork(reader,plant).Single()==cancelledJob.Id&&Net("9198")==-2002&&Net("9199")==-499&&Net("9200")==0&&Net("9201")==1&&
                ledger.ReadWorkOrders(reader,plant).Single().Journal==posted.Journal&&
                ledger.ReadDispatch(reader,plant,saleId) is {Shipped:3,Invoiced:3,Outstanding:17082,Advance:0}&&
                ledger.ReadDispatch(reader,plant,saleId).Steps.Single(x=>x.Kind=="bank")==bankLine&&
                Net("9104")==17082&&Net("9105")==-15002&&Net("9106")==-3300&&Net("9108")==1220&&Net("9109")==0&&
                balances.Count==3&&balances.Single(x=>x.Stock.Lot=="SYN-LOT-B1").ValueCents==1750&&balances.Single(x=>x.Stock.Lot=="SYN-LOT-FINAL").ValueCents==6000&&
                balances.Sum(x=>x.ValueCents)==9000&&trial.Balanced&&Net("9191")==9000&&Net("9192")==0&&
                Net("9193")==3500&&Net("9194")==2200&&Net("9195")==0&&Net("9196")==-12200&&Net("9197")==0&&
                ledger.ReadPurchaseDocument(reader,plant,batchId).Length>0&&ledger.ReadPurchaseDocument(reader,plant,creditId).Length>0;
        }
        if(!VerifyPlant(store,admin))return false;
        var backup=Path.Combine(root,"procurement-recovery.finai");
        PortableEncryptedLedgerBackup.Export(store,backup,RecoveryPhrase);
        var target=Path.Combine(root,"restored-procurement-vault");
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(backup,target,RecoveryPhrase);
        using var restored=EncryptedLedgerStore.OpenExisting(target);
        var recovered=restored.Authenticate(login,phrase);
        var recoveredAdmin=restored.Authenticate(Admin,Password);
        return recovered is not null && recoveredAdmin is not null && restored.VerifyRecoveryIntegrity() &&
           Verify(restored,recovered)&&VerifyGroup(restored,recoveredAdmin)&&VerifyPlant(restored,recoveredAdmin)&&
           restored.ReadDispatch(recoveredAdmin,serialCompany,serialDraft).Outstanding==0&&
           restored.ReadValuedStock(recoveredAdmin,serialCompany).Balances.Single() is {ValueCents:1250,Stock.Serial:"SYN-SN-RET"}&&
           restored.ReadTrialBalance(recoveredAdmin,serialCompany).Balanced&&restored.ReadClosedThrough(recoveredAdmin,other)==month&&
           restored.ReadPurchases(recoveredAdmin,other).Single(x=>x.Order.Id==open.Id).Outstanding==15250;
    }

    private static bool CheckReturnBalance(EncryptedLedgerStore ledger,EncryptedLedgerStore.Session reader,string company)
    {
        var balance=ledger.ReadTrialBalance(reader,company);
        long Net(string code)=>balance.Accounts.Single(x=>x.Account==code).NetCents;
        return balance.Balanced && balance.DebitCents==117600 && balance.CreditCents==117600 &&
            Net("9101")==10000 && Net("9108")==-12200 && Net("9103")==2200 &&
            Net("9102")==0 && Net("9104")==0 && Net("9105")==0 && Net("9106")==0 && Net("9107")==0 &&
            ledger.ReadJournalHistory(reader,company).Count==2 && ledger.VerifyAudit(reader,company);
    }

    private static bool CheckPaidSale(EncryptedLedgerStore ledger, EncryptedLedgerStore.Session admin, string[] expected)
    {
        var viewer = ledger.Authenticate(Viewer, ViewerPassword);
        if (viewer is null || ledger.Authenticate(Viewer, ViewerPassword+"-wrong") is not null)
            return false;
        var receipt = ledger.ReadPaidDraft(viewer,expected[0],expected[2]);
        if (receipt is null || receipt.JournalId!=expected[4] ||
            receipt.UnitCostCents!=5000 || receipt.RateBps!=2200 ||
            receipt.Sale.Cost!=10000 || receipt.Sale.Revenue!=15000 ||
            receipt.Sale.InputTax!=2200 || receipt.Sale.OutputTax!=3300 ||
            receipt.Sale.TaxDue!=1100 || receipt.Sale.Result!=5000 || receipt.Sale.Cash!=6100 ||
            receipt.Sale.Turnover!=71000) return false;
        var balance=ledger.ReadTrialBalance(viewer,expected[0]);
        if (!balance.Balanced || balance.DebitCents!=71000 || balance.CreditCents!=71000 ||
            ledger.ReadJournalHistory(viewer,expected[0]).Count!=1 ||
            ledger.ReadJournalHistory(admin,expected[1]).Count!=0 ||
            !ledger.VerifyAudit(admin,expected[0])) return false;
        try { ledger.ReadPaidDraft(viewer,expected[1],expected[2]); return false; }
        catch (UnauthorizedAccessException) { }
        try { ledger.PostPaidDraft(viewer,expected[0],expected[2],5000,2200); return false; }
        catch (UnauthorizedAccessException) { }
        viewer.Revoke();
        try { ledger.ReadPaidDraft(viewer,expected[0],expected[2]); return false; }
        catch (UnauthorizedAccessException) { }
        return ledger.ReadJournalHistory(admin,expected[0]).Count==1;
    }
}
