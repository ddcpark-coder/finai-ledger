# FinAI 4.0 — Unified Multi-Agent Handoff (`AGENT_HANDOFF.md`)

**Datum posodobitve:** 2026-12-23 (Cycle III.2 Final Integration)
**Glavni aktivni agent:** Google Antigravity (začasni prevzem nedokončanih nalog ChatGPT Work)
**Neaktivni agenti:** DeepSeek (začasno neaktiven), Jules (izključen iz novih nalog)
**Repozitorij:** `ddcpark-coder/finai-ledger`

## 1. Aktualno stanje glavne veje (`main`)

**Zadnji združeni commit pred tem dokumentom:** **`7ec3d79`** (izhodišče Cycle III: `fcf5346`).

Združeni PR-ji v Cycle III + III.2:

| PR | Merge SHA | Vsebina | CI pred združitvijo |
|---|---|---|---|
| **#464** | `b478dd5` | Cycle II · Windows `0.1.17`, field review in read-only recovery (`einteg86` samo status check) | 18/18 PASS |
| **#460** | `98d0f43` | B01/B02/B05: DMS Archive Engine, Approval Workflow, Ledger Entry Guard (integer-cent), Ledger Analytics, Partner Open-Items | 4/4 PASS |
| **#466** | `1d3c499` | Konsolidirana integracija UVD V4.1/V4.2 RC07 verige (`#450–#458`, `e1f513b`) na `main` | 19/19 PASS |
| **#468** | `cf10074` | Phase D: sintetični uvoz bančnih izpiskov, SHA-256 deduplikacija, usklajevanje, CWE-1236 CSV in pregledani predlogi knjiženja | 4/4 PASS |
| **#471** | `026a42b` | Phase D.2: sledljivost materiala delovnih nalogov in povezovanje podpisanih dobavnic z računi (milli-units & centi) | 2/2 PASS (+ 2/2 `node --test`) |
| **#465** | `7ec3d79` | SP05 neodvisno sintetično knjiženje pregledanih računov + **Issue #469 varnostni popravek `spomky-labs/pki-framework` `1.6.4 → 1.6.5`** | 12/12 PASS (`php` 2m21s, `composer audit --locked` PASS) |

Zaprti povezani zahtevki/PR-ji:
- **Issue #459** (B01/B02/B05 claim) — zaprt.
- **Issue #467** (Phase D bank reconciliation claim) — zaprt.
- **Issue #469** (PKI Framework `PKSA-5fcg-ymjr-sx1z` / `GHSA-p4fv-3wh4-fgcj`) — zaprt po dejanski Composer regeneraciji `backend/composer.lock`.
- **Issue #470** (Phase D.2 traceability claim) — zaprt.
- **PR #451–#458** — zaprti kot vključeni v konsolidirani PR `#466` (`1d3c499`). Draft PR `#450` (docs-only baseline) ostaja arhivski/draft.

## 2. Formalna presoja SP04 / SP05 in FinAI 4.0

- **Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** — zavestno **ni umetno povišan**.
  - **P13 (SP04):** Koda bistveno zaključena (`0.1.17`, B01/B02/B05, bančno usklajevanje, sledljivost materiala); manjka popolna medplatformska pariteta in formalni neodvisni prevzem.
  - **P14 (SP04):** CI nadgradnja in šifrirana obnovitev PASS; manjka čisti fizični Windows offline rollback in podpisovanje namestitvenih paketov.
  - **P15 (SP05):** PWA šifriranje, podpis in loopback sinhronizacija PASS v CI; manjka fizična kamera, Android naprava, drugi brskalnik in offline identiteta/vloge.
  - **P16 (SP05):** Z združitvijo `#465` je zaprt manjkajoči del neodvisnega sintetičnega knjiženja pregledanih računov (`ReviewedFieldPosting.php`); manjka fizični OCR in identiteta naprave.

## 3. Varnostne in operativne omejitve

1. **UVD Mode C (GitHub write):** varno blokiran (`blocked_no_scoped_token`), brez ponarejenega zapisa.
2. **Fizični Windows/WebView2 QA:** `FinAI Desktop 0.1.17` in `UVD Studio 4.5.0-rc07` (`STANDARD` in `FULL OFFLINE`) sta **nepodpisani razvojni izdaji**; fizični Windows testi niso opravljeni v Linux VM okolju.
3. **Gostovanje:** nobenih sprememb na `laskot48`, `laskoteka.si`, STNG, DNS ali Vercel; oznaka `finai-no-host` ohranjena. Izključno sintetični podatki.

## 4. Naslednje prednostne naloge (`MASTER_PLAN_V4`)

1. UI povezava modulov Phase D (`syntheticBankReconciliation.mjs`, `autoPostingProposals.mjs`) in Phase D.2 (`materialTraceabilityLink.mjs`) v dejanske spletne delovne prostore (`BankingWorkspace.jsx`, `ProjectsWorkspace.jsx`).
2. Fizični Windows QA za `FinAI Desktop 0.1.17` in `UVD Studio 4.5.0-rc07` (`STANDARD` / `FULL OFFLINE`) ter fizični mobilni QA za PWA (`#427`).
3. Priprava podpisanih izdaj (po pridobitvi certifikata) in dokončanje paketov `P17–P20`.
