# UVD V4.1 — Poročilo o arhitekturni skladnosti in predlog tehničnega prevzema (VD-SP01.3)

Datum: 2026-12-21  
Veja: `feature/uvd-sp01-core-studio` · PR: `#451` · Osnova primerjave: PR `#450` (`docs/uvd-v41-foundation`)

## 1. Pregled funkcionalnega registra VD-SP01 (izvedeno / delno / manjka)

| ID | Funkcionalnost (PR #450) | Stanje | Opomba / odstopanje |
| --- | --- | --- | --- |
| `VD-SP01-1` | rekurzivni kanonični `LayoutNode` | **IZVEDENO** | JSON Schema Draft 2020-12 (`uvd-layout.schema.json`) + strogo usklajen `validator.mjs` s paritetnim testom in iterativno zaščito pred globokimi/prevelikimi vhodi. |
| `VD-SP01-2` | `grid` in `stack` | **IZVEDENO** | Rekurzivni renderer podpira gnezdena `grid` in `stack` (horizontal/vertical). Ostali tipi (`flex`, `split`, `dock`, `tabs`, `bounded-absolute`) so v shemi in eksplicitno zavrnjeni do VD-SP03. |
| `VD-SP01-3` | nastavljive vrstice in stolpci | **IZVEDENO** | Omejitve 1–12, ohranitev zadnjega veljavnega stanja pri neveljavnih posegih. |
| `VD-SP01-4` | Drag & Drop, resize, span, podvajanje | **IZVEDENO** | Premik na prazna polja, neposredna sprememba velikosti z miško (`pointer` ročica), združevanje/zmanjševanje `w`/`h`, stroga preprečitev podvajanja na polni mreži in neveljavnih menjav. |
| `VD-SP01-5` | drevo, platno, inspektor | **IZVEDENO** | Vključno s paleto gradnikov, gnezdenimi vsebniki in `WidgetErrorBoundary` izolacijo napak. |
| `VD-SP01-6` | KPI, tabela, grafikon, opozorila | **IZVEDENO** | KPI, tabela (`invoices` in `partners`), lokalni SVG grafikon (`bar` / `line` preklop), opozorila. |
| `VD-SP01-7` | limiti zapisov, stolpci, razvrščanje | **IZVEDENO** | Preverjanje združljivosti vira in komponente (`isDataSourceCompatible` + `INCOMPATIBLE_DATA_SOURCE`). |
| `VD-SP01-8` | slogovni razredi, tokeni, teme | **IZVEDENO** | Ozadje, besedilo, obroba, velikost pisave, poravnava, notranji odmik, poudarki, dedovanje razredov iz vsebnika, svetla in temna tema. |
| `VD-SP01-9` | odzivni predogledi | **IZVEDENO** | Namizje / Tablica / Mobilno + Playwright posnetki zaslona. |
| `VD-SP01-10` | upravljanje s tipkovnico | **IZVEDENO** | `Ctrl+Z` / `Ctrl+Y`, puščice, `Delete` (spoštuje zaklenjene gradnike). |
| `VD-SP01-11` | Undo/Redo, lokalno shranjevanje, obnovitev | **IZVEDENO** | Shranjevanje po obsegu (`companyId/moduleKey/subviewKey`) + obnovitev zadnje veljavne konfiguracije. |
| `VD-SP01-12` | slovenska in angleška lokalizacija | **IZVEDENO** | Razširljiv slovar `sl`/`en` v `app/uvd/core/i18n.mjs`. |

**Odstopanja od VD-SP01 (nič odstranjeno):**
- Zunanji paketi (`react-grid-layout@3.1.0`, `@tanstack/react-table@9.3.1`, `echarts@6.1.0`, `ajv>=8.20.0`) niso bili nameščeni kot obvezne odvisnosti v VD-SP01, ker lokalni peskovnik nima dostopa do npm registra in ker obstoječi repozitorij še nima `package-lock.json`. Vsi vmesniki so pripravljeni za naknadno zamenjavo z adapterji brez spreminjanja kanoničnega `LayoutNode` formata.

## 2. Jasna ločitev obsega VD-SP01 vs VD-SP02 vs VD-SP03+

- **VD-SP01 (ta PR #451 — funkcionalno zaključen):** kanonični model, shema, validator, registri, sintetični adapter, prvi vizualni urejevalnik (`grid` + `stack`), paleta, vizualno urejanje, osnovni zaklep gradnika z razlogom, lokalni osnutek, Undo/Redo, `sl`/`en`, CI `next build` in Playwright QA s posnetki zaslona.
- **VD-SP02 (prihodnji paket):** uporabniški profili, zaupanja vredni (strežniško podpisani) zaklepi, varna pravila/filtri (`json-logic-engine` ali omejen tipiziran evaluator), audit sled, import/export, visual diff, design linter, zgodnja WinForms in offline WebView2 PoC.
- **VD-SP03 (prihodnji paket):** `flex`, `split`, `dock`, `tabs`, `bounded-absolute`, meniji, obrazci, navigacija, novi zasloni, registrirane interakcije, web discovery, command palette.
- **VD-SP04 / VD-SP05:** nativni WinForms adapter, samostojni Windows offline namestitveni paketi, izolirani multi-project adapterji, AI osnutki.

## 3. Predlog tehničnega prevzema

Priporočam **tehnični prevzem paketa VD-SP01** (PR #451) po potrditvi zelenega CI poteka `uvd-sp01` in pregledu treh Playwright posnetkov zaslona (`finai-uvd-sp01-screenshots` artifact):
- svetla tema (`uvd-desktop-light.png`),
- temna tema (`uvd-desktop-dark.png`),
- mobilni predogled (`uvd-mobile-preview.png`).

Združitev v `main` izvede lastnik repozitorija ročno po pregledu PR #450 in PR #451.
