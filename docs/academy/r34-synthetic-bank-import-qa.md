# R3.4C: synthetic bank statement identity QA

One isolated Laravel test fixture only, requiring testing mode, SQLite
`:memory:`, an explicitly enabled test flag and an active tenant writer.
Accepts a bounded array of synthetic-account transactions, not CSV, bank
files or external integrations. Amounts are signed integer EUR cents.

Transaction identity is company + synthetic bank account + synthetic
transaction reference, not date or amount. Exact replays do not insert a
second row. Same amount/date with a different reference remains a distinct
transaction. The same identity with conflicting content rejects and
rolls back the entire batch.

`cd backend && php artisan test --filter=SyntheticBankStatementImportTest`

No posting, allocation, payment creation, route, hosted migration or release.
The same isolated fixture can suggest a positive EUR receipt against one
open synthetic receivable in the same company. An optional synthetic
open-item reference is trimmed and uppercased when imported. A suggestion
requires a unique exact reference and enough current balance from the
existing settlement ageing view, as of a supplied business date. A missing,
ambiguous, incompatible, future-dated, or over-balance transaction stays
unassigned. Amounts alone never select a match. Suggestions are independent,
read-only projections, not reservations or accounting entries.

`cd backend && php artisan test --filter=test_synthetic_bank_match_confirmation_records_evidence_without_allocating`

An explicit confirmation must present the exact snapshot for the same
operator, company, transaction, account and business date. The current
proposal is recomputed before recording immutable QA evidence and an audit
event in a single transaction. Same-operator exact replay returns the prior
evidence; changed or stale requests are denied. Confirmation does not reserve
the balance, allocate payment or create a journal.

The unassigned QA list distinguishes no proposal, available proposal, and
recorded confirmation evidence. All of these remain financially unassigned:
evidence does not reduce incoming/outgoing totals. Exact EUR-cent totals cover
all rows in the same tenant and synthetic bank account through the supplied
date. Lists use stable ID paging of at most 100 records; totals are unaffected
by paging. No list or suggestion creates financial records.

Payable suggestions, bank feeds and posting are not implemented. Journal
proposal preparation is deferred until the accounting mapping is approved.
