# FinAI persistent development handoff
Updated: 2026-12-16

## Read before development
Read this file, docs/MASTER_PLAN_V4.md, docs/FINAI_MODULE_CATALOG_V4.json, docs/SP03_ACCEPTANCE_EVIDENCE_20261215.md and GitHub issue #382. Inspect current branch HEAD, open PRs and CI before acting; this snapshot is not a substitute for live repository state.

## Current baseline
Integration branch: integration/sp01-4. PRs #374–381 merged into integration branch, 35 successful PR-head workflow runs verified. Formal baseline 8/20 (40%); P09–P12 not accepted. Evidence commit f8594db13110d5f24b1f70fbbf31ad440e48db7c. No new business implementation after PR381 verified in this snapshot. Next implementation issue: #382.

## Next work
Implement missing P09–P12 acceptance criteria after inspecting existing code: paid invoice corrections and official document formats, multi-level MRP, external adapter retry/failure contracts, KPI traceability and accessibility. Avoid reimplementing existing advance, stock, subcontracting and recovery scenarios. Use feature branch and PR into integration/sp01-4; verify candidate before main integration. Update formal percentage only with evidence.

## Safety
FinAI/e-integrator.si only. User confirms dedicated independent einteg86 cPanel account; do not repeat general isolation proof unnecessarily, but retain per-deployment target identity, paths, database, integrity, tests and rollback checks. Never touch Laskoteka, STNG, shared cPanel/SSH or laskot48 (read-only). Synthetic data only until formal QA. No public production without explicit approval. Issue #382 excludes hosted deployment. No secrets in repository or logs.

## Mandatory handoff after each cycle (proposed operational convention)
Record UTC date, agent, branch, exact commit and PR, implemented behavior, test run IDs and outcomes, remaining acceptance gaps, next actionable task, blockers, approvals and deployment status. Update this document and relevant issue/master plan in the same PR where practical. Do not mark untested work PASS. New agents must read latest handoff and reconcile against live GitHub state before editing. NN means continue approved work, not approve restricted operations.

## Development Memory 1.1 checkpoint
PR #383 merged at 516c60476a12ed4439394a8b9979d5fe4f64c781; PR-head workflow 49672088370 PASS. Read-only validation and revision evidence artifacts enabled. Persistent registry auto-write and stale-record detection remain open; do not confuse artifacts with durable registry updates. Next business task remains #382. Formal acceptance remains 8/20. No hosting or business code changes.

## SP03 P10 pending implementation
PR #384, feature/sp03-mrp-safe-cost, head 264910056db92c3e67311e488b8a7d0069b28c04: pre-multiplication exact-integer cost guard and regression test. Ready for review; CI not yet verified. Do not merge until targeted test passes. Existing multi-level BOM and cycle detection already implemented. Next: verify CI, then P09 paid invoice correction. Formal 8/20 unchanged.

## P10 arithmetic integration
PR #384 merged at 75ecbd814583c2fbe4ac77b3313fedc9ee2c6c0f. PR-head CI runs 49672932542, 49672932533, 49672932543 succeeded. Exact merge-head CI not yet verified. Next P09; P10 formal acceptance remains open.

## P09 paid invoice corrections — implementation boundary
Reviewed FinanceBook, BankBook, UnifiedFinancialPreview and CommercePostingBridge. Existing credit guard prevents credit exceeding unpaid balance; retain until coordinated refund support is tested. BankBook replays invoices before bank statements; historical payment/refund validation must respect event chronology and cutoff. Bridge currently accepts positive settlements only. Inspect UnifiedJournal, FinancialStatements and open-item persistence before changes. Require partial/full paid credit, refund direction and cap, replay/idempotency, cross-period and locked-period tests, tenant isolation, balanced GL and tax reconciliation. No implementation or new tests yet. Issue #382 remains next; formal 8/20 unchanged.
