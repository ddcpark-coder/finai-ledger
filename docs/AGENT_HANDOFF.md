# FinAI 4.0 — Unified Multi-Agent Handoff (`AGENT_HANDOFF.md`)

**Datum posodobitve:** 2026-12-28 (SP07 Final Integration & SP08 Accelerated Development)
**Glavni aktivni agent:** Google Antigravity
**Krovne naloge:** GitHub Issue #476 (SP07) in #479 (SP08) — organizacijska sklopa, ne spreminjata formalnega številčenja `P01–P20`
**Potrjeno izhodišče:** `origin/main` @ `f01ee4e3d1a916e3cf643e0f7511eaed44c7f5cc`
**Repozitorij:** `ddcpark-coder/finai-ledger`

## 1. Združeni PR-ji na `main` (polni SHA)

| PR | Polni Merge SHA | Vsebina |
|---|---|---|
| **#464** | `b478dd5f170982730f51281a66e5c51a7ae34b71` | Cycle II · Windows `0.1.17`, field review in read-only recovery |
| **#460** | `98d0f43812fe20c48d74731df155bcdf924a6e36` | B01/B02/B05: DMS Archive Engine, Approval Workflow, Ledger Entry Guard, Ledger Analytics, Partner Open-Items |
| **#466** | `1d3c499baea34ae505591ab88dca287c48561f8e` | Konsolidirana integracija UVD V4.1/V4.2 RC07 (`4.5.0-rc07`) verige (`#450–#458`) |
| **#468** | `cf10074e786fa6482ed3281c0c5396a1b9cf0d0b` | Phase D: sintetični uvoz bančnih izpiskov, usklajevanje, CWE-1236 CSV in pregledani predlogi knjiženja |
| **#471** | `026a42bf0835c28a5de6a77d4d59f24622f1f723` | Phase D.2: sledljivost materiala delovnih nalogov in povezovanje podpisanih dobavnic z računi |
| **#465** | `7ec3d79daacc25f76a40ee83b6359a3c2ee4854b` | SP05 neodvisno sintetično knjiženje pregledanih računov + PKI `1.6.5` (`#469`) |
| **#472** | `1c1429f` (glej `git log`) | Cycle III.2 zaključna predaja |
| **#474** | `501b020` (glej `git log`) | Cycle IV: izomorfni SHA-256, `SyntheticStatementProposalsPanel` & `MaterialTraceabilityPanel`, zlati test |
| **#475** | `c29baf125689368bde39fd440e4e72236c4bfd77` | Uskladitev preverjenega stanja Cycle IV |
| **#477** | `f01ee4e3d1a916e3cf643e0f7511eaed44c7f5cc` | SP07: `SP07_GAP_MATRIX.md`, `PartnerOpenItemsPanel.jsx`, `DmsArchiveGuardPanel.jsx`, konsolidirani E2E test |

## 2. Izvedene funkcionalnosti SP07 Final + SP08 (veja `feature/sp08-multiplatform-engine`)

1. **`app/inventory/bomMrpEngine.mjs`** (SP07 B03) — večnivojski BOM, detekcija ciklov (`BOM_CYCLE_DETECTED`), natančno skaliranje v tisočinkah enot (`qtyMilli`), MRP neto manko in predlogi nabavnih naročil (`autoOrdered: false`).
2. **`app/accounting/vatEvidenceLedger.mjs`** (SP07 B01) — dopolnilni pregled DDV-O evidence po slovenskih stopnjah (`22 %`, `9,5 %`, `5 %`, `0 %`) v celoštevilskih centih; preskoči neknjižene osnutke.
3. **`app/lib/sp08OfflineSyncContract.mjs`** (SP08 C01/C04) — kanonična shema dogodkov (`1.0.0`) za `web`, `windows`, `mobile_pwa`; izomorfni SHA-256 nad kanoničnim JSON; deduplikacija ponovitev; stroga avtenticirana validacija ACK (`ACK_NOT_AUTHENTICATED`, `ACK_INTEGRITY_MISMATCH`); zaznava konfliktov revizij in eksponentni backoff.
4. **`tests/fixtures/sp08-multiplatform-contract.json`** — zlati skupni sintetični primer za pariteto WEB / Windows / Mobile PWA.
5. **`tests/business/sp08-sp07-final.test.mjs`** — ciljni testi za BOM/MRP, DDV-O in SP08 offline sinhronizacijo (**3/3 PASS**).
6. **`docs/SP08_MULTIPLATFORM_MATRIX.md`** — matrika medplatformske združljivosti (ločeno: CI vs fizični QA).

## 3. Formalni napredek, izdaje in blokade

- **Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** — nespremenjeno brez fizičnih/zunanjih dokazil.
- **Izdaje:**
  - `FinAI Desktop 0.1.17` (`#464`) — nepodpisana razvojna izdaja (CI PASS).
  - `UVD Studio 4.5.0-rc07` (`#466`) — nepodpisana razvojna izdaja `STANDARD` / `FULL OFFLINE` (CI PASS).
  - `WEB` — statični CI paket PASS; brez javne produkcijske objave (`NO-GO`).
- **Odprti paketi:** `#382` (`P09–P12`), `#411` (`P13–P14`), `#427` (`P15–P16`), `#43`/`#51` (OFFLINE-02 / 02D), `#214` (izolirani API).
- **Varnostne meje:** nobenih posegov v `laskot48` (read-only), `laskoteka.si`, STNG, DNS, SSL, SSH ali Vercel; `finai-no-host` ohranjena; UVD Mode C ostaja `blocked_no_scoped_token`.
- **Naslednji koraki:** fizični Windows QA (rollback, DPI, podpisovanje) in fizični Android/kamera QA (`#427`), povezava `bomMrpEngine.mjs` in `vatEvidenceLedger.mjs` v namenske poglede ter nadaljevanje `P17–P20`.


## SP08.3A – 2026-12-29
ChatGPT #482: strict JSON payload/envelope digest checks, collision-free composite keys, terminal-state guards and bounded retry policy; focused regression added. CI pending. ACK still trusts caller-provided authentication flag; trusted transport, authenticated tenant context and durable encrypted queue remain open. No formal acceptance or hosting change.

## Cycle VII-A — 2026-12-30 (Google Antigravity)
- **Baseline:** `e778ecac6f6805ac41c71e7742a90a33dab052b1` (PR #485 merged)
- **Branch / Issue:** `ag/cycle7-business-intelligence` (Issue **#487**)
- **Lane split:** AG owns business engine, P17/P18/P20, AI suggestions & business UIs; WORK/Codex owns Windows/sync/encryption/Laravel/PWA/UVD/RapidUpdate (`#486`).
- **Delivered:**
  - `app/lib/moduleLicenseGate.mjs` (P17+P18 business-logic enforcement, fail-closed, revocation, append-only audit).
  - `app/lib/aiAnalyticsEngine.mjs` (deterministic local anomaly detection & SL/EN explanation; DeepSeek inactive; `proposalOnly: true`).
  - `app/components/PlatformAdminAcademyPanel.jsx` mounted in `app/accounting/LedgerReportsDemo.jsx` (Osnovno/Običajno/Napredno, SL/EN).
  - `docs/CYCLE_VII_A_CONTRACTS.md` (stable contracts for WORK/Codex).
  - `tests/business/cycle7a-business-intelligence.test.mjs` (**2/2 PASS**, 219 ms).
- **Formal acceptance:** unchanged **9/20 (45 %)**; production **NO-GO**.
