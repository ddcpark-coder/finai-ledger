# UVD V4.1 — Tehnična in licenčna ocena kandidatov odvisnosti (VD-SP01.2)

Datum pregleda: 2026-12-21  
Status: **V VD-SP01 ni bila uvedena nobena nova zunanja odvisnost.**

## Sklad FinAI (preverjeno iz repozitorija)
- **Next.js:** `16.3.2` (`output: "export"`, statični izvoz brez strežniških Next.js route handlerjev)
- **React / React DOM:** `19.2.0`
- **Node.js:** CI `22`
- **TypeScript:** `^5.1.0` (brez `tsconfig.json` na korenu)
- **Lockfile (JS):** `package-lock.json` trenutno ne obstaja na korenu
- **Laravel:** `v13.46.0` (PHP `^8.4`, CI `8.4`)
- **.NET / WinForms / WebView2:** `net10.0-windows`, `ApplicationHighDpiMode=PerMonitorV2`, `Microsoft.Web.WebView2` `1.0.4314.35`

## Ocena predvidenih knjižnic (ni še nameščeno)

| Paket | Opažena različica | Licenca | Varnost / vzdrževanje | Odločitev |
| --- | --- | --- | --- | --- |
| `react-grid-layout` | `3.1.0` (dec. 2026) | MIT | Brez znanih kritičnih CVE; modularni API brez `WidthProvider` | Opcijski prihodnji adapter (VD-SP02/SP03) po zaklepu `package-lock.json` |
| `@tanstack/react-table` | `9.3.1` (okt. 2026) | MIT | Aktivno vzdrževanje; headless brez plačljivih tierjev | Priporočeno kot prihodnji adapter za napredne tabele |
| `echarts` | `6.1.0` (maj 2026) | Apache-2.0 | Aktivno vzdrževanje; brez CDN (lokalni bundle) | Priporočeno kot prihodnji adapter za napredne grafikone |
| `ajv` | `8.20.0` (apr. 2026) | MIT | `CVE-2025-69873` (ReDoS prek `$data`) in `AIKIDO-2026-273849` odpravljena v `8.20.0`; privzeto uporablja `new Function` | Če bo vključen: obvezno `>= 8.20.0` + standalone predkompajlirani validatorji brez `new Function` |
| `json-logic-js` | `2.0.5` (jul. 2024) | MIT | Nizko vzdrževanje; zgodovina `CVE-2021-4329` | **Zavrniti**; za VD-SP02 oceniti `json-logic-engine` (MIT) ali omejen lastni evaluator |

## Preostala omejitev
Neposredni tranzitivni izpis licenc (`npm ls --all` / SBOM) in `npm audit` zahtevata okolje z dostopom do `registry.npmjs.org` in zaklenjen `package-lock.json`.
