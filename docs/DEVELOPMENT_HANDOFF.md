# FinAI persistent development handoff
Updated: 2026-12-23

## SP05 · pregledano knjiženje

[Postopek in omejitve](SP05_REVIEWED_JOURNAL.md). #427, ločen pregled izdanega računa v pomnilniškem preizkusu. Brez javne aktivacije.

## Cycle II · Work · #411 / #427

[Navodila](CYCLE_II.md). Kandidat 0.1.17, serijska vračila, več avansov, OCR in diagnostika. QA v teku. Formalno 9/20. Brez namestitve.

## SP06 · #411 in #427 · preverjeni izdaji

[Skupni paket in kontrolne vsote](SP06_QA.md). #461 Windows 0.1.16 je opravil 6/6 preverjanj, #462 splet in teren 11/11. Pri Windows je napis 0114_TO_0115 v dnevniku zastarel. Pogoj preverja dejanski različici 0.1.15 in 0.1.16 ter SHA256 izvornega programa. #462 je posodobil tri odvisnosti, revizija Composer brez opozoril. Mešane enote so podprte na ponudbi, naročilu, dobavnici, dokazilu in PDF. Finančni prenos m² in samodejno knjiženje sta izključena. Fizična naprava, serijska vračila in neodvisni prevzem ostajajo odprti. Formalno 9/20.

Preverjanje 51309521325 za #462 iz izvajalca ni doseglo spletne oznake in API. Aktivna izdaja ni preverjena. Objavi WEB in API sta bili preskočeni. Pred namestitvijo ponovno preveri namensko okolje, obnovo in HTTPS.

## SP04.14–16 · #411 · native Windows 0.1.16

Izhodišče #447 in #448 v main. [Postopki in meje](SP04_16.md). Kandidat za sintetični preizkus nadgradnje in obnove. Formalno 9/20. AG ločeno UVD RC06. Brez gostovanja.

## SP06.1–2 · Codex · #427 · feature/sp061-field-controls

Terenski skrbniški izbor štirih modulov v lokalnem okolju ter tri ravni pomoči brez povezave. [Navodila](SP05_3_FIELD_REVIEW.md). Ciljni test odjemalca PASS. Brskalniški preizkus uporablja sintetični PNG, fizična kamera ostaja odprta. Brez vklopa na strežniku.

## SP05.3 / del SP06.1 · Codex · #427 · feature/sp053-delivery-review
Kandidat za lokalno povezovanje pregledanih dokazil. Glej [navodila za preizkus](SP05_3_FIELD_REVIEW.md). Po potrditvi hrambe preveri podjetje, pravice, izbor modulov, naročilo in dobavnico. Ločena potrditev ustvari eno revizijsko povezavo. Lokalna ciljna testa za izrez števk in potrditev povezave sta uspela 2/2. Fizična naprava in finančno knjiženje nista potrjena. Brez sprememb gostovanja. Formalno 9/20.

## Read before development
Read this file, docs/MASTER_PLAN_V4.md, docs/FINAI_MODULE_CATALOG_V4.json, docs/SP03_ACCEPTANCE_EVIDENCE_20261215.md and GitHub issue #382. Inspect current branch HEAD, open PRs and CI before acting; this snapshot is not a substitute for live repository state.

## Current baseline
Integration branch: integration/sp01-4. PRs #374–381 merged into integration branch, 35 successful PR-head workflow runs verified. Formal baseline 8/20 (40%); P09–P12 not accepted. Evidence commit f8594db13110d5f24b1f70fbbf31ad440e48db7c. Later checkpoints below supersede this historical snapshot. Next implementation issue: #382.

## Next work
Use the latest SP03 checkpoint below and docs/TASK_QUEUE.json. Next under #382 is the supplier return UI and authorized archive navigation. Keep feature PRs on integration/sp01-4. Verify the candidate before main integration.

## Safety
FinAI/e-integrator.si only. User confirms dedicated independent einteg86 cPanel account; do not repeat general isolation proof unnecessarily, but retain per-deployment target identity, paths, database, integrity, tests and rollback checks. Never touch Laskoteka, STNG, shared cPanel/SSH or laskot48 (read-only). Synthetic data only until formal QA. No public production without explicit approval. Issue #382 excludes hosted deployment. No secrets in repository or logs.

## Mandatory handoff after each cycle (proposed operational convention)
Record UTC date, agent, branch, exact commit and PR, implemented behavior, test run IDs and outcomes, remaining acceptance gaps, next actionable task, blockers, approvals and deployment status. Update this document and relevant issue/master plan in the same PR where practical. Do not mark untested work PASS. New agents must read latest handoff and reconcile against live GitHub state before editing. NN means continue approved work, not approve restricted operations.

## Development Memory 1.1 checkpoint
PR #383 merged at 516c60476a12ed4439394a8b9979d5fe4f64c781; PR-head workflow 49672088370 PASS. Read-only validation and revision evidence artifacts enabled. Persistent registry auto-write and stale-record detection remain open; do not confuse artifacts with durable registry updates. Next business task remains #382. Formal acceptance remains 8/20. No hosting or business code changes.

## Historical SP03 P10 work before PR #385
PR #384, feature/sp03-mrp-safe-cost, head 264910056db92c3e67311e488b8a7d0069b28c04: pre-multiplication exact-integer cost guard and regression test. Ready for review; CI not yet verified. Do not merge until targeted test passes. Existing multi-level BOM and cycle detection already implemented. Next: verify CI, then P09 paid invoice correction. Formal 8/20 unchanged.

