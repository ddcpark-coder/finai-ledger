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

## Consolidated release checkpoint — 2026-12-16
PR #407 exact head 7cd34a4ffdf0fd993b537a298ca954450bcf796a: 21/21 workflow conclusions success.
Main merge aeea05114bcc35bbf34169bb79d8d23a7bde293c. Protected synthetic Hiper M API stage/promotion 49920161495 and web publish 49920161335 (retry, exact marker and HTTPS) PASS; evidence in issue #382 comment 7787813041. This is not live-data approval.

| Package | Verified internal evidence at #407 | Remaining acceptance boundary |
|---|---|---|
| P09 | Laravel 49919098980: advance, paid credit/refund, partial settlement, period lock and source-linked return; 49919099009 pinned synthetic 380/381 XSD, 49919099036 procurement/DMS | Official EN 16931 validation and independent signature acceptance; review complete document chain against official scope |
| P10 | Laravel 49919098980: nested BOM/free lots/cross-branch cycle; procurement, subcontracting, independent inspection, serial valuation, balanced GL, replay, encrypted portable restore, approval-based CRM-to-cash; platform QA 49919099036/49919099113/49919099159 | Direct CRM-to-cash full-path candidate and package acceptance review |
| P11 | Laravel 49919098980 and browser 49919099054: signed synthetic WooCommerce/Shopify, two warehouses, retry/deferred acknowledgement, concurrency, linked returns; synthetic POS reconciliation/audit | External provider/device acceptance (no actual payment or provider traffic) |
| P12 | Browser 49919099054: signed-in Chromium 390/1366, nine KPI keyboard drill-downs, source filter, permissions-dependent archive/POS UI, light/dark axe scan | Targeted computed contrast and server-side browser-session denial candidates; independent accessibility and official document gate |

Foundation run 49919098980 reported 212 tests and 4716 assertions. This checkpoint does not count unexecuted tests as PASS.

## Final acceptance candidate
Add the same full persistent CRM/manufacturing/financial workflow for direct approval mode, retain the two-person approval path, and reject superfluous approval in direct mode. Add numeric contrast samples independent of axe's incomplete assessments and explicit authenticated viewer write/cross-tenant rejection. Candidate CI pending; no new Hiper M publish requested for these targeted QA and small preview styling changes. Formal baseline 8/20 remains pending complete package evidence.
