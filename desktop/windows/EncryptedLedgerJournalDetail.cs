using System;
using System.Collections.Generic;
using System.IO;

namespace EIntegrator.Desktop;

internal sealed partial class EncryptedLedgerStore
{
    internal sealed record JournalDetailLine(int Number,string Account,long DebitCents,long CreditCents);
    internal sealed record JournalDetail(string Id,string CreatedUtc,string Memo,
        IReadOnlyList<JournalDetailLine> Lines,long DebitCents,long CreditCents);

    internal JournalDetail ReadJournalDetail(Session session,string companyId,string journalId)
    {
        companyId = ValidateUuid(companyId);
        journalId = ValidateUuid(journalId);
        using var db = OpenDb();
        RequireRole(db,session,companyId,write:false);
        using var cmd = db.CreateCommand();
        cmd.CommandText = """
            SELECT j.created_utc,j.memo,l.line_no,l.account_code,l.debit_cents,l.credit_cents
            FROM journals j
            JOIN journal_lines l ON l.company_id=j.company_id AND l.journal_id=j.journal_id
            WHERE j.company_id=$company AND j.journal_id=$journal AND j.sealed=1
            ORDER BY l.line_no;
            """;
        cmd.Parameters.AddWithValue("$company",companyId);
        cmd.Parameters.AddWithValue("$journal",journalId);
        using var reader = cmd.ExecuteReader();
        var rows = new List<JournalDetailLine>();
        string created = "", memo = "";
        long debit = 0, credit = 0;
        checked
        {
            while (reader.Read())
            {
                if (rows.Count >= 100) throw new InvalidDataException("Too many journal lines");
                created = reader.GetString(0);
                memo = reader.GetString(1);
                var number = reader.GetInt32(2);
                var account = reader.GetString(3);
                var d = reader.GetInt64(4);
                var c = reader.GetInt64(5);
                if (number != rows.Count+1 || !((d>0 && c==0)||(c>0 && d==0)))
                    throw new InvalidDataException("Invalid journal line");
                debit += d;
                credit += c;
                rows.Add(new JournalDetailLine(number,account,d,c));
            }
        }
        if (rows.Count == 0) throw new ArgumentException("Sealed journal not available");
        if (rows.Count < 2 || debit <= 0 || debit != credit)
            throw new InvalidDataException("Invalid sealed journal totals");
        return new JournalDetail(journalId,created,memo,rows.AsReadOnly(),debit,credit);
    }
}
