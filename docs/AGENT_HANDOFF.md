# FinAI 4.0 — Unified Multi-Agent Handoff (`AGENT_HANDOFF.md`)

**Datum posodobitve:** 2026-12-28 (Cycle IV — Autonomous Integrated Business Engine & Multiplatform Release)
**Glavni aktivni agent:** Google Antigravity
**Neaktivni agenti:** DeepSeek (na čakanju), Jules (izključen iz novih nalog)
**Repozitorij:** `ddcpark-coder/finai-ledger`

## 1. Aktualno stanje glavne veje (`main`)

**`origin/main` SHA ob začetku Cycle IV:** **`1c1429f`** (po združitvi PR #472).
**PKI varnostno obvestilo (Issue #469):** Potrjeno odpravljeno na `origin/main` (`spomky-labs/pki-framework: 1.6.5`).

Združeni PR-ji (Cycle III + III.2 + IV prevzem):

| PR | Merge SHA | Vsebina |
|---|---|---|
| **#464** | `b478dd5` | Cycle II · Windows `0.1.17`, field review in read-only recovery |
| **#460** | `98d0f43` | B01/B02/B05: DMS Archive Engine, Approval Workflow, Ledger Entry Guard, Ledger Analytics, Partner Open-Items |
| **#466** | `1d3c499` | Konsolidirana integracija UVD V4.1/V4.2 RC07 verige (`#450–#458`) |
| **#468** | `cf10074` | Phase D: sintetični uvoz bančnih izpiskov, usklajevanje, CWE-1236 CSV in pregledani predlogi knjiženja |
| **#471** | `026a42b` | Phase D.2: sledljivost materiala delovnih nalogov in povezovanje podpisanih dobavnic z računi |
| **#465** | `7ec3d79` | SP05 neodvisno sintetično knjiženje pregledanih računov + PKI `1.6.5` (`#469`) |
| **#472** | `1c1429f` | Cycle III.2 zaključna predaja (`AGENT_HANDOFF.md` & `PROJECT_STATE.json`) |

## 2. Aktivna veja Cycle IV

- **Veja:** `feature/cycle4-integrated-business-engine` (Issue **#473**)
- **Izvedene funkcionalnosti:**
  1. `app/lib/sha256Sync.mjs` — izomorfni FIPS 180-4 SHA-256 (brez `node:crypto`, deluje identično v brskalniku, PWA, WebView2 in Node.js).
  2. `app/banking/syntheticBankReconciliation.mjs`, `app/banking/autoPostingProposals.mjs`, `app/projects/materialTraceabilityLink.mjs` — pretvorjeni na `sha256SyncHex` (100 % browser-safe).
  3. `app/banking/SyntheticStatementProposalsPanel.jsx` — interaktivni panel v `BankingWorkspace.jsx` (sintetični uvoz, SHA-256 deduplikacija, usklajevanje, CWE-1236 varni CSV, predlogi knjiženja, dokazljiva zavrnitev samopotrjevanja in neodvisna potrditev).
  4. `app/projects/MaterialTraceabilityPanel.jsx` — interaktivni panel v `ProjectsWorkspace.jsx` (`LOT → delovni nalog → podpisana dobavnica → izdani račun` s SHA-256 dokazom in stroškom materiala v centih).
  5. `tests/business/cycle4-integrated-engine.test.mjs` — zlati integracijski test celotne verige (`13/13 PASS` skupaj z obstoječimi poslovnimi testi).

## 3. Formalna presoja in odprte naloge (`#382`, `#411`, `#427`, `#43`, `#51`, `#214`)

- **Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** — zavestno **ni povišan** brez zunanjih in fizičnih dokazil.
  - `#382` (SP03 P09–P12): notranji dokazi PASS; uradna EN 16931 validacija in neodvisni pregled dostopnosti ostajata odprta.
  - `#411` (SP04 P13–P14): Windows `0.1.17` in poslovni moduli v `main`; fizični offline rollback in podpisovanje ostajata odprta.
  - `#427` (SP05 P15–P16): PWA šifriranje, loopback sinhronizacija in `#465` pregledano knjiženje v `main`; fizična kamera, Android in drugi brskalnik ostajajo odprti.
  - `#43` / `#51` (OFFLINE-02 / 02D): jedro in šifrirana obnovitev napredujeta v CI; produkcijski certifikati in fizični prenos med napravami ostajajo odprti.
  - `#214` (izolirana API avtomatizacija): read-only status gate deluje (`einteg86`), `finai-no-host` ostaja nedotaknjen.

## 4. Varnostne in operativne omejitve

- **Brez posegov:** `laskot48` (read-only), `laskoteka.si`, STNG, DNS, SSL, SSH ključi, Vercel.
- **UVD Mode C (GitHub write):** varno blokiran (`blocked_no_scoped_token`).
- **Namestitveni paketi:** `FinAI Desktop 0.1.17` in `UVD Studio 4.5.0-rc07` (`STANDARD` / `FULL OFFLINE`) so **nepodpisani razvojni paketi**. Fizični Windows/Android QA ni bil izveden v Linux VM okolju.
- **Podatki:** izključno sintetični.
