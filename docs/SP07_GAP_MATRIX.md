# FinAI 4.0 — SP07 Matrika stanja in vrzeli (`SP07_GAP_MATRIX.md`)

**Datum:** 2026-12-28
**Krovna naloga:** GitHub Issue #476 (SP07 — organizacijski sklop, ne spreminja formalnega številčenja `P01–P20`)
**Potrjeno izhodišče:** `main` @ `c29baf125689368bde39fd440e4e72236c4bfd77`
**Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** (brez umetnega poviševanja)

Legenda:
- **DEMO** — zgolj prikazni podatki v spominu brez trajnih/celovitih pravil
- **IMPL** — implementirana jedrna poslovna logika z enotnimi testi
- **INT** — povezano v dejanski uporabniški vmesnik in preverjeno s CI/E2E
- **FORMAL** — formalno prevzeto z zunanjim/fizičnim dokazilom

| Področje | Funkcionalnost | Modul / Datoteka | Stanje | Preostala vrzel do formalnega prevzema |
|---|---|---|---|---|
| Računovodstvo | Dvostavno knjiženje, DDV 22/9.5/5/0, zaokroževanje v centih | `app/accounting/ledgerEntryGuard.mjs`, Laravel `LedgerPostingGuard.php` | **INT** | Fizični/produkcijski prevzem zunaj sintetičnih podatkov |
| Računovodstvo | Zaklepanje obdobij, storno, idempotenca | `app/accounting/ledgerEntryGuard.mjs`, `ReviewedFieldPosting.php` (#465) | **INT** | Produkcijska migracija in neodvisna revizija |
| Računovodstvo | Bruto bilanca, analitika in uskladitev pomožnih knjig | `app/accounting/ledgerAnalytics.mjs` | **IMPL → INT (SP07)** | Povezava z živo bazo po aktivaciji izoliranega API |
| Prodaja | Ponudba → naročilo → podpisana dobavnica → račun → plačilo | `materialTraceabilityLink.mjs`, `SyntheticDeliverySales.cs`, `IssuedInvoicesWorkspace.jsx` | **INT (SP07)** | Polna medplatformska pariteta in fizični Windows QA |
| Nabava | Naročilo → prevzemnica (LOT) → prejeti račun → poravnava obveznosti | `PurchaseQaPanel.jsx`, `SyntheticStock.cs`, `sp07-full-business-engine.test.mjs` | **INT (SP07)** | Povezava dobaviteljevih izpiskov v produkciji |
| Proizvodnja / zaloge | LOT, BOM, delovni nalogi, poraba materiala, sledljivost | `MaterialTraceabilityPanel.jsx` (#474), `ProjectsWorkspace.jsx`, `ProductionScheduleDemo.jsx` | **INT** | Serijska vračila na vseh platformah, fizični skener |
| CRM | Partnerji, kontakti, poslovne enote, kreditni limiti, aging, CWE-1236 CSV | `partnerDirectory.mjs`, `partnerOpenItems.mjs`, `PartnerOpenItemsPanel.jsx` (SP07) | **INT (SP07)** | Živa povezava AJPES/VIES (namerno izklopljena v demo) |
| DMS / OCR | SHA-256 arhiv, verzioniranje, OCR review gate, neodvisna odobritev | `dmsArchiveEngine.mjs`, `dmsApprovalWorkflow.mjs`, `DmsArchiveGuardPanel.jsx` (SP07) | **INT (SP07)** | Fizična kamera/OCR na mobilni napravi (#427) |
| Banka | Sintetični uvoz, deduplikacija, usklajevanje, predlogi z neodvisno potrditvijo | `SyntheticStatementProposalsPanel.jsx` (#474), `BankingWorkspace.jsx` | **INT** | Prava PSD2/SEPA povezava (izven obsega) |
| Windows offline | `FinAI Desktop 0.1.17` (#464) + `UVD Studio 4.5.0-rc07` (#466) | `desktop/windows/`, `desktop/uvd-studio/`, `desktop/uvd-shared/` | **INT (CI)** | Fizični Windows offline rollback in podpisovanje (#411) |
| Mobilni PWA | Šifriran outbox, podpisovanje, loopback sinhronizacija | `app/field/`, `tests/e2e/field-offline-pwa.spec.cjs` | **INT (CI)** | Fizična Android naprava, kamera, drugi brskalnik (#427) |
| UVD | Multi-project, Mode A/B/C, Profile Manager, RC07 | `app/uvd/`, PR #466 (`1d3c499`) | **INT (CI)** | Fizični Windows QA; Mode C ostaja `blocked_no_scoped_token` |

## Odprti formalni paketi (`P01–P20`)
- **P09–P12 (`#382`):** notranji dokazi PASS; uradna EN 16931 validacija in neodvisni pregled dostopnosti ostajata odprta.
- **P13–P14 (`#411`):** CI nadgradnja in šifrirana obnovitev PASS; fizični offline rollback in podpisovanje ostajata odprta.
- **P15–P16 (`#427`):** `#465` pregledano knjiženje združeno; fizična kamera, Android naprava in OCR ostajajo odprti.
- **P17–P20:** po zaključku fizičnega QA `P13–P16` in odpravi zunanjih pogojev.
