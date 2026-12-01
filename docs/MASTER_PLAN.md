# FinAI / e-integrator — MASTER PLAN 3.0

Potrjeno z nadaljevanjem NN, 2026-12-01. Operativna nadgradnja obstoječega NEXT46–59 načrta, ne začetek novega projekta. Veljajo PROJECT_RULES.md, strožje FinAI projektne omejitve in dokumentirani izolirani deploy postopki. Ta načrt ne odobri javne prijave, resničnih podatkov, migracij na gostovanju ali produkcijskega knjiženja.

## Cilj
Celovit modularni poslovni in računovodski sistem za MSP in računovodske servise. WEB na Hiper M, samostojni offline Windows (šifrirana trajna baza, prijava, podjetja, revizija, prenosna obnova), Mobile za terensko delo. Skupni poslovni pomeni, identifikatorji, denarne enote, pravila, statusi in dokazila; različni varni izvajalni sistemi. Mobilna PWA ni samostojna native izdaja. Self-hosted ostaja cilj.

## Razvojne smeri
- CORE: prejeti/izdani računi, dokumenti, partnerji, CRM, ponudbe, naročila, nabava, skladišča, proizvodnja, delovni nalogi, banke, DDV/FURS, e-računi in commerce.
- MULTIPLATFORM: WEB/API + Windows offline + Mobile; sinhronizacija z idempotenco, avtentikacijo, konflikti in preverljivimi prenosi.
- AUTOMATION: OCR/AI predlogi in pojasnila, človeška potrditev kritičnih odločitev, asinhrona opravila.
- MASTER: ločena platformna identiteta, MFA, revizija; zdravje, izdaje, podjetja, licence, naročnine, podpora, stroški, varnostne kopije; brez privzetega dostopa do poslovnih podatkov.
- RAPIDUPDATE: preverjeni nespremenljivi artefakti, manifest, atomarna namestitev in rollback; selektivni CI samo ob popolnem obsegu odvisnosti, enakem runtime in veljavnem dokazu; neznano pomeni test. Migracije ločeno.
- DESIGN: skupni design tokens, tipografija, dostopnost, odzivnost, večjezičnost in prilagodljive delovne površine.
- ACADEMY: verzionirana pisna pomoč, stabilni help ID, PDF priročnik, kratki videi iz dejanskega UI s sintetičnimi podatki in podnapisi.
- MARKETING: priprava znamke, tisk in digital; brez nepotrjenih trditev. Predloge ločene od aplikacijske izdaje.
- COMMERCIAL: paketi, licence, obračun, podpora, stroški AI, pogoji in zasebnost.
- PRODUCTION: neodvisni računovodski, varnostni, obnovitveni in pravni GO/NO-GO; podpisana namestitvena izdaja, dokaz čiste offline namestitve in nadgradnje.

## Izdaje po zaključenih poslovnih procesih (ne po številu PR)
| Paket | Vertikalni proces | Dokaz sprejema |
|---|---|---|
| R3.1 | Prejeti račun → človeška odobritev → predlog kontiranja → predpregled → sintetično knjiženje → dnevnik/konti/bilanca | Enaka kontrolna vsota na WEB/Laravel in Windows po dogovorjeni pogodbi; Mobile zajem ali jasno označeno še nedostopno; negativni primeri dvojne knjižbe, tuje podjetje, zaprto obdobje, rollback in revizija |
| R3.2 | CRM → ponudba → naročilo → dobavnica → račun → plačilo | Enotni identifikatorji, statusi, sledenje dokumentov in zalog; terenski zajem/podpis pilot |
| R3.3 | Nabava → več skladišč → proizvodnja → delovni nalog → stroški | Premiki in rezervacije, sledljivost, uskladitev količin in vrednosti |
| R3.4 | Banke, DDV, e-računi, FURS, poročila | Testne integracije, ločena davčna in računovodska validacija, brez pravih oddaj do odobritve |
| R3.5 | Izmenjava WEB/Windows/Mobile, obnovitev, podpisane izdaje | Offline čista namestitev, prenosna obnova, konflikt, idempotenca, dokaz povrnitve |
| R3.6 | Master, licence, podpora, Academy, marketing in komercialni GO | Neodvisni dokazi, brez tržnih trditev za nedokončane module |

R3.1 je prva prioriteta; ni nujno en sam PR, če varnost ali tehnične odvisnosti zahtevajo ločitev. Vzporedni paketi CONTROL in ACADEMY spremljajo poslovne izdaje. Produkcijsko pisanje in davčne integracije ostajajo blokirani do ustreznega QA/odobritve. Dejanski računovodski datum ni čas nastanka UTC; ločen model poslovnih obdobij je obvezen pred pravim knjiženjem.

## NN operativni cikel
1. Preberi DEVELOPMENT_STATUS.md, odprte PR in relevantno kodo; preveri rezultate, ne ponavljaj potrjenih nespremenjenih testov.
2. Izberi največji sklenjen izvedljiv vertikalni paket, vključi povezane platforme in dokumentacijo. Ponovno uporabi obstoječe storitve.
3. Izvedi kodo, ciljne sintetične teste in obvezne kritične odvisnosti. Ne izključi zaščit za hitrost. Če CI še poteka, zabeleži odprti PR in nadaljuj neodvisno varno delo v isti seji, kadar je izvedljivo.
4. Združi samo preverjene spremembe, spremljaj dovoljeno avtomatsko objavo, zabeleži dejanski commit, run, marker ali artefakt in omejitve.
5. Posodobi DEVELOPMENT_STATUS.md in pomoč za spremenjeni proces. Jasno razlikuj izvedeno, testirano, združeno, nameščeno in odobreno za resnične podatke. Ročni poseg samo če nujen, s točno povezavo/ukazom in pričakovanim rezultatom.

## Nespremenljive meje
Izključno FinAI, brez sprememb drugih projektov ali skupnega računa laskot48. Pisanje le v tehnično izoliranem okolju po preverjanju identitete, lastništva, poti, DB, SHA256, testov, obnovitvene točke in rollbacka. Brez skrivnosti v kodi/dnevnikih. Samo sintetični podatki do zaključka varnostnega in računovodskega QA. Pred javno produkcijo ločeno izolirano okolje in izrecni GO. Podrobnejši prejšnji načrt: FINAI_PRODUCT_DELIVERY_PLAN.md.
