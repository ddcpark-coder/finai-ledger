# FinAI 4.0 — SP09 Development Matrix (`SP09_DEVELOPMENT_MATRIX.md`)

**Datum:** 2026-12-29
**Status:** Organizacijski sklop SP09 (ne spreminja formalnega številčenja `P01–P20`)
**Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** (brez umetnega poviševanja)

| Sklop | Modul / Datoteka | Status | Opombe |
|---|---|---|---|
| **G01 / P17 Modularnost** | `app/lib/moduleEntitlements.mjs` (#481) | **CI VERIFIED** | Deny-by-default aktivacija, odvisnosti, zaklep deaktivacije |
| **G02 / P18 Licence** | `app/lib/offlineLicenseVerifier.mjs` (SP09) | **IMPLEMENTED** | Tenant/veljavnost/revokacija/sedeži/moduli/podpis; brez plačilnega sistema |
| **G03 / P19 RapidUpdate** | `app/lib/rapidUpdateManifest.mjs` (SP09) | **IMPLEMENTED** | SemVer, blokada downgrade, SHA-256, obnovitvena točka, `unsigned_dev_only` |
| **G04 / P20 FinAI Academy** | `app/lib/finaiAcademyCatalog.mjs` (SP09) | **IMPLEMENTED** | SL/EN iskalni katalog z nivoji `Osnovno` / `Običajno` / `Napredno` |
| **G05 / AI pomočnik** | `app/lib/aiSuggestionAdapter.mjs` (SP09) | **IMPLEMENTED** | Lokalna deterministična hevristika; DeepSeek in plačljivi ponudniki izrecno onemogočeni |
