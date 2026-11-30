using System;
using System.Collections.Generic;
using System.IO;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record AccountCardLine(string JournalId, string CreatedUtc,
        string Memo, int LineNumber, long DebitCents, long CreditCents, long RunningBalanceCents);
    internal sealed record AccountCard(string Account, IReadOnlyList<AccountCardLine> Lines,
        long DebitCents, long CreditCents)
    {
        internal long BalanceCents => checked(DebitCents - CreditCents);
    }

    // Read-only synthetic history. No posting, period closing or tax processing.
    internal AccountCard ReadAccountCard(Session session, string companyId, string account)
    {
        companyId = ValidateUuid(companyId);
        if (account is null || account.Length is < 4 or > 6 ||
            !System.Linq.Enumerable.All(account, char.IsAsciiDigit))
            throw new ArgumentException("Invalid synthetic account");
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: false);
        using (var exists = db.CreateCommand())
        {
            exists.CommandText = "SELECT 1 FROM accounts WHERE company_id=$company AND code=$account;";
            exists.Parameters.AddWithValue("$company",companyId);
            exists.Parameters.AddWithValue("$account",account);
            if (exists.ExecuteScalar() is null) throw new ArgumentException("Unknown account");
        }
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT j.journal_id,j.created_utc,j.memo,l.line_no,l.debit_cents,l.credit_cents
            FROM journal_lines l
            JOIN journals j ON j.company_id=l.company_id AND j.journal_id=l.journal_id
            WHERE l.company_id=$company AND l.account_code=$account AND j.sealed=1
            ORDER BY j.created_utc,j.journal_id,l.line_no
            LIMIT 10001;
            """;
        cmd.Parameters.AddWithValue("$company",companyId);
        cmd.Parameters.AddWithValue("$account",account);
        var rows = new List<AccountCardLine>();
        long debit = 0, credit = 0;
        using var reader = cmd.ExecuteReader();
        checked
        {
            while (reader.Read())
            {
                if (rows.Count >= 10000)
                    throw new InvalidDataException("Synthetic account card exceeds supported row count");
                var d = reader.GetInt64(4);
                var c = reader.GetInt64(5);
                debit += d;
                credit += c;
                rows.Add(new AccountCardLine(reader.GetString(0),reader.GetString(1),
                    reader.GetString(2),reader.GetInt32(3),d,c,debit-credit));
            }
        }
        return new AccountCard(account,rows.AsReadOnly(),debit,credit);
    }
}
