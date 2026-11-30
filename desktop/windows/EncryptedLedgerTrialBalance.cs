using System;
using System.Collections.Generic;
using Microsoft.Data.Sqlite;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record TrialBalanceRow(string Account, long DebitCents, long CreditCents)
    {
        internal long NetCents => checked(DebitCents - CreditCents);
    }

    internal sealed record TrialBalance(IReadOnlyList<TrialBalanceRow> Accounts,
        long DebitCents, long CreditCents)
    {
        internal bool Balanced => DebitCents == CreditCents;
    }

    // Synthetic only: read sealed entries in the authenticated company's vault.
    // No posting, period closing, tax calculation or export.
    internal TrialBalance ReadTrialBalance(Session session, string companyId)
    {
        companyId = ValidateUuid(companyId);
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: false);
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT a.code, COALESCE(SUM(l.debit_cents),0), COALESCE(SUM(l.credit_cents),0)
            FROM accounts a
            LEFT JOIN (
                SELECT x.company_id,x.account_code,x.debit_cents,x.credit_cents
                FROM journal_lines x
                JOIN journals j ON j.company_id=x.company_id AND j.journal_id=x.journal_id
                WHERE j.sealed=1 AND x.company_id=$company
            ) l ON l.company_id=a.company_id AND l.account_code=a.code
            WHERE a.company_id=$company
            GROUP BY a.code ORDER BY a.code;
            """;
        cmd.Parameters.AddWithValue("$company", companyId);
        using var reader = cmd.ExecuteReader();
        var rows = new List<TrialBalanceRow>();
        long debit = 0, credit = 0;
        checked
        {
            while (reader.Read())
            {
                var row = new TrialBalanceRow(reader.GetString(0),reader.GetInt64(1),reader.GetInt64(2));
                debit += row.DebitCents;
                credit += row.CreditCents;
                rows.Add(row);
            }
        }
        if (debit != credit) throw new InvalidOperationException("Synthetic trial balance mismatch");
        return new TrialBalance(rows.AsReadOnly(),debit,credit);
    }
}