## P10 arithmetic integration
PR #384 merged at 75ecbd814583c2fbe4ac77b3313fedc9ee2c6c0f. PR-head CI runs 49672932542, 49672932533, 49672932543 succeeded. Exact merge-head CI not yet verified. Next P09; P10 formal acceptance remains open.

## Historical P09 boundary before PR #386
Reviewed FinanceBook, BankBook, UnifiedFinancialPreview and CommercePostingBridge. Existing credit guard prevents credit exceeding unpaid balance; retain until coordinated refund support is tested. BankBook replays invoices before bank statements; historical payment/refund validation must respect event chronology and cutoff. Bridge currently accepts positive settlements only. Inspect UnifiedJournal, FinancialStatements and open-item persistence before changes. Require partial/full paid credit, refund direction and cap, replay/idempotency, cross-period and locked-period tests, tenant isolation, balanced GL and tax reconciliation. No implementation or new tests yet. Issue #382 remains next; formal 8/20 unchanged.

## 2026-12-16 UTC • SP03 #382 • Codex
PR #385 merged into integration/sp01-4 at 85e43bed0bfb2d72463a89c5eed20a8ed1a80e52. The MRP permission regression ran after upgrading only vlucas/phpdotenv to 5.8.1. All four checks on 4c04ce9e987e3632b924753ae46d2d43c1895de8 passed.

PR #386, feature/sp03-paid-credits-and-operations, implementation 2ab23e1b71292225af44a6dfc0bc04961e1ea569. The synthetic bank and GL paths now support confirmed credits exceeding open balances. Refunds have distinct references, opposite settlement direction, separate recognition journals and source evidence. A subsequent month can correct a paid invoice without reopening history. The UI accepts nested assemblies and filters KPI sources. The internal signed order adapter bounds acknowledgements with a stable key. See docs/academy/sp01.md.

First CI on #386: Laravel 49745113337 passed (209 feature tests, 4593 assertions), authenticated MariaDB and browser 49745113382 passed (390/1366, automated contrast assessment incomplete), storage/posting 49745113580 and artifact 49745113409 passed. SP01 client 49745113484 failed because its DOM stub lacked selectors. The fixture update exercises nested input serialization. Final checks are recorded below.

### Integrated SP03 results on 2026-12-16 UTC

#386 merged at f179f6b98b134cab7633bdde01c20981f6855721 from d58bd0c6822521cb2d7fc0f61218f3caf4517dcf. All six PR checks passed, including SP01 client 49745525457 and authenticated browser 49745525401. Laravel 49745525455 confirmed both refund directions, cutoff protection, replay, nested material allocation and the synthetic shop flow. See TEST_REGISTRY.json for all final PR runs.

#387, feature/sp03-eslog-linked-credits, implementation 99e9a114755436d170e65cda057d491b26578f31, final head 1cafec7ae5d365a37f8f9a2db65786e1f9876251, merge f4ac3ef0aa25169bdfccefca6a0f016425222b17. Pinned offline XSD review and separate linked 381 reconciliation for the restricted synthetic invoice profile. The public ZIP was unavailable as a valid archive during 49746502690. The workflow now also accepts identical pinned schema bytes from individual EPOS files. Targeted check 49746600111 passed, including split credits of EUR 48.80 and EUR 128.02 against EUR 176.82. Laravel 49746600093 and private artifact 49746600080 passed. See [schema QA](SP03_ESLOG_QA.md).

The final PR runs are evidence for their respective heads only. No hosted deployment, production approval, live business data, migration or package-level acceptance. P09–P12 remain open at 8/20 overall. XSD alone does not establish EN 16931 compliance. Remaining gates include DMS evidence, selected physical returns, transport/device acceptance, independent contrast review and the formal acceptance checklist. Next task in #382 and TASK_QUEUE.json.

## 2026-12-16 · Supplier returns · #389
Integration merge af2100b47f8c34624f26bffda6ecf9ae8837a012. Six checks passed on PR head c3a8183cc71ddd38fef424b60b896edaf4fe7e7f. See TEST_REGISTRY.json. Formal acceptance remains 8/20. Synthetic local/testing only.

POST /api/companies/{company}/demo/sp01/supplierReturn requires orders.read, orders.write, ledger.read and ledger.post. Supply document (fully received purchase order), receipt, sku, lot, quantity (integer 1–10000), invoice (linked posted purchase with explicit VAT rate), credit (unused identifier up to 60 characters), current period and fresh unified preview digest. Include serial when recorded on a single-unit goodsReceipt. Resolve other pending postings first.

The transaction reduces unreserved stock at receipt cost and records a credit against inventory and input tax. A paid excess becomes a receivable until settled by an incoming bank line. The credit posting binds the archive and RT_ note digests. Refresh the preview after a conflict and check the existing credit before resubmission.

The integrated scenario returns EUR 5.00 net from a paid lot and EUR 5.00 net from an unpaid serialized receipt. The EUR 6.10 refund clears the receivable. EUR 5.00 inventory remains after settlement. No deployment, migration or formal package acceptance. See TASK_QUEUE.json for remaining work.

