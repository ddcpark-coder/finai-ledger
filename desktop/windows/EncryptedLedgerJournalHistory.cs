using System;
using System.Collections.Generic;
using System.Globalization;
using System.IO;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record JournalHistoryRow(string JournalId, string CreatedUtc, string Memo,
        long DebitCents, long CreditCents, int LineCount);

    // Creation time only, not an accounting date or fiscal period.
    // Read-only synthetic journal history, bounded without silent truncation.
    internal IReadOnlyList<JournalHistoryRow> ReadJournalHistory(Session session, string companyId,
        DateTimeOffset? fromUtc = null, DateTimeOffset? untilUtc = null)
    {
        companyId = ValidateUuid(companyId);
        if (fromUtc.HasValue && untilUtc.HasValue && fromUtc.Value >= untilUtc.Value)
            throw new ArgumentException("Invalid creation interval");
        using var db = OpenDb();
        RequireRole(db, session, companyId, write: false);
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT j.journal_id,j.created_utc,j.memo,
                   COALESCE(SUM(l.debit_cents),0),COALESCE(SUM(l.credit_cents),0),COUNT(l.line_no)
            FROM journals j
            LEFT JOIN journal_lines l ON j.company_id=l.company_id AND j.journal_id=l.journal_id
            WHERE j.company_id=$company AND j.sealed=1
              AND ($from IS NULL OR j.created_utc >= $from)
              AND ($until IS NULL OR j.created_utc < $until)
            GROUP BY j.journal_id,j.created_utc,j.memo
            ORDER BY j.created_utc,j.journal_id LIMIT 10001;
            """;
        cmd.Parameters.AddWithValue("$company",companyId);
        cmd.Parameters.AddWithValue("$from",(object?)fromUtc?.ToUniversalTime().ToString("O",CultureInfo.InvariantCulture) ?? DBNull.Value);
        cmd.Parameters.AddWithValue("$until",(object?)untilUtc?.ToUniversalTime().ToString("O",CultureInfo.InvariantCulture) ?? DBNull.Value);
        var rows = new List<JournalHistoryRow>();
        using var reader = cmd.ExecuteReader();
        while (reader.Read())
        {
            if (rows.Count >= 10000) throw new InvalidDataException("Synthetic journal history exceeds row limit");
            var debit = reader.GetInt64(3);
            var credit = reader.GetInt64(4);
            var count = reader.GetInt32(5);
            if (debit <= 0 || debit != credit || count is < 2 or > 100)
                throw new InvalidDataException("Invalid sealed synthetic journal");
            rows.Add(new JournalHistoryRow(reader.GetString(0),reader.GetString(1),reader.GetString(2),
                debit,credit,count));
        }
        return rows.AsReadOnly();
    }
}
