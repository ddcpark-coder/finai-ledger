# FinAI 4.0 — Cycle VII-A Stable Business Contracts for WORK / Codex

**Datum:** 2026-12-30
**Baseline:** `main` @ `e778ecac6f6805ac41c71e7742a90a33dab052b1`
**Lastnik (AG):** poslovno jedro, P17/P18/P20, AI predlogi, poslovni UI paneli.
**Lastnik (WORK/Codex):** Windows platforma, šifriranje, transakcijska sinhronizacija (`#486`), Laravel API infrastruktura, Mobile PWA, UVD jedro, RapidUpdate, namestitveni paketi.

## 1. Denarne in količinske invariante (obvezne za WEB, Laravel, Windows, Mobile)
- Denarni zneski: **izključno cela števila centov** (`*Cents`, `Number.isSafeInteger` / `int64`). Prepovedan `float` za knjiženje ali DDV.
- Količine: **cela števila tisočink** (`qtyMilli`, `1000 = 1.000`) za `kos`, `m2`, `kg`, `l`, `ura`.
- Slovenske stopnje DDV: `22` (`2200 bps`), `9.5` (`950 bps`), `5` (`500 bps`), `0` (`0 bps`), zaokroževanje *half away from zero*.
- Kontrolna vsota vsebine: **FIPS 180-4 SHA-256** nad UTF-8 kanoničnim JSON (`app/lib/sha256Sync.mjs` — identičen `node:crypto`).

## 2. Kanonični moduli in vmesniki
| Modul | Datoteka | Ključni izvoz / pogodba |
|---|---|---|
| Računovodska kontrola | `app/accounting/ledgerEntryGuard.mjs` | `calculateVatCents`, `createLedgerEntryGuard` (`D === K`, zaklep obdobja, storno, idempotenca) |
| DDV-O evidenca | `app/accounting/vatEvidenceLedger.mjs` | `buildVatEvidenceSummary(records, { tenantId, period })` (preskoči osnutke) |
| Analitika / bruto bilanca | `app/accounting/ledgerAnalytics.mjs` | `buildTrialBalance(entries, { tenantId })`, `reconcileSubledgerWithGl` |
| BOM / MRP | `app/inventory/bomMrpEngine.mjs` | `createBomMrpEngine` (detekcija ciklov, `autoOrdered: false`) |
| Sledljivost | `app/projects/materialTraceabilityLink.mjs` | `LOT → WorkOrder → Signed Delivery Note → Issued Invoice` |
| Bančni uvoz / predlogi | `app/banking/syntheticBankReconciliation.mjs`, `autoPostingProposals.mjs` | SHA-256 deduplikacija, CWE-1236 CSV, `SELF_APPROVAL_FORBIDDEN` |
| CRM / DMS | `app/partners/partnerOpenItems.mjs`, `app/documents/dmsArchiveEngine.mjs`, `dmsApprovalWorkflow.mjs` | Aging, kreditni limiti, OCR review gate, nespremenljivost po knjiženju |
| Modularnost & Licence | `app/lib/moduleLicenseGate.mjs` | `createModuleLicenseGate` (`assertAccess`, `activateLicensedModule`, `deactivatePreservingData`) |
| AI predlogi | `app/lib/aiSuggestionAdapter.mjs`, `app/lib/aiAnalyticsEngine.mjs` | `deterministic_local` samo; DeepSeek neaktiven; `proposalOnly: true`, `autoPostForbidden: true` |

## 3. Zlati testni primeri
- `tests/fixtures/sp08-multiplatform-contract.json` (`schemaVersion: "1.0.0"`)
- `tests/business/sp07-full-business-engine.test.mjs`
- `tests/business/cycle4-integrated-engine.test.mjs`
- `tests/business/sp08-sp07-final.test.mjs`
- `tests/business/cycle7a-business-intelligence.test.mjs`
