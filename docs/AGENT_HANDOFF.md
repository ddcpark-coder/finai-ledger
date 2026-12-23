# FinAI 4.0 — Unified Multi-Agent Handoff (`AGENT_HANDOFF.md`)

**Datum posodobitve:** 2026-12-23
**Glavni aktivni agent (Cycle III takeover):** Google Antigravity (začasni prevzem nedokončanih nalog ChatGPT Work zaradi zapolnjene kvote)
**Neaktivni agenti:** DeepSeek (začasno neaktiven), Jules (izključen iz novih nalog)
**Repozitorij:** `ddcpark-coder/finai-ledger`

## 1. Aktualno stanje glavne veje (`main`)

- **`main` SHA (ob začetku Cycle III):** `fcf53465c3a715b7250a64f6fde6b4376f811f48`
- **Združeno v `main` v tem ciklu:**
  - **PR #464** (`b478dd5`): Cycle II · Windows `0.1.17`, field review in read-only recovery (`einteg86` samo status check; brez sprememb `laskot48`).
  - **PR #460** (`98d0f43`): FinAI B01/B02/B05 — DMS Archive Engine, Approval Workflow, Ledger Entry Guard (integer-cent, DDV 22/9.5/5/0, zaklep obdobij, storno), Ledger Analytics (read-only), Partner Open-Items & Directory. Brez prekrivanja s PHP jedrom `#464/#465`. Issue `#459` zaprt.
- **Formalni prevzem FinAI 4.0:** **9/20 paketov (45 %)** — nespremenjeno brez formalnega zunanjega prevzema in fizičnega Windows QA.

## 2. Odprti PR-ji in razvojne veje

| PR | Veja | Stanje | Opombe |
|---|---|---|---|
| **#465** | `work/sp05-reviewed-journal-20261223` (`05e8bdb`) | Rebasano na `main` (`b478dd5`), **BLOKIRANO zaradi `php` CI** | 9/9 ostalih testov PASS. `php` pade na `composer audit --locked --no-interaction` (novo varnostno obvestilo Packagist med 19:14Z in 22:41Z dne 2026-12-23; `composer.lock` ni bil spremenjen). Ni združeno v `main` do odprave obvestila! |
| **#466** | `integrate/uvd-rc07-main` (`81af37d`) | Odprto — CI v teku | Konsolidirana integracija celotne verige UVD `#450–#458` (`e1f513b`) na `main` (`98d0f43`). Edini konflikt (`docs/PROJECT_STATE.json` seznam agentov) razrešen; `desktop/windows/EIntegrator.Desktop.csproj` združuje Windows `0.1.17` in UVD `RuntimeIdentityProvider.cs`. |
| **#450–#458** | `docs/uvd-v41-foundation` .. `feature/uvd-rc04-multi-project` | Zajem v PR #466 | Po uspešni združitvi `#466` naj se ustrezno zaprejo/arhivirajo kot vključeni. |
| **Phase D (nov)** | `feature/finai-phase-d-bank-proposals` | V teku (Issue `#467`) | Sintetični uvoz bančnih izpiskov, deduplikacija SHA-256, usklajevanje (full/partial/overpayment/ambiguous/unmatched), CWE-1236 varni CSV izvoz in deterministični predlogi knjiženja z obveznim neodvisnim pregledom (`SELF_APPROVAL_FORBIDDEN`). |

## 3. Varnostne in operativne blokade

1. **PR #465 (`composer audit --locked`):** Potrebno je pregledati novo Composer varnostno obvestilo in posodobiti prizadet paket v `backend/composer.lock` na gostitelju z dostopom do Packagist, nato ponoviti `php` CI in združiti `#465` v `main`.
2. **UVD Mode C (GitHub write):** Ostaja varno blokiran (`blocked_no_scoped_token`) — brez ponarejenega zapisa v GitHub.
3. **UVD Windows fizični QA:** Namestitvena paketa `UVD 4.5.0-rc07 STANDARD` in `FULL OFFLINE` sta **nepodpisani razvojni izdaji**; fizični Windows/WebView2 testi niso opravljeni v Linux VM okolju.
4. **Gostovanje:** Nobenih sprememb na `laskot48`, `laskoteka.si`, STNG, DNS ali Vercel. `finai-no-host` ostaja nedotaknjen.

## 4. Rezultati ciljnih testov

- `tests/business/phase-d-bank-reconciliation.test.mjs`: `node --test` (glej zaključno poročilo za končni izid).
- PR #464: 18/18 nepreskočenih CI postopkov PASS pred združitvijo.
- PR #460: 4/4 nepreskočenih CI postopkov PASS pred združitvijo.
- PR #465: 9/10 nepreskočenih CI postopkov PASS (edino `php` FAIL zaradi `composer audit --locked`).
- PR #458 (`e1f513b`): 13/13 nepreskočenih CI postopkov PASS pred integracijskim PR #466.

## 5. Stanje izdaj

- **WEB:** Statni sintetični paket v CI PASS; brez produkcijske objave v tem ciklu.
- **Windows FinAI Desktop:** `0.1.17` (PR #464 združen v `main`; `unsigned-installer` CI PASS).
- **Windows UVD Studio:** `4.5.0-rc07` STANDARD & FULL OFFLINE (nepodpisani razvojni izdaji, vključeni v PR #466).
- **Mobile/PWA:** `mobile-pwa` in `delivery` CI PASS na `#464`/`#465`.

## 6. Naslednje prednostne naloge

1. Odpraviti `composer audit --locked` obvestilo na PR #465 in združiti `#465` v `main`.
2. Po končanem CI združiti PR #466 (UVD RC07) in PR za Phase D (`feature/finai-phase-d-bank-proposals`) v `main`.
3. Nadaljevati Phase D: povezava dobavnic z računi in sledljivost materiala/delovnih nalogov, UI integracija bančnega usklajevanja in predlogov knjiženja, ter priprava na UVD V1.0 po fizičnem Windows QA.
