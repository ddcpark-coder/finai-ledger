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

`cd backend && php artisan test --filter=test_bank_import_suggests_only_a_unique_exact_receivable_without_allocating`

Manual confirmation, payable suggestions, bank feeds and posting are not
implemented.
