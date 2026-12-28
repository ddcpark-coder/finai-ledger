# FinAI 4.0 — Unified Multi-Agent Handoff (`AGENT_HANDOFF.md`)

**Datum posodobitve:** 2026-12-28 (SP07 Consolidated Integrated Business Engine)
**Glavni aktivni agent:** Google Antigravity
**Krovna naloga:** GitHub Issue #476 (SP07 — organizacijski sklop, ne spreminja formalnega številčenja `P01–P20`)
**Potrjeno izhodišče:** `origin/main` @ `c29baf125689368bde39fd440e4e72236c4bfd77`
**Repozitorij:** `ddcpark-coder/finai-ledger`

## 1. Združeni PR-ji na `main` (do `c29baf1`)

| PR | Merge SHA | Vsebina |
|---|---|---|
| **#464** | `b478dd5` | Cycle II · Windows `0.1.17`, field review in read-only recovery |
| **#460** | `98d0f43` | B01/B02/B05: DMS Archive Engine, Approval Workflow, Ledger Entry Guard, Ledger Analytics, Partner Open-Items |
| **#466** | `1d3c499` | Konsolidirana integracija UVD V4.1/V4.2 RC07 verige (`#450–#458`) |
| **#468** | `cf10074` | Phase D: sintetični uvoz bančnih izpiskov, usklajevanje, CWE-1236 CSV in pregledani predlogi knjiženja |
| **#471** | `026a42b` | Phase D.2: sledljivost materiala delovnih nalogov in povezovanje podpisanih dobavnic z računi |
| **#465** | `7ec3d79` | SP05 neodvisno sintetično knjiženje pregledanih računov + PKI `1.6.5` (`#469`) |
| **#472** | `1c1429f` | Cycle III.2 zaključna predaja |
| **#474** | `501b020` | Cycle IV: izomorfni SHA-256, `SyntheticStatementProposalsPanel` v `BankingWorkspace.jsx`, `MaterialTraceabilityPanel` v `ProjectsWorkspace.jsx`, zlati test |
| **#475** | `c29baf1` | Uskladitev preverjenega stanja Cycle IV |

## 2. Izvedene funkcionalnosti SP07 (veja `feature/sp07-integrated-business-engine`)

1. **`docs/SP07_GAP_MATRIX.md`** — natančna matrika stanja (*DEMO / IMPL / INT / FORMAL*) po vseh modulih FinAI 4.0.
2. **`app/partners/PartnerOpenItemsPanel.jsx`**, vgrajen v `app/partners/PartnerWorkspace.jsx` — starostna analiza odprtih postavk (`current`, `1–30`, `31–60`, `61–90`, `90+`), kontrola kreditnega limita, povezana veriga dokumentov (`quote → order → delivery → invoice`) in CWE-1236 varni CSV izvoz.
3. **`app/documents/DmsArchiveGuardPanel.jsx`**, vgrajen v `app/documents/DocumentsWorkspace.jsx` — SHA-256 arhiviranje, blokada knjiženja pred OCR pregledom (`OCR_REVIEW_REQUIRED_BEFORE_POSTING`), ločitev dolžnosti (`SELF_APPROVAL_FORBIDDEN`), neodvisna odobritev in zaščita knjiženih dokumentov (`POSTED_DOCUMENT_IMMUTABLE`).
4. **`tests/business/sp07-full-business-engine.test.mjs`** — konsolidirani E2E test celotnega prodajnega in nabavnega procesa (`Quote → Order → Delivery → Invoice → Partial/Full Payment` + `PO → Receipt → Bill → DMS/OCR → Payment` + bruto bilanca `1200=0, 2200=0, 1100=782.00 EUR` + kreditni limit + CWE-1236 CSV + zaklep obdobja + storno).

## 3. Formalni napredek in odprte blokade

- **Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** — zavestno **ni povišan** brez zunanjih/fizičnih dokazil.
- **Odprti paketi:** `#382` (SP03 `P09–P12`), `#411` (SP04 `P13–P14` — fizični Windows offline rollback in podpisovanje), `#427` (SP05 `P15–P16` — fizična Android naprava, kamera, OCR), `#43`/`#51` (OFFLINE-02 / 02D), `#214` (izolirana API avtomatizacija).
- **UVD Mode C:** varno blokiran (`blocked_no_scoped_token`).
- **Varnostne meje:** nobenih sprememb `laskot48` (read-only), `laskoteka.si`, STNG, DNS, SSL, SSH ali Vercel. Oznaka `finai-no-host` ohranjena. Izključno sintetični podatki.
- **Naslednji korak (SP08):** fizični Windows QA za `FinAI Desktop 0.1.17` in `UVD Studio 4.5.0-rc07` (`STANDARD` / `FULL OFFLINE`), podpisovanje namestitvenih paketov, fizični mobilni PWA QA (`#427`) ter `P17–P20`.
