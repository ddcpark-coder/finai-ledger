# FinAI — DEVELOPMENT STATUS

Baseline 2026-12-01; inspected main after PR #234, c36d044a62e0f58046fd9149a396ebfd2a384973. This is a conservative inventory, not a new end-to-end certification. Status: implemented = source exists; tested = identified test passed; merged = main; deployed = verified deployment log; production-ready requires separate GO. No percentages without measurable acceptance criteria.

## Verified release evidence
- WEB: commit 48c380a749a6b0e5adee777fb0bcfea39fda3b1d; [run 46498454158](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46498454158), FINAI_LIVE_SMOKE=PASS and FINAI_HIPERM_PUBLISH=PASS. Historical evidence, not current live probe.
- API: commit ef678729496c9ab6262a472736b23f15a8535175; [run 46499745549](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46499745549), FINAI_API_STAGE/PROMOTE=PASS. Public login remains gated; membership mutation local/testing only.
- Windows: [PR #234](https://github.com/ddcpark-coder/finai-ledger/pull/234) merged c36d044a62e0f58046fd9149a396ebfd2a384973; [build run 46527440976](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46527440976), [crypto QA 46527440967](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46527440967), [idle QA 46527440358](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46527440358) PASS at PR head 4119e1797fce259e0f67a9702b78d0a012f84386. Unsigned candidate, not independently verified installed release or interactive UI test.
- Mobile: field PWA and encrypted synthetic outbox source exist; independent native release not established.

## Module inventory (source inspection; earlier QA not repeated)
| Domain | WEB/API | Windows/Mobile | Gap |
|---|---|---|---|
| Identity | AuthWorkspace and company/member API; membership write local/test | Encrypted native test vault | Real app workspace not bound end-to-end to authenticated context; public auth gated |
| Incoming invoice | IncomingInvoicesWorkspace, demo controller, NEXT29 approved synthetic workflow and journal preview | Native order drafts, journal read views | Demo table differs from real schema; NEXT29 is service-only, no full document-to-posting flow |
| Accounting | Real schema and isolated synthetic services; journal preview API | Sealed synthetic Post core, trial balance, account cards, history, journal detail | No real posting permission; shared accounting-date/period contract, source linkage, reversals, reconciliation needed |
| Sales/CRM | Quotes, Orders, Issued, CRM workspaces; synthetic pipeline/graph | Synthetic order drafts; field PWA | Shared demo model in memory, separate static examples, no verified durable cross-platform commercial chain |
| Inventory/production | Inventory, Procurement, Projects, commerce synthetic QA | No confirmed complete native workflow | Multiwarehouse transaction continuity, production costing, work orders and valuation not certified |
| Documents/partners/catalog | Workspaces present | Local draft/queue proofs | Document-to-ledger linkage and shared master data not certified |
| Bank/VAT/FURS | Banking, Vat, Edavki workspaces; readiness/demo docs | No confirmed complete native workflow | Provider sandbox, tax/legal validation, accounting reconciliation |
| Mobile | Field PWA, synthetic receipt sync API | Encrypted transfer and signed acknowledgment proofs | Full device QA and bidirectional sync not verified |
| Control | QA fingerprints + impact report, central palette, local release report | Windows palette partly centralized | No trusted PASS reuse yet; live authenticated master not built; differential update not active |
| Academy/Marketing/Commercial | Draft help and plans | No final signed installer or published academy | Actual recordings, complete manuals, claims validation, licenses/packages/support |

## R3.1 next execution
Use existing real-schema synthetic approval and preview service, not a second accounting engine. First inspect contract and fixture for ApproveIncomingInvoice, PreviewSyntheticDraftJournal, PostJournal and the NEXT29 workflow; distinguish demo UI data from real-schema fixtures. Build a deterministic shared acceptance case for EUR integer cents, source identity, tax assumptions, approved proposal, accounting date and balanced entries. Link authenticated active company to isolated pilot; no public write endpoints. Verify matching WEB/Laravel and Windows outputs with explicit boundary checks, audit/idempotency and negative cases; document any platform gap. Do not equate preview and posting. Separate accounting date/period migration from deployment. No real data.

## Open safety/quality work
- The inspected DemoIncomingInvoicesController uses an explicit flag but lacks an environment check in companyAccess; verify intended staging behavior and harden before any broader activation. No change to that flag authorized here.
- Existing QA registry paths include a real navigation test, but broad dependency coverage and trusted evidence reuse are not demonstrated. Preserve mandatory CI; avoid manual repeats. Windows build path filters need review for shared UI dependencies.
- Web deployment readiness diagnostic previously reported auto publish NO while actual publish marker was PASS; reconcile diagnostic before relying on it.
- Public login, real-data processing, legal/accounting certification, signed Windows installer and clean offline device QA remain blocked pending evidence and approval.

## Next session handoff
Read MASTER_PLAN.md and this register. Complete any open PR after reviewing actual CI. Prioritize R3.1 vertical process over unrelated small UI features; retain Windows and Mobile in acceptance criteria. Record new commits and CI evidence here. No manual action currently required.

## R3.1A — completed 2026-12-01
PR #236 merged at 8d07bf876a59a96e65d3d344e329a1e25a583d2c. Seven successful CI runs: browser 46609510525, Laravel foundation 46609510367, invoice workflow 46609510400, API artifact 46609510397, Windows crypto 46609510664, desktop build 46609510618, installer QA 46609510348. Same synthetic 67100-cent balanced journal tested across browser preview, Laravel isolated posting and native encrypted fixture. No live synchronization or Windows fiscal-period enforcement proven. No new public production approval.

## R3.1B — proposed authenticated review
Read-only GET for reviewed synthetic invoices, local/testing only, both existing server flags, authenticated active-company session, existing approval/post permissions and workflow checks. Opt-in frontend build flag NEXT_PUBLIC_FINAI_SYNTHETIC_REVIEW_ENABLED defaults off; manual numeric synthetic invoice ID, no automatic listing or creation, no posting. UI clears old responses on company change/input change. CI and interactive UI acceptance required before claiming verified end-to-end behavior. Next: isolated fixture discovery and approval workflow, native fiscal period/source identity, Mobile capture. No deployment activation authorized.

## R3.1B — completed 2026-12-01
PR #237 merged at 23090c3a662aae5074524242b4f908f7e6864e36. All eight PR workflows succeeded: 46612531451, 46612531804, 46612531828, 46612531478, 46612531446, 46612531380, 46612531406, 46612531706. The authenticated review remains a local/testing-only pilot and default-off frontend; generic browser QA does not prove interactive end-to-end pilot operation.

## R3.1C — candidate discovery (proposed)
Tenant-scoped, bounded GET-only list of already approved EUR synthetic invoice candidates with accepted synthetic proposals and linked draft journals. Returns only numeric IDs and exact SYN-INV references, maximum 50 candidates per page; next cursor available if more rows exist. Eligibility is not an authorization to post, nor a guarantee that a preview is valid. Preview revalidates the full workflow and permissions. UI replaces manual IDs with selection, refresh and next page; clears stale responses. No create/approval/posting writes or production activation. Pending CI and pilot UI acceptance. Next: controlled synthetic approval actions, Windows accounting periods and Mobile capture.

## R3.1C — merged 2026-12-01
PR #238 merged at b0ed16657f54d680f12161b483cf5f419bf8f99f. Eight successful PR workflows: 46613181013, 46613181015, 46613180925, 46613181029, 46613181187, 46613181060, 46613181025, 46613181063. No production activation; authenticated pilot UI remains default off.

## R3.1C2 — proposed two-stage human confirmation
Local/testing only with both existing flags; active-company session, approval and ledger permission checks. Strict synthetic document marker, bounded pending list, validated draft and proposal preview. Explicit approve then accept, with separate snapshots bound to actor and source rows; existing audited services reused. Read-only review and narrow CSRF-protected confirmation route, never posting. UI displays document/accounting dates, amounts and lines, refreshes approved picker after confirmation. Tests pending: tenant, missing confirmation, wrong/stale snapshot, repeated action, production denial and draft unchanged. No general production concurrency or interactive pilot certification. Next: controlled synthetic case intake, Windows accounting dates/periods and Mobile capture. No migration or activation.

## R3.1C2 — merged
PR #239, main ff9c712238d810a021ce4f2aee4eb8d65e2ab37b. First CI failed due to test expecting 404 without valid CSRF after switching env to production; corrected test checks 419 then 404 with matching token. All eight corrected-head CI runs succeeded: 46618004687, 46618004670, 46618004630, 46618004752, 46618004651, 46618004577, 46618004525, 46618004649. No interactive production or pilot certification.

## R3.1C3 — proposed configurable document approval policies
User requirement 2026-12-01: every document type must support direct operation without additional internal approval, or approval-required workflow, chosen by company. Default and overrides, owner/admin with settings.manage and MFA, active company and audit, versioned conflict detection. New migration 000027, not applied to any host. Local/testing settings API and default-off settings UI. Shared resolver and supported document type registry; incoming-invoice synthetic pilot direct mode combines two existing audited review actions atomically, retains both guards, explicit action by operator, never posts or sends. Strict workflow remains default. Remaining document modules must be integrated and tested individually (creation/edit/issue/send); Windows/Mobile policy storage and sync not implemented. New policy requires deployment/migration review and approval before any production activation. CI pending. Next: verify direct/approval/override cases, continue R3.1 intake and implement policy-aware document release paths across modules. No production permission granted.

## R3.1C3 — merged 2026-12-01
PR #240 merged at dc0768a409cfc9d7ac21e725ff20b38ec08c0404. Nine successful PR workflows: 46619003753, 46619003817, 46619003800, 46619003761, 46619003815, 46619003877, 46619004021, 46619004152, 46619004092. Disposable MariaDB migration QA succeeded; no host migration or production policy activation authorized. PROJECT_RULES and MASTER_PLAN now contain the new universal approval requirement.

## R3.1C4 — proposed outgoing invoice issuance pilot
Application-only SyntheticPolicyInvoiceIssue wraps existing IssueInvoice and AllocateInvoiceNumber. Local/testing, explicit default-off flag, company-scoped actor permissions and synthetic draft/partner/line/numbering constraints. Direct policy allows an invoice writer without approval privilege to issue a test invoice; approval-required policy requires an authorized approver's audit record matching current draft and policy snapshot. Company row locked against policy edits, draft and lines locked, snapshot invalidated by changed content or policy revision. Existing invoice validation, sequence allocation and audit retained. No HTTP route, no create/edit UI, no mail or ledger posting; no universal integration or live concurrency claim. Tests exercise direct and override modes, cross-tenant denial, duplicate issue, changed draft and policy, approval idempotency, disabled/production guard. Pending CI. Next: guarded synthetic intake/edit and document-delivery pilot, policy integration across document modules, Windows/Mobile. Existing unscoped legacy issue/delivery services must not be exposed directly; harden and verify before activation.

## R3.1C3 deployment blocker — 2026-12-01
Main push WEB run [46620194826](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46620194826), job 142548461314: FINAI_LIVE_SMOKE=PASS, FINAI_HIPERM_PUBLISH=PASS. API run [46620194833](https://github.com/ddcpark-coder/finai-ledger/actions/runs/46620194833), job 142547963388: artifact build passed, FINAI_API_STAGE=PASS, promotion FINAI_API_GATE=DENIED exit 64. Source inspection ops/finai-api-automation.py same_schema() rejects any differing migration manifest; 000027 is new, consistent with the denial, but the sanitized log does not reveal the exact exception. Do not retry promotion or bypass the gate. API active pointer not independently rechecked. Before a separate reviewed migration release: validate isolated identity, target DB, backup/restore, archive SHA256 and pending migration list, review 000027, verify exact previous and proposed manifests, run only authorized migration and reviewed activation, then verify HTTPS/health and blocked public login. No hosting action performed in this cycle. Continue repository work without activating public features.

## R3.1C4 — merged
PR #241 main 47665d39e58115d367d6b3a4db60002458927216. Five successful PR CI runs: 46620712644, 46620712604, 46620712685, 46620712851, 46620712529. Application-only synthetic issued invoice policy pilot, no public UI/send/posting. Push run 46621879481: API staged PASS, promotion DENIED. User authorized a controlled migration.

## Controlled schema migration 000027 — phase A prepared
The actual push artifact 15472228971 was downloaded and ZIP SHA256 matched Actions log. Inner archive d98fc0481b7c66e26a5bf83faec8cc34fc0b19eb6bb49e849ec933fff5bb7797 and manifest acf2d9a2cafb9aa44c29c91acc6fda355dd63fa122c5bad0db31c606fad195b8 pinned. New preflight tool and focused tests, no DDL or pointer update. See operations/finai-r31-migration-000027.md. Current restricted v1 automation denies changed migration manifests and also fixes 122 tables/26 migrations. Controlled schema transition and subsequent reviewed compatible automation required; no retry/bypass. Chat lacks signed-in cPanel terminal; operator must perform Phase A to establish actual host evidence and fresh recovery point. Phase B not executed.