## 2026-12-16 • SP02 integration checkpoint
PR #391 merged at 4611fb41e5c8d9e135f5b74ea8704922c0e07289; #392 merged at 49c66ee96d77e6a83d8a97da257ea8dd1c54abd1. Final PR-head checks recorded in TEST_REGISTRY.json. Supplier return confirmation and archive navigation integrated; deferred acknowledgement recovery uses stable key and explicit timeout. Dedicated return browser scenario and POS failure contract remain open. No hosted changes. Formal 8/20. Next: TASK_QUEUE.json.

## 2026-12-16 • SP03 supplier return browser checkpoint
PR #396 merged at c801ba0f73845d5ebff20cc2e53c32666fad2c37. Exact PR head 8c42a674e1c9c7039049c5c7e6b62996bdae9030, workflow 49778181460 PASS. Unpaid partial return creates one credit journal; paid excess requires a separate refund recognition journal. Browser scenario verifies inventory 500 cents, payable 610 cents, balanced ledger, accounting equation, keyboard confirmation and archive navigation. No runtime changes in the final test correction. Automated contrast remains incomplete. Formal acceptance 8/20; no hosting. Next: POS failure contract and remaining #382 gates. Do not rerun unchanged successful tests solely for this documentation update.

## 2026-12-16 • SP03 consolidated evidence / POS audit UI candidate
Live integration baseline verified unchanged at 5a16ed8af866ab23ae79a3eac73d220e7a9471a6 (#404). #396, #402, #403 and #404 have 13 successful exact PR-head workflow runs verified directly; see TEST_REGISTRY.json. Main remains 125 commits behind integration. #404 adds durable synthetic POS observations and independent reconciliation; this candidate adds a tenant- and user-checked read-only lookup in the existing authenticated workspace, no real payments, retries or posting controls. Local Node syntax for both JS files and client fixture PASS; authenticated browser scenario added for read-only permission, keyboard focus, amount, evidence and refresh. CI pending. No new hosting, schema, main integration or formal acceptance; 8/20 remains pending complete gates. User manages quota manually. Next tasks: issue #382 and TASK_QUEUE.json.

## 2026-12-16 • SP03 CI recovery and POS audit integration
PR #405 merged at 5fdd28925f798ae904d5813d81b61a7fd9a7221e; exact PR head a8288682ea475482699282cfe7707b4bb8793e0f, workflows 49903056042, 49903056096, 49903056104 all PASS. The blocked Docker image pull was replaced by the Ubuntu distribution MariaDB 10.11 package on GitHub-hosted disposable runners; dedicated temporary datadir/socket, loopback 33306 and scoped synthetic DB. Logs confirm MariaDB 10.11.14, authenticated POS read-only browser audit, refund trace, concurrent commerce PASS. No deployment, hosting, migrations or main integration. Formal 8/20, next gates in TASK_QUEUE.json. Do not repeat business CI for this documentation-only checkpoint.

## Consolidated release and final acceptance candidate — 2026-12-16
Merged PR #407 to main at aeea05114bcc35bbf34169bb79d8d23a7bde293c; 21 exact PR-head workflow successes. Protected synthetic Hiper M API and web releases PASS (49920161495 and 49920161335 retry). See issue #382 comment 7787813041 and current evidence matrix. No public live-data approval. New branch feature/sp03-final-acceptance-20261216 adds direct-mode full-path QA and browser numerical contrast/permission checks. CI is not yet verified; merge only after success, formal baseline 8/20 until full gate acceptance. No routine quota checks or new hosting changes for QA-only work.

## 2026-12-17 • SP03 development package review
#408 exact head d309367bc33d1ef854a29748f64d0e03bc4e0160, merge 1e314840a8ed7def0875a0c5e697f1c359fa09f7, 5/5 CI PASS; 213 foundation tests and 4786 assertions. Reviewed platform contract job logs/source from #407. P10 accepted in development scope; formal count 9/20 (45%); phase 1 remains incomplete while P09 is open. P09/P11/P12 internal evidence reviewed; external/independent evidence remains named in TASK_QUEUE.json and SP03_ACCEPTANCE_EVIDENCE_20261215.md. No waiver of real-data/public production, native/device acceptance, independent review or isolation requirements. Prior protected Hiper M #407 remains recorded until any new exact release promotion is actually verified. Next: consolidate verified candidate into main, then continue independently feasible P13/P14 while collecting remaining #382 evidence.

## 2026-12-17 • SP04 P13/P14 start (#411)
Main #409 1cc2e56a393ab270dcca31f0792c729040a5842f; exact PR-head 5/5 PASS; API stage/promote 49928001412 PASS, previous web #407 unchanged. Sync #410 merged 9cf499acf9ce253d0276c9dee7801c1b88137cd4. Formal 9/20 (45%). #382 external evidence remains open. SP04 candidate adds read-only verified native paid-sale receipt (original draft, sealed journal, exact lines and audit), protects confirm/detail modal by idle policy, and upgrades installed EXE QA from draft-only to paid sale with exact balance, viewer/tenant denial, wrong phrase rejection and portable restoration. Candidate CI pending, no real data, local user installation or web/API deployment. No signed or physically disconnected device acceptance yet; next #411.

## SP04.2 • 17.12.2026 • #411
#412 main b1f05aaa2db110df071aa1c03125a085886b0bba, exact head 0cd69070e347f7029ca9d73c3c59c416118fa352, CI 5/5 PASS; installer 50004095409, crypto 50004095528; prior setup 0.1.1 SHA256 5657366D7B01F5961E0DA06389701EDB25DAE37CB271AA180AE0BC52996F0B0A. This candidate implements complete paid customer return without changing original journal or supplier purchase, plus protected native UI and exact restored balances. Installer 0.1.2 tests upgrade from prior verified artifact (pinned source fallback), versions and different executable hash. CI pending. Physical clean offline device and broader standalone business engine remain not accepted. No real data, signed release or hosting change. Detailed plan to active synthetic WEB/Windows/Mobile test release: FINAI_TEST_ACTIVE_ROADMAP_V4.md.

## SP04.3 • 17.12.2026 • #411
#413 merged 867e78ef3722bf9a0191ea59e3cf38cb09fb8ad8, exact head 10ceb6c591faeeefec31d682c5d2fc0e345e2aab, 6/6 PASS. Original 0.1.1 to 0.1.2 upgrade, paid return and portable restore verified, 50009225324, SHA256 140CB53F004D4214D3051BDF4DA56687BAF6DB9AE042A99A583E3028C87476E3. New candidate adds a local synthetic credit sale with supplier paid and customer receivable, exact partial and final settlements, persisted references, overpay rejection, tenant/read-only denial and backup/restore. New 0.1.3 setup checks exact original 0.1.2 upgrade. CI pending. No new hosting or actual payments. Formal 9/20; remaining offline business scope, physical device, and external gates open.

## SP04.4 • 17.12.2026 • #411
#414 merged a0d587dada3861c69ed63cff05d79cd550d60247, head deeedf20fc132afdefb6626125f9cdf05140f754 6/6 PASS; actual 0.1.2→0.1.3 upgrade and receivable restore 50044880132 PASS, SHA256 3B9635EB410BC2AAA4197A3A029FFBC00BCB74ACED55B2623118E0E5E22C5454. Candidate partial credit note reverses returned stock cost, sales and cumulatively rounded VAT, only within outstanding receivable; no cash refunds. Admin-only monotonic UTC close persisted as audit event and SQLite insert trigger protecting older binaries; no reopening. QA checks 27454 gross, credits 18302, settlement 9152, balanced 116508 each, denial, isolation and encrypted restore; candidate 0.1.4 checks actual original 0.1.3 upgrade. CI pending. Formal 9/20, advances, full inventory/LOT/DMS, physical offline device and independent gates open. No hosting or real data.

## SP04.5 • 17.12.2026 • #411
#415 merged 5649603d60b8d8906f2d5ca601c5c5e7712a482a, exact head 8717b18c36e5ef43b6de1c1ea28a80c9515a9db4 6/6 PASS. Original 0.1.3→0.1.4 upgrade 50103513353, SHA256 949895814476D4DEAB0C7B9A2A3DDAC48F2BD666FB7EC3DD0A504995BEFC84A7. Candidate single synthetic advance received before invoice, immutable linked allocation, matching rate, denial of conflicting retry/overpayments and payments or credits before allocation. Test gross 18300, advance 6100, allocation noncash, final 12200, debit/credit 77100, encrypted restore. No legal VAT acceptance or real transactions; multiple advances/refunds not implemented, older binary downgrade not tested. Candidate 0.1.5 original upgrade CI pending. Formal 9/20. No hosted writes.

## SP04.6 • 17.12.2026 • #411
#416 merged 7c306e69d4716a53131e2ea0f3d24473912210b3; head 4334d1031b1d19eb30c73097dc8586971654a6ed 6/6 PASS. Original 0.1.4→0.1.5 upgrade 50158941328 SHA256 BDAD5DBDD04A187819FF635C8FC8AA2436655FA97919BE2ACD70068740F55FD6. Candidate independent native synthetic quantity stock ledger persisted as canonical stock.move.v1 events in encrypted audit MAC chain: warehouse/LOT/serial, receipt, internal transfer, issue, document reference, immutable idempotency, negative stock and reused serial rejection, tenant roles and period close. QA 10 received, 4 transferred, 1 issued, stock 6+3; serial receive-transfer-issue, denied duplicate, encrypted restoration, no GL postings. Separate quantity model, not integrated valued inventory, no actual document bytes or legal/live acceptance. Candidate 0.1.6 upgrade pending CI. Formal 9/20. No hosted writes.


## SP04.7 • 17.12.2026 • #411
#417 merged 71a0f6765cd8dcea102e717c2e28af0d8e57aa9b, exact head cbd41c38e9171a563e40b993c7ebabb42a6477cd 6/6 PASS, exact 0.1.5 to 0.1.6 upgrade 50162558591 PASS, installer SHA256 4FBE0AAF3C6BD43266FBE67C53DED400923C98D0668C000EFCF2970ADE5D328A. Candidate 0.1.7 separate valued stock in synthetic companies, fixed receipt cost per SKU/LOT/serial, atomic GL journal and encrypted MAC-chained generated stock document bytes/checksum, no GL on transfer. No arbitrary file import, VAT, supplier invoice settlement, existing stock migration or general DMS. Reject mixed quantity-only/valued history, conflicting costs/documents, oversell, viewer and foreign access, closed period. Target 10×1250 cents received, transfer 4, issue 1, ending value 11250, balanced turnover 13750; encrypted archive recovery. CI pending. No new hosting or real data; P13/P14 and independent gates open, formal 9/20. Next: connect procurement to actual receipts/invoices, DMS supporting documents, mobile acceptance and physical offline QA.

## Current checkpoint — 2026-12-18
#418 merged 8168520420da9395c1a1bfac7904a715d6267d01; exact head 3586b001a6c9c3030e59e43b676369340b859c87, 6/6 PASS, installer 50168643928. Windows 0.1.7 unsigned synthetic QA. Initial mixed-stock guard failure corrected before merge. Next SP04.8 on main: procurement/invoice integration, DMS, mobile P15–16. Formal 9/20. Historical candidate entries above are superseded. No hosting or real data. Registry reconciled from GitHub Actions; after each merge update state, queue and evidence before next business cycle. Automatic writeback remains pending.

## Memory 2 phase 2 — candidate
Merged same-repository PRs to main trigger a metadata-only evidence comment (exact head, merge SHA, run IDs and outcomes). No PR code checkout, secrets, deployment or direct main writes. Comment is a durable snapshot, not formal acceptance; pending/empty evidence requires review. At each new cycle reconcile TEST_REGISTRY, PROJECT_STATE and TASK_QUEUE against merged PR evidence. Automated JSON writeback and stale-state enforcement remain separate pending tasks. First live merge event must be verified before calling automation operational.

## SP04.8 candidate • 20.12.2026 • #411
Base #425 cdae6982f6185084f523ce7d64fa18c1f5c0cea4; ChatGPT branch feature/sp04-8-native-procurement-20261220. Added linked single-line purchase order, reserved full receipt via existing valued lot engine, matching supplier invoice, test VAT, immutable partial/final payments, audit/hash archive and native protected dialog. Expected 12500 stock, 2750 VAT, 15250 payable settled by 5000+10250, four sealed journals turnover 43000 each, clearing/payable zero. CI pending, no acceptance or deploy claims. Formal 9/20 (45%). Limitations: no partial/multi-line order or invoices, external DMS, native production flow, broad adaptive UI, physical clean device, downgrade or external signoffs. Next exact-head CI, merge when green, evidence reconciliation and SP05 P15–16. Only ChatGPT and Codex active. No Hiper M writes or quota check.

## Verified checkpoint — 20.12.2026
- #426 native SP04.8 merged 6f0aae038610df44becb7827cdd803f0a1abb1f9; exact head 4bfcf79899a295192478a143c2878f3f19c0b711, 7/7 CI PASS (50635830077, 50635830141, 50635830047, 50635830035, 50635830054, 50635830027, 50635830024). Verified original 0.1.7→0.1.8 installer, procurement and archive restore, encrypted data preserved. SHA256 FD312EDBEAE70142D6DB8E0EA0862B7F47A040AAA4F044AB469C8F3B60ED5C92; artifact https://github.com/ddcpark-coder/finai-ledger/actions/runs/50635830024/artifacts/17369234739. One-line/full receipt/invoice, 12500 net, 2750 VAT, 15250 payable, 5000+10250 settlements, 43000 each debit/credit, clearing/payable zero. No physical device or external DMS/production acceptance. #411 claim released.
- #428 SP05.1 merged d2bc3864de9d72ad83e16ba0ae620c9eb41462a8; exact head 66b2f30a6ce178154ea7b87fe31b8e875da0547d, 5/5 CI PASS (50636465149, 50636465214, 50636465196, 50636465166, 50636465160). 25 Node, 20 browser tests, 47 pre-cache assets; password-protected local writes/replacement/delete and queue, explicit lock, portable encrypted UUID and conflict. QA static PWA artifact https://github.com/ddcpark-coder/finai-ledger/actions/runs/50636465166/artifacts/17370840067; tar SHA256 30a3cc259ecde2732395313bd3b0ba81412908fd5ca6e8e4bb53593c7fa56ec6. #427 claim released. Physical mobile QA and actual integrated business ACK pending.
- Protected existing static Hiper M workflow 50636782557 stage/promotion PASS; isolated status and deny check PASS, exact new HTTPS build marker PASS. Static archive SHA256 38043606adc9a62169ffdd506937c7aef4be253ae3e030b1e4037fe6a60382fd. API unchanged. No routine quota check; no other projects accessed; synthetic only. Formal 9/20 (45%). Next SP04.9 and SP05.2; latest user roster ChatGPT/Codex only. See roadmap.

## 20.12.2026 • SP04.9A native candidate • #411
ChatGPT/Codex execution environment, branch feature/sp04-9a-native-20261220, base 429577ca55402d8a05046a16644750a0d1989120. New encrypted group header, multi-line order and dynamic partial receipt reservations; each allocation and its v1 purchase slice are committed in one transaction. Each slice uses existing valued stock, invoice, VAT, payment and sealed journal engine; no separate GL. A slice is explicitly confirmed in the existing purchase dialog. Linked bounded UTF-8 QA attachment import and SHA256 integrity via existing MAC-chained encrypted archive. Candidate 0.1.9 and exact 0.1.8 installer upgrade, targeted group receipt/VAT/payable/attachment/restore case. CI not yet verified. No formal acceptance change, no hosted change. Remaining: consolidated multi-receipt invoices, supplier credits/returns, advanced DMS formats, production, multiple advances/refunds, comprehensive personalization, physical and independent acceptance, SP05.2. No claim of completion.

## Verified SP04.9A checkpoint — 20.12.2026
#430 exact head 0dd6b36d6aa7a8db3aa49f20c73d9425c0cb3862, merge 67d2e17b036831ca4b9e94cc32356962ec510db3, 6/6 workflows PASS [50642207442, 50642207399, 50642207436, 50642207418, 50642207526, 50642207407]. Exact original 0.1.8→0.1.9 installer upgrade and synthetic grouped procurement/linked DMS portable recovery PASS; new unsigned installer SHA256 3692D7D7CAEFF9B71D1BD6DFE667EF3B518A886B0733BACB40C338154730CD11, artifact https://github.com/ddcpark-coder/finai-ledger/actions/runs/50642207399/artifacts/17372832284. Three receipt slices: stock 15500 cents, VAT 3035, cash settlement 18535, clearing/payable zero. No consolidated invoice, credits/returns, native production or physical acceptance. Claim released in #411; formal 9/20 (45%). Next SP04.9B and remaining SP04.9A, then SP05.2. No Hiper M change or quota check.

## 20.12.2026 • Codex • #411 candidate 0.1.10
Branch feature/sp049-supplier-settlement-019 from 71c0076b6fc044376b4fab524619fd25d9d169e0. Combined supplier invoice, quantity return with credit, excess refund and single-stage material conversion. Target exact previous installer and portable recovery. CI pending. No hosting or acceptance change. See SP04_9A_NATIVE_QA.md. Remaining customer advances, deeper production, personalization, physical acceptance, SP05.2.

#432 additional scope on same branch. First native QA 50674749746 PASS on f459f1371fb91e45b1a592a9f0ab51deb10e3a3d. Added multi-advance receipts with cumulative VAT, partial/full refunds before invoice and combined allocation, encrypted restore and conflict checks. Require fresh validation for the changed accounting and installer path. No formal acceptance.

## 2026-12-20 • Codex • Windows 0.1.10 and receipt synchronization
- #434 ops/finai-no-host-release-marker, tested 5856fa66b4c2e545d7d5f1a17bc2dae43c52b24c, merged a3222d3198cd65441ea5599c0cb4f3b966597986. API repository-only release marker. Push 50675514753 built the artifact and skipped host staging. Runs [50675437013].
- #432 feature/sp049-supplier-settlement-019, tested f6782dd7b36607d77d7c9550ad891391341ee794, merged 2c60f3a3cc17490133802dd2d883dfdba97ffa67. 6/6 PASS. Exact 0.1.9 to 0.1.10 installed upgrade, combined invoice, paid and unpaid returns, partial refunds, material-only work order, multiple customer advances, cumulative VAT and encrypted recovery. Runs [50675018755, 50675018730, 50675018720, 50675018740, 50675018756, 50675018752].
Unsigned synthetic installer https://github.com/ddcpark-coder/finai-ledger/actions/runs/50675018752/artifacts/17385808349 SHA256 EEFC58A1F157442A8AB6D23FF635E9D431A04368A54BE075E7678C5F0690C261
- #433 feature/sp052-receipt-replay, tested cc91a6219107461e385314e6d7553f54cb45c383, merged b7be18248f6d59020b42030f75395d962c0fe088. 5/5 PASS. Revision-bound synthetic receipt ACK. Initial audit 50675161963 failed. Updated Guzzle 8.8.1 and PSR-7 3.6.2. Audit and Laravel 213 tests/4792 assertions PASS. No client or business posting change. Runs [50675354474, 50675354502, 50675354564, 50675354481, 50675354513].
Formal 9/20 unchanged. No real data. Local/testing API receipt acknowledgement does not certify a business posting. Hiper M remains on its previously recorded release. Require full live DB and rollback evidence before host writes. See TASK_QUEUE.json and SP04_9A_NATIVE_QA.md.
API push 50675643895 on b7be18248f6d59020b42030f75395d962c0fe088 verified artifact build success and host job skipped. #434 and #433 used [finai-no-host]. No deployment or migration. No quota check.

## 20.12.2026 • Codex • #427 • SP05.2
Branch feature/sp052-bound-mobile-ack-preflight from 3b50f382e187f96bc3ffdc7e6a2ccab2d6287d1f. Local 5 client and 4 deployment guard tests PASS. Mobile loopback receipt ACK now requires event UUID, tenant, document, revisions, digest and storage flags. A mismatch leaves the event pending. Retry with original UUID after checking the server. No financial posting or automatic retry.
Repository-only merge uses [finai-no-host] for WEB and API. Before any API stage the workflow now requires FINAI_API_STAGE_GUARD=db-recovery-v1 from the restricted gate. The updated host script checks the previous release, schema, recovery target, DB and active pointer before writing a temporary package. Existing host must be separately verified and updated through the dedicated installation procedure. No remote installation, no quota check, no real data. Formal 9/20. Next business ACK, OCR review, physical QA.

#436 verified 01a74ad78c3d1f8831b528be1fd84a9e4fbf3257, merge e13c05127ff28719b888cb469911b77490f95799. Seven successful workflows [50677671961, 50677671907, 50677671930, 50677671912, 50677671928, 50677671983, 50677671952]. SP05.2 mobile loopback client verifies event, tenant, document, revisions, digest and storage flags. Schema 27 guarded staging candidate verified in CI only. Initial run 50677463307 failed on sign canvas visibility, corrected with explicit visibility wait. No hosted deployment or business posting. The original automation source remains pinned. Build the guarded candidate with --guarded. Historical installer incompatible with new bytes, do not bypass pins. Dedicated installation and live verification remain pending. Formal 9/20.

## 20.12.2026 • Codex • #427 • feature/sp052-reviewed-conflict
Base 9db980c768d3f209ee62c97bfed1b9e376a9d2e6. Local node --test --test-name-pattern='review|conflict' tests/demoReceiptOutbox.test.mjs 4/4 PASS (simulated IndexedDB). No deployment, no business posting. Formal 9/20.
Na /field/ v lokalnem testnem okolju pri konfliktu izberi »Primerjaj dokazili in izberi lokalno različico«. Obe dokazili morata biti dostopni z istim testnim geslom. Preveri podjetje, dokument, podpisnika, čas in odtisa. Preklic ohrani konflikt. Potrditev po ponovnem branju pripravi nov UUID za prikazano verzijo. Obe šifrirani kopiji ostaneta v lokalni zgodovini IndexedDB, ki ni del prenosnega izvoza vrste. Pošiljanje zahteva ločeno dejanje. Ob drugačni verziji ponovi pregled po uskladitvi stanja. Za več naprav, prenos zgodovine, OCR in knjiženje je potreben nadaljnji razvoj oziroma QA.

#438 verified a0045fe709a16f6a1fe031be60a09124a0134774, merge e511d80f60d21a422c21ca395491564d4608ee9c. CI PASS [50679769076, 50679769056, 50679769067, 50679769125, 50679769220]. Manual review and explicit requeue of divergent encrypted synthetic receipts with sealed local history. No posting or deployment. Formal 9/20.

## 20.12.2026 • Codex • #427 • feature/sp052-reviewed-quantities
Na /field/ razširi »Preveri količine«, izberi »Preberi količine«, primerjaj sliko vsake postavke in potrdi ali zavrni. Potrditev velja samo v trenutnem pogledu. Vgrajene enobarvne slike s tremi števkami, brez kamere ali uvoza uporabniških slik. Brez knjiženja. Lokalni tests/demoQuantityReview.test.mjs 2/2 PASS. Naslednji koraki so poslovna potrditev, širša prepoznava dokumentov in preverjanje na napravah.

#439 verified a3ba381a6e2d62559b9225ece6a073529f65966d, merge 3a3fab0955bb911de6cbcd97d5f0c637ee374722. CI PASS [50680355966, 50680355913, 50680355857, 50680355866, 50680355875, 50680355871]. Fixed synthetic raster quantity review. Local 2/2. PWA 22/22 including real Chromium IndexedDB reload and tenant separation, UI 84/84. First PWA run 50680110355 failed on duplicate document text. Duplicate removed and offline assertions scoped to tenant switch. No physical QA or host publication. Formal 9/20.
#438 push 50679983743 WEB build passed, stage and promotion skipped. #439 local Chromium binary absent, verified in CI run 50680355875 with desktop and mobile Chromium. No physical device claim. Pending P16 business acknowledgement requires a separately authorised, idempotent business operation. Never use an encrypted storage acknowledgement as proof of posting.

## 20.12.2026 • Codex • #411 • feature/sp0410-production-plans
Windows 0.1.11 synthetic candidate from 48e0feae20bfa3edcf999dafbaf4b7d35eb2c243. V nabavi izberi Proizvodni nalog, označi količine materiala, vnesi delo in režijo v centih ter shrani. Načrt ne rezervira zaloge. Ponovno odpri Proizvodni nalog, izberi načrt, preveri kosovnico in potrdi zaključek. Poraba in prevzem se knjižita skupaj. Testna protikonta 9198 in 9199 predstavljata delo in režijo. Načrt je nespremenljiv. Brez delnih zaključkov, obračuna plač ali fizičnega prevzema. Formal 9/20.

#441 tested 9460510bec97182b767edef36ac80c077b014e17, merge b58f5f7edda42e0182bed77580ef9085f9081bd8. CI PASS [50681647668, 50681647629, 50681647635, 50681647676, 50681647636, 50681647669]. Windows 0.1.11 saved work plans, material 5000 + labor 800 + overhead 200 cents, two units, replay and role checks, encrypted recovery. Synthetic-only. Unsigned installer https://github.com/ddcpark-coder/finai-ledger/actions/runs/50681647669/artifacts/17388986170 SHA256 9CCE4B52DE737363E83140684596CCF94E112DB87811B51B1A7422C1FC0CCA54. Physical QA and rollback pending. No hosting change. Formal 9/20.

#443 tested b90c54aa775540e9d4d60635508ae2606c7b3e0c, merge f6b61853d1eb90ebc59333c36b00146e8496af19. CI PASS [50689888455, 50689888404, 50689888389, 50689888447, 50689888400, 50689888395, 50689888456]. Windows 0.1.13 offline entry, interactive module navigation and unposted plan cancellation. Physical navigation confirmed by user. Synthetic-only. Unsigned installer https://github.com/ddcpark-coder/finai-ledger/actions/runs/50689888456/artifacts/17392460241 SHA256 CDBAC24DF55811BD7189C0E4116362CF38D27CE1D73BC38EF2F9B2622866A1FF. Physical QA and rollback pending. No hosting change. Formal 9/20.

## 21. 12. 2026 · Codex · #411 · feature/sp0412-reserved-production
SP04.12 in del SP04.13, Windows 0.1.14, kandidat za sintetični QA. Izhodišče #443, brez strežniških sprememb. V Nabavi izberi Proizvodni nalog, izpolni kosovnico, vnesi strošek dela in režije v centih ter shrani rezervacijo. Najprej preveri prosto količino za izbrano skladišče, LOT in serijo. Stari načrti ostanejo brez rezervacij. V odprtem nalogu povečaj skupno začeto količino in nato skupno prevzeto količino. Vrednosti so kumulativne. Uporabi Knjiži fazo ali Zaključi vse. Pri ustavitvi se že prevzete enote ohranijo, odprta vrednost se po potrditvi odpiše na sintetični konto 9201, neporabljena zaloga se sprosti. Brez začetka je mogoč preklic. V Stanje in uskladitev preveri obveznosti, povračila, zalogo in proizvodnjo proti GL.

Omejitve QA. Fiksna lastna cena LOT v celih centih. Kumulativna poraba celih kosov in stroškov v centih se zaokroži navzgor, razlika ostane na 9200 do zaključka. Brez spremembe sheme. Pred nadgradnjo izvozi šifrirano kopijo. Stare različice ne razumejo novih rezervacij, zato za povrnitev uporabi predhodno kopijo v ločenem okolju. Preostalo delo vključuje delne prodajne dobave in račune, CRM, pravice, fizični offline preizkus in povrnitev. Dokazila CI sledijo po preverjanju. UI-UX-FINAL-POLISH je odložen. Formalno 9/20.

#444 · feature/sp0412-reserved-production · head e5bd1401eb2b4e168175633979d8a73d77d064d2 · merge 9490f15ef8a2d6f5cc46985322dd035c28a7418a · CI PASS [50755968551, 50755968541, 50755968557, 50755968592, 50755968561, 50755968628]. Windows 0.1.14, reservations and staged production, GL vs supplier reconciliation. Exact installer upgrade from 0.1.13, installed startup, WIP and encrypted restore PASS.

#445 · feature/sp053-delivery-review · head be6199506cdb2b432093e187357bc6633a6edd52 · merge bb63562d200d31cb433c518cf53df96ad21e3b7a · CI PASS [50757526399, 50757526372, 50757526379, 50757526542, 50757526511, 50757526401, 50757526563, 50757526421, 50757526408, 50757526361, 50757526390]. SP05.3 synthetic per-piece delivery review and scoped module settings. Corrected stateful fixture and mixed-unit denial. 13 sync tests/180 assertions, PWA 22 browser tests, local Node two focused tests. No financial posting or hosting.

SP06.2 · Codex · feature/sp062-guarded-upgrade · #427. [Prehod V3](SP06_2_GUARDED_TRANSITION.md). Preverjen izvirni ZIP #409 iz izvedbe 49928001412, GitHub digest in kontrolne vsote vseh datotek. Lokalno potrjena enakost vseh 27 migracij z arhivom main #445. 3/3 preizkusi prehoda in povrnitve v začasni mapi. CI za kandidata sledi. Izvedbi 50757917176 in 50757916721 sta preskočili namestitev. Bralno poročilo za aplikacijo HTTP 403, API health HTTP 200, trenutna različica in dovoljenja na gostovanju niso potrjeni. Brez pisanja na strežnik. Formalno 9/20, TEST_ACTIVE še ni odobren.

#446 · feature/sp062-guarded-upgrade · head 8f508d9110738bd37c5971989abfc33f6fa4cc37 · merge 0ce5b0fc966e9db212bf6b15f0314a27995d2795 · CI PASS [50758473175, 50758473141]. Guarded schema 27 V2 → V3 transition, deterministic bundle, protected identity and pins, isolated atomic rollback QA 3/3. No server writes.

## SP04.13 · 21. 12. 2026 · Codex · #411 · feature/sp0413-stock-sales

Windows 0.1.15 je kandidat za delne dobave. Prehod API V3 je preverjen samo v izoliranem testu. Za Windows izberi podjetje z vrednostno zalogo ali zaključi proizvodnjo izdelka SYN-PRINT-0001. V Prodaji shrani osnutek za isti artikel in izberi Prodaja iz zaloge. Preveri kupca SYN-CUST- in testno stopnjo DDV. Potrditev trajno veže osnutek na to pot. Izberi naročilo, skladišče, LOT in količino za dobavo. Za delni račun izberi dobavnico in količino. Za plačilo izberi račun in vnesi cente. Odprti zneski so izračunani iz listin, DDV je zaokrožen po posameznem računu. Izdaja zmanjša vrednost zaloge brez navideznega ponovnega nakupa. Stari tok za avanse, takojšnjo prodajo in dobropise ostane na ločenih osnutkih.

Novi tok še nima formalnega postopka storna, avansa ali dobropisa. Delaj samo v testni kopiji. Stara aplikacija ne pozna novih rezervacij in delnih prodaj. Pred nadgradnjo izvozi šifrirano kopijo in za povrnitev uporabi ločeno staro kopijo. Test zahteva dva proizvodna LOT, tri račune, dve plačili, zavrnitev presežkov, obdobje, izolacijo in prenosno obnovitev. Formalno 9/20, brez namestitve na gostovanje.

## 2026-12-30 · Cycle VII-W · W02 #486/#482
[Encrypted transactional sync candidate](CYCLE_VII_W_SYNC.md). Base e778ecac6f6805ac41c71e7742a90a33dab052b1. Node 4/4 targeted local; real Chromium CI pending. No UI/Windows native/Laravel signing integration, no hosting. AG #487 scope separate; formal 9/20 unchanged. See PR and issue for exact commits/CI.
