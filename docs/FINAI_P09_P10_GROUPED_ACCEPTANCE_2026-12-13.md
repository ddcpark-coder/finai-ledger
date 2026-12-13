# Paketa 09 in 10 – združeni prevzem (13. 12. 2026)

## Zakaj napredek stoji
8/20 = formalno sprejeti paketi, ne delež kode. Paket 09: 3/5 omejenih QA meril (R60 matrika), merili 3 in 5 odprti. R61–73 bistveno dopolnili avanse/korekcije in zaloge, brez popolnega zakonitega dokumenta, enotnega večzahtevnega prevzema in trajnega platformnega izvajanja. Paket 10: R74–82 preveč ozko poglabljanje proizvodnega računovodstva; obvezni LOT/serije, inventura, MRP, kakovost, kooperanti, več skladišč, trajnost in uskladitev niso celovito prevzeti. Ne označuj nepreverjenega obsega kot narejenega. R81.1 potrjen in nameščen; R82 začetno 7/8 CI, 403 na prvem HTTP testu. Dopolnjena testna seja z Origin kot obstoječi uspešni primeri; brez sprememb middleware. R82 združeno vključuje PHP/JS/C# skupni sintetični primer, offline panel v field in offline, Windows self-test. Čaka CI.

## Preostali združeni sklopi – cilj, ne zagotovilo števila PR
| Sklop | Obseg | Dokaz sprejema |
|---|---|---|
| A – P09 komercialna vertikala | Ponudba, predračun, račun, avans, korekcija, vračilo, DMS, odobritev in poravnava | En večzahtevni test celotnega toka, pravilni saldakonti, dokazila, stanje zalog, davčni kontrolni izračuni; pravna veljavnost ostane ločen gate |
| B – P10 operativne zaloge | Popis/razlike, LOT/serije, več skladišč, rezervacije, izdaje/prevzemi | Trajna izolirana testna baza, sledljivost od izvora, količine/vrednosti, ponovni zagon in revizija |
| C – P10 proizvodna vertikala | MRP, delovni nalogi, faze, kakovost, kooperanti, WIP in stroški | Enoten proizvodni primer in kontrola z GL, varen storno za podprti obseg, zavrnitev nepodprtega |
| D – skupni prevzem 09/10 | WEB, Windows, Mobile, obnova, uporabniški tok | Neodvisni platformni rezultati, trajna izvedba in obnovitev; popravki samo neuspešnih/novih funkcij; brez lažnega native/offline PASS |

Pravila: ne odpiraj nadaljnjega samostojnega cikla za poliranje R74–82, razen napake, ki blokira prevzem. Za vsak sklop najprej preveri obstoječe dokaze, zapri vrzeli v enem PR, kadar odvisnosti dovolijo. Ob blokadi nadaljuj drugi sklop. Ne izključi zahtevanih meril in ne razglasi GO. R82 skupni offline primer ni trajno lokalno knjiženje ali fizični preizkus naprave. Ocena 17–25 ciklov ni bila ponovno izmerjena in ni zanesljiva; število prihodnjih NN ni merilo. Vse izključno FinAI, brez Vercel, brez resničnih podatkov in gostovanih migracij.

## R83 grouped progress
R82.2 14/14 PASS merged 35d204b84bd768fcfae82117644c493401c189f9. B: new tracked LOT/serial movement and count reconciliation on existing quantity tables, isolated QA with no hosted schema. A: extend existing commercial end-to-end integration to file persistence/reopen and revalidate receivable, corrected return, separate advance tax projection and archive bytes. Exact-head tests pending. No new fiscal issuance, no native durable execution. Next focus: validate outcomes, complete tracked-stock integration with reservations/document sources and manufacturing planning/quality/outsourcing, not additional production ledger polish.

R83.1: initial 179/180 integration PASS; LOT/serial passed, reopen blocked by memory-only bank gate. Strict test-file-only linked advance readback, no bank write or generic gate relaxation. C: consolidated single-level MRP against shared stock pool and preferred supplier lead time. Quality/outsourcing, actual procurement integration and device execution still open. CI pending.

R84: R83.1 merged after 2/2 PASS; P09 private file readback verified. C: opt-in quality release gate and whole-batch external service evidence on deferred work orders, with independent inspection and receipt linkage; actual subcontract purchase/transit/cost and partial release remain open. No new hosted migrations or device execution. Exact-head CI pending.

R85: R84 merged 2/2 PASS. A/C: one shortage to supplier-bound purchase draft, source fingerprint and mapped receipt, duplicate conversion prevention; explicit confirmation via exact snapshot, ordinary approval policy retained. Integrated test candidate. LOT-to-commercial document integration and native durable execution still open.

R86: R85 accepted 2/2 PASS. B/A: bounded commercial LOT linkage from released purchase through delivery, exact source and duplicate execution guards; private file reopen evidence candidate. No cost valuation integration or approval-required tracked receipts. Next acceptance focus: explicit remaining criteria and real durable Windows/Mobile workflow rather than extending isolated evidence indefinitely.

R86.1: R86 initial 180/181 tests PASS; source policy version failure fixed in test savepoint, no policy gate change. User approved V4; [MASTER_PLAN_V4.md](MASTER_PLAN_V4.md) is active after merge. No new feature expansion until R86 exact-head proof and consolidated P09/P10 remaining gates. Academy topics for verified MRP, quality and draft LOT trace added.

R86.1 accepted 2/2 CI PASS, 181/181 foundation tests (3867 assertions). Main 2a45c2b8d1b72b417534be660e7e5a8e593a55a4. Document-linked LOT quantity flow and private reopen passed; still separate from valuation/reservations, single line, direct policy only. No formal acceptance increment.