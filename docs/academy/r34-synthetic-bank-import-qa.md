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
Matching suggestions and manual confirmation are separate follow-on work.
