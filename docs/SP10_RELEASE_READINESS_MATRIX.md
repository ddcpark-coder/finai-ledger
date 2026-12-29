# FinAI 4.0 — SP10 Release Readiness Matrix (`SP10_RELEASE_READINESS_MATRIX.md`)

**Datum:** 2026-12-29
**Status javne produkcije:** **NO-GO** (izključno sintetični podatki, brez produkcijske aktivacije)
**Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)**

| Artefakt | Trenutna različica | Stanje gradnje (CI) | Podpisovanje | Fizični QA | Produkcija |
|---|---|---|---|---|---|
| FinAI WEB (static) | Cycle V (`main`) | **CI PASS** (`Build static web release for Hiper M`) | N/A | Brskalniški CI PASS | **NO-GO** (čaka izolirano objavo) |
| FinAI Laravel API | Cycle V (`main`, PKI `1.6.5`) | **CI PASS** (`php`, `composer audit --locked`) | N/A | In-memory SQLite QA | **NO-GO** (brez live migracij) |
| FinAI Windows `STANDARD` | `0.1.17` (#464) | **CI PASS** (`unsigned-installer`) | **NEPODPISANO (dev)** | **Odprto** (#411) | **NO-GO** |
| FinAI Windows `FULL OFFLINE` | `0.1.17` (#464) | **CI PASS** (`unsigned-installer`) | **NEPODPISANO (dev)** | **Odprto** (#411) | **NO-GO** |
| FinAI Mobile PWA | Cycle V (`main`) | **CI PASS** (`mobile-pwa`, `delivery`) | N/A | **Odprto** (Android/kamera, #427) | **NO-GO** |
| UVD Studio `STANDARD` | `4.5.0-rc07` (#466) | **CI PASS** (`build-uvd-windows`) | **NEPODPISANO (dev)** | **Odprto** | **NO-GO** |
| UVD Studio `FULL OFFLINE` | `4.5.0-rc07` (#466) | **CI PASS** (`build-uvd-windows`) | **NEPODPISANO (dev)** | **Odprto** | **NO-GO** |

## Obvezni ročni posegi pred V1.0 / produkcijo
1. Fizični Windows QA (`0.1.17` in `UVD 4.5.0-rc07` — namestitev, nadgradnja, offline rollback, DPI 100–200 %).
2. Fizični Android/kamera/drugi brskalnik QA za Mobile PWA (`#427`).
3. Code-signing certifikat za podpisovanje Windows in UVD namestitvenih paketov.
4. Neodvisni pravni, računovodski in EN 16931 prevzem (`#382`).
5. Namensko omejen GitHub token za UVD Mode C (trenutno `blocked_no_scoped_token`).
