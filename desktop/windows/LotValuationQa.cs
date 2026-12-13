using System;
using System.IO;
using System.Linq;
using System.Text.Json;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

/// <summary>Local synthetic valuation-to-ledger conformance, not a local stock engine.</summary>
internal static class LotValuationQa
{
    internal static bool SelfTest()
    {
        using var stream=typeof(LotValuationQa).Assembly.GetManifestResourceStream("FinAI.QA.R87")
            ?? throw new InvalidDataException("Missing LOT fixture");
        using var doc=JsonDocument.Parse(stream);
        var f=doc.RootElement;
        if(f.GetProperty("schema").GetString()!="finai.lot.valuation.qa.v1" ||
           !f.GetProperty("syntheticOnly").GetBoolean() || f.GetProperty("currency").GetString()!="EUR") return false;
        long Num(string key,long max=100000000) {
            var n=f.GetProperty(key).GetInt64();
            if(n<0||n>max)throw new InvalidDataException("Invalid fixture");
            return n;
        }
        var pieces=Num("receiptPieces",10000);var price=Num("unitCents");
        var issued=Num("issuedPieces",10000);var moved=Num("transferPieces",10000);var loss=Num("countLossPieces",10000);
        if(price==0||issued==0||loss==0||moved==0||issued+moved+loss>pieces)return false;
        var left=pieces-issued-moved-loss;
        var received=checked(pieces*price);var outgoing=checked(issued*price);
        var adjustment=checked(loss*price);var closing=checked((left+moved)*price);
        if(received!=Num("expectedReceivedCents")||outgoing!=Num("expectedIssuedCents")||
           adjustment!=Num("expectedAdjustmentCents")||closing!=Num("expectedClosingCents")||
           received-outgoing-adjustment!=closing||
           !f.GetProperty("expectedLocationPieces").EnumerateArray().Select(x=>x.GetInt64()).SequenceEqual(new[]{left,moved}))return false;
        // The isolated encrypted store is the actual native ledger persistence path.
        // Semantic account numbers are QA only, not a statutory mapping.
        var root=Path.Combine(Path.GetTempPath(),"finai-lot-r87-qa-"+Guid.NewGuid().ToString("N"));
        const string password="QA-only-synthetic-lot-passphrase-2026";
        string company,receiptId,issueId,countId;
        var key=Guid.NewGuid().ToString("D");
        EncryptedLedgerStore.Line[] receipt=[new("3100",received,0),new("2200",0,received)];
        EncryptedLedgerStore.Line[] issue=[new("4300",outgoing,0),new("3100",0,outgoing)];
        EncryptedLedgerStore.Line[] count=[new("4390",adjustment,0),new("3100",0,adjustment)];
        try {
            using(var store=EncryptedLedgerStore.CreateNew(root,"qa.lot",password)){
                var admin=store.Authenticate("qa.lot",password)??throw new InvalidDataException("QA login");
                company=store.CreateCompany(admin,"Synthetic LOT R87");
                foreach(var account in new[]{"3100","2200","4300","4390"})store.RegisterAccount(admin,company,account);
                receiptId=store.Post(admin,company,key,"Synthetic LOT receipt",receipt);
                issueId=store.Post(admin,company,Guid.NewGuid().ToString("D"),"Synthetic LOT issue",issue);
                countId=store.Post(admin,company,Guid.NewGuid().ToString("D"),"Synthetic LOT count loss",count);
                try {store.Post(admin,company,key,"Duplicate LOT receipt",receipt);return false;}
                catch(SqliteException) {}
                if(!store.VerifyAudit(admin,company))return false;
            }
            using(var store=EncryptedLedgerStore.OpenExisting(root)){
                var admin=store.Authenticate("qa.lot",password)??throw new InvalidDataException("QA reopen");
                var rows=store.Lines(admin,company,receiptId).Concat(store.Lines(admin,company,issueId))
                    .Concat(store.Lines(admin,company,countId)).ToArray();
                return rows.Length==6 && rows.Sum(x=>x.DebitCents)==rows.Sum(x=>x.CreditCents) &&
                    rows.Where(x=>x.Account=="3100").Sum(x=>x.DebitCents-x.CreditCents)==closing &&
                    store.VerifyAudit(admin,company);
            }
        } finally {if(Directory.Exists(root))Directory.Delete(root,true);}
    }
}
