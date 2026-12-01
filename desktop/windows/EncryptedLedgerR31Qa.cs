using System;
using System.IO;
using System.Linq;
using System.Text.Json;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    // Called only by the existing isolated encrypted ledger self-test.
    private static bool VerifyR31SharedCase(EncryptedLedgerStore store, Session admin)
    {
        using var stream = typeof(EncryptedLedgerStore).Assembly.GetManifestResourceStream("FinAI.QA.R31")
            ?? throw new InvalidDataException("Missing shared synthetic QA case");
        using var document = JsonDocument.Parse(stream);
        var value = document.RootElement;
        if (!value.GetProperty("syntheticOnly").GetBoolean() ||
            value.GetProperty("currency").GetString() != "EUR") return false;
        var gross = value.GetProperty("grossCents").GetInt64();
        var lines = value.GetProperty("lines").EnumerateArray().Select(row => new Line(
            row.GetProperty("accountCode").GetString()!,
            row.GetProperty("debitCents").GetInt64(),
            row.GetProperty("creditCents").GetInt64())).ToArray();
        var company = store.CreateCompany(admin,"SYN-R31");
        foreach (var account in lines.Select(line => line.Account).Distinct())
            store.RegisterAccount(admin,company,account);
        var preview = store.Preview(admin,company,lines);
        if (preview.PostingAllowed || preview.DebitCents != gross || preview.CreditCents != gross ||
            preview.LineCount != lines.Length || store.ReadJournalHistory(admin,company).Count != 0)
            return false;
        var key = Guid.NewGuid().ToString("D");
        var journal = store.Post(admin,company,key,"R31-SYN-001",lines);
        var detail = store.ReadJournalDetail(admin,company,journal);
        var balance = store.ReadTrialBalance(admin,company);
        if (detail.DebitCents != gross || detail.CreditCents != gross ||
            balance.DebitCents != gross || balance.CreditCents != gross ||
            detail.Lines.Count != lines.Length ||
            !detail.Lines.Select(row=>new Line(row.Account,row.DebitCents,row.CreditCents)).SequenceEqual(lines))
            return false;
        foreach (var account in lines.GroupBy(line=>line.Account))
        {
            var card = store.ReadAccountCard(admin,company,account.Key);
            if (card.DebitCents != account.Sum(row=>row.DebitCents) ||
                card.CreditCents != account.Sum(row=>row.CreditCents)) return false;
        }
        if (!Rejected(() => store.Post(admin,company,key,"R31 duplicate",lines))) return false;
        return store.ReadJournalHistory(admin,company).Count == 1 && store.VerifyAudit(admin,company);
        // Native engine still has no separate fiscal posting date or closed-period enforcement.
    }
}
