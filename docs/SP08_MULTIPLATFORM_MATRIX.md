# FinAI 4.0 — SP08 Matrika medplatformske združljivosti (`SP08_MULTIPLATFORM_MATRIX.md`)

**Datum:** 2026-12-28
**Krovna naloga:** GitHub Issue #479 (SP08 — organizacijski sklop, ne spreminja `P01–P20`)
**Izhodišče:** `f01ee4e3d1a916e3cf643e0f7511eaed44c7f5cc`
**Zlatni testni primer:** `tests/fixtures/sp08-multiplatform-contract.json` (`schemaVersion: "1.0.0"`)
**Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** (brez umetnega poviševanja)

| Zmogljivost / Pogodba | WEB (Next.js static) | Windows Desktop `0.1.17` | Mobile PWA | UVD Studio `4.5.0-rc07` | Fizični QA / Zunanji pogoj |
|---|---|---|---|---|---|
| DDV 22 / 9.5 / 5 / 0 v centih & DDV-O | **INT** (`vatEvidenceLedger.mjs`) | **INT** (`SyntheticDeliverySales.cs`) | **IMPL** (skupni fixture) | N/A (ne spreminja logike) | Produkcijski pregled |
| Dvostavno knjiženje, obdobja, storno | **INT** (`ledgerEntryGuard.mjs`) | **INT** (SQLite šifriran lokalni dnevnik) | Predlog/pregled | N/A | Neodvisni prevzem |
| BOM / MRP večnivojska kosovnica | **IMPL** (`bomMrpEngine.mjs`) | **IMPL** (načrtovano `P13–P14`) | Pregled | N/A | Fizični test proizvodnje |
| Sledljivost LOT → DN → dobavnica → račun | **INT** (`MaterialTraceabilityPanel.jsx`) | **INT** (`SyntheticValuedStock.cs`) | **INT** (terenski pregled) | N/A | Fizični skener |
| Banka & pregledani predlogi knjiženja | **INT** (`SyntheticStatementProposalsPanel.jsx`) | V pripravi | N/A | N/A | PSD2/SEPA izven obsega |
| CRM open-items, aging, CWE-1236 CSV | **INT** (`PartnerOpenItemsPanel.jsx`) | Osnova | Pregled | N/A | Živa povezava AJPES/VIES |
| DMS SHA-256, OCR vrata, ločitev dolžnosti | **INT** (`DmsArchiveGuardPanel.jsx`) | Lokalni arhiv | **INT** (`#462`/`#465`) | N/A | Fizična kamera/Android (`#427`) |
| Offline sinhronizacija & ACK validacija | **IMPL** (`sp08OfflineSyncContract.mjs`) | **IMPL** (skupna shema `1.0.0`) | **INT** (`syntheticSyncClient.mjs`) | Mode C blokiran | Fizična naprava / drugi brskalnik |
| Šifrirana lokalna baza in obnovitev | Demo/lokalno | **CI PASS** (DPAPI/SQLite3MC) | **CI PASS** (IndexedDB/AES) | **CI PASS** (DPAPI + WAL) | Fizični offline rollback (`#411`) |
| Namestitveni paketi (nepodpisani!) | Statični CI paket | `STANDARD` + `FULL OFFLINE` (CI) | PWA (CI) | `STANDARD` + `FULL OFFLINE` (CI) | Code-signing certifikat |
