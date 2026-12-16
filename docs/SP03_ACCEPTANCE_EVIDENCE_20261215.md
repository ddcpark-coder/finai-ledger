# SP03 acceptance evidence — 2026-12-15
Scope: FinAI only; synthetic QA; no deployment or formal acceptance.
Baseline integration merge: d44c097f0c081e93e667787e45c3a11c5401e120. PRs 374–381 merged into integration/sp01-4, not main.

## Exact PR-head workflow evidence
All 35 returned workflow runs completed successfully. This is workflow metadata, not independent review of assertions or exact merge-head certification.

| PR | Head | Successful run IDs |
|---|---|---|
|374|25473c388e4c11ff82a136921857d43a8ade3142|49516149125,49516148857,49516148801,49516149293,49516148804|
|375|8c23baa805bacb7a94daf19dab8fd270d01c3849|49517311186,49517311216|
|376|d8e19f685c2bd2860a396f2f05d49fac6dc605ee|49518191210,49518191181,49518191023,49518191062,49518191120,49518191046,49518191013,49518191073,49518191038,49518191044|
|377|be1bdfe74807376af264955f7bd4b85f43621e74|49638363877|
|378|9aead0a1625d5c8d56e09d52bb00465b105e95cb|49639143327,49639143328,49639143373,49639143310,49639143297,49639143300|
|379|8ff15a6177810f19a30c3887110c7817f7c5da98|49655879111,49655878943,49655879025,49655878932,49655879015,49655879103|
|380|10fe64b93fa4b659fab25ef8123c58204f6d4947|49657736841,49657736880,49657736968|
|381|f1acda409502eb94a37177375891c8d61e2dd05b|49658913556,49658913561|

## Open acceptance gates
- P09: paid corrections, advances, official document formats, complete DMS trace; reconcile PR378 evidence.
- P10: multi-level MRP, serial/LOT valuation, quality, subcontracting, both approvals, GL reconciliation and portable restore; map PR374/378/379/380 evidence.
- P11: external webhook contract, retries, failures, concurrency and device contract; map PR375/379 evidence; synthetic adapters do not certify live integrations.
- P12: authenticated UI, keyboard accessibility, KPI source and official documents; map PR375/381 evidence.
- Windows/mobile: PR376 CI evidence is not clean-device acceptance.
- Storage: PR377 synthetic rotation is not hosted activation.

Formal baseline remains 8/20 (40%). Next: inspect actual test assertions against each gate, implement missing cases, verify integration-to-main diff and exact candidate CI before merging. No real data, hosted migrations, deployment or other-project changes. Do not rerun unchanged successful tests unnecessarily.
