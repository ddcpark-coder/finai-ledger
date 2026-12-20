# FinAI 4.0 — razvojni načrt do aktivne testne izdaje (WEB / Windows / Mobile)
Datum: 18. 12. 2026. Namen: interni testni RC z izključno sintetičnimi podatki; ni javna komercialna izdaja, zakonska certifikacija ali dovoljenje za dejanske transakcije. Izvor: MASTER_PLAN_V4.md, FINAI_MODULE_CATALOG_V4.json, #382, #411.

## 1. Izhodišče in definicija konca
**Aktualizacija 18.12.:** SP04.1–7 merged; Windows 0.1.7 unsigned synthetic QA, #418 six exact-head workflows PASS. Next SP04.8 procurement/invoice integration and DMS; physical offline acceptance remains open. Historical baseline below is retained for traceability.
- P01–P08: predhodno sprejeti; ne ponavljamo nespremenjenih testov. P10 formalno sprejet za razvoj, P09/P11/P12 odprti zaradi zunanjih dokazil. Formalno 9/20 (45 %).
- #412 main b1f05aaa2db110df071aa1c03125a085886b0bba: 5/5 CI, nativna sintetična plačana prodaja, šifrirani trezor, bralni pregled, obnovitev in ponovna namestitev iste različice.
- WEB #407 in API #409 sta varovani sintetični gostovani izdaji; Windows razvojni namestitveni artefakt 0.1.1; Mobile PWA razvojni postopki že obstajajo, ne potrjena fizična naprava.
- Novi kandidat SP04.2: sintetično celotno vračilo kupcu, neprepisana izvorna temeljnica, ponovno odprtje in šifrirana prenosna obnova; dejanska različica 0.1.2 in nadgradnja z 0.1.1. Rezultati CI se zabeležijo šele po izvedbi.

**TEST_ACTIVE** pomeni hkratno razpoložljivost treh identificiranih izdaj: zaščiten WEB/API na Hiper M (izključno einteg86), samostojni nameščeni Windows testni program brez interneta in namestljiva Mobile PWA na testni napravi. Vsaka ima enak sintetični podatkovni scenarij, dokazljive pravilne zneske, pravice, revizijo, varno obnovo in uporabniški postopek. Ni avtomatskega GO za resnične podatke. Če posamezno zunanje merilo ostane blokirano, izdaja lahko obstaja kot omejen interni pilot z izklopljeno nepodprto funkcijo, ne pa kot polno sprejet paket.

## 2. Platformna delitev
| Zmogljivost | WEB | Windows | Mobile |
|---|---|---|---|
| Identiteta in pravice | prijava, RBAC, MFA, tenant | lokalna seja, RBAC, DPAPI, SQLite3MC | PWA prijava, tenant, šifrirana lokalna vrsta |
| Poslovno jedro | polni sintetični ERP, trajna API baza | samostojno knjiženje brez strežnika, lokalna evidenca in poročila | terenski zajem in potrjeni dogodki; knjiženje samo po varovani poslovni pogodbi |
| Dokumenti | DMS, verzije in povezave do izvorov | lokalna šifrirana hramba, izvoz in obnova | zajem slike, podpis, dobavnica, offline outbox |
| Integracija | namenski testni adapterji in API | ročna/varna sinhronizacija, nikoli odvisnost lokalnega zagona | outbox, konflikt, idempotenten ACK |
| Dostava | atomarna varovana namestitev Hiper M in rollback | self-contained x64, offline WebView2, setup, podpis/manifest pred javno distribucijo | HTTPS PWA, manifest, SW, cache in nadgradnja |

## 3. Izvedbeni paketi, odvisnosti in sprejem
| Sklop | Razvojne naloge | Minimalni ciljni dokazi / rezultat |
|---|---|---|
| SP04.2 P13–14 | nativno celotno vračilo, nespremenjena originalna prodaja, računska uskladitev, pravice, ponovitev brez dvojne knjižbe; nadgradnja 0.1.1→0.1.2, obnovitev | native CI, dejanski stari setup → novi setup, različni hash/versions; dva zaprta dnevnika, debet=kredit 1176,00 EUR, zaloga 100,00, denar –122,00, vstopni DDV 22,00, izid 0; napačno geslo zavrnjeno. |
| SP04.3 P13–14 | razširitev lokalnega trajnega jedra, dokumenti in saldakonti (delne poravnave, avansi, korekcije, zaprtje obdobja), zaloga/LOT in nabava, skupna pogodba s WEB; native UX za osnovno/običajno/napredno, pregled in pravice | en sklenjen offline poslovni tok s ponovno odprto bazo, isti izračuni v WEB/Windows, revizija, zavrnitev neveljavne in tuje operacije; obnovitev na ločenem testnem Windows profilu; ročni clean-device offline install, nadgradnja in rollback. Fizična naprava je predpogoj, podpis javne distribucije ostane P19/20. |
| SP05.1 P15 | mobilni podpis/dobavnica, barcode, terenski delovni nalog, fotografije, tenant in varna local storage, brez povezave | fizični Android in drugi ciljni brskalnik, zagon iz domačega zaslona, airplane-mode, ponovni zagon, podpis in SHA, prenosna obnova, izolacija |
| SP05.2 P16 | outbox, duplicate/retry, konflikt, ročna rešitev; OCR/AI predlog, izrecna potrditev, brez kritičnega samodejnega knjiženja | en offline dogodek → ponovna povezava → eno knjiženje → ACK; ponovitev in konflikt ostaneta varna; AI sintetičen predlog/odklon/odobritev, brez zunanjih resničnih dokumentov |
| SP06.1 P17 | platformni Master, licence/entitlements, ločena platformna identiteta, zdravje brez privzetega dostopa do poslovnih podatkov; register 30 skupin | tenant aktivira dovoljene module, odvisnosti in RBAC, izklop ne briše podatkov, admin Master ne bere poslovnih podatkov brez pooblastila |
| SP06.2 P18 | RapidUpdate: manifest, verifikacija izdaje, backup, rollback, verzioniran Academy, pomoč, onboarding in nivoji zahtevnosti | prirejen manifest zavrnjen; prekinjena ali napačna nadgradnja se varno povrne; pomoč za vsako aktivno funkcijo na treh platformah; brez avtomatskega brisanja/produkcijskih sprememb |
| SP07.1 P19 | skupni RC1 in ena verzionirana sintetična baza; celoviti tokovi, zmogljivost, pravice, cross-platform primerjava, neodvisni QA računovodstva, varnosti, dostopnosti in dokumentov | matrix spodaj, vsi kritični testi PASS; fizični napravi in ločeni profili; brez odprtih kritičnih napak; pripravljeno dokazilo P09/P11/P12 |
| SP07.2 P20 | aktivacija varovanega WEB/API, Windows testni installer, Mobile testna PWA; evidence, rollback, kontrola stanja, navodila za testne uporabnike | manifest commit/hash za tri izdaje, varovana namestitev, uspešni live smoke testi, dokumentiran povratek; izrecni GO za TEST_ACTIVE, ločen NO-GO za javno komercialno uporabo do legal/security/device gates |

### Vzporedni tok — P09, P11, P12
- P09: uradni validator za sintetični e-račun in dobropis, poslovno-semantična pravila in neodvisna verifikacija podpisa, dokazilo z različico validatorja in hash. Brez dejanske oddaje računov ali e-pošte brez dovoljenja.
- P11: testni ponudniki Shopify/WooCommerce/POS, namenski sandbox, podpis in retry/timeout, idempotenca, RMA, zavrnitev/konflikt in dokazilo na napravi s testnim referenčnim ID. Brez resničnega plačila.
- P12: pregled dejanskega UI na vseh relevantnih velikostih, tipkovnica, čitljivost, kontrast, bralnik zaslona, KPI → originalno dokazilo + RBAC. Neodvisni pregled odprtih točk in odprava ugotovitev.
- Vsi zunanji pogoji so ločeno označeni. Izvedljive naloge drugih paketov tečejo vzporedno, ne znižujemo meril.

## 4. Pokritost vseh 30 ciljnih modulnih skupin
| Skupina | Ciljna testna funkcionalnost | Vodilni sklop |
|---|---|---|
| S01–S02 | identiteta, seje, pravice, podjetja/enote, izolacija | SP04–05, SP07 |
| S03 | register, odvisnosti in licence | SP06.1 |
| S04–S06 | poslovni engine, podatkovna shema, šifriranje in revizija | SP04.3, SP07 |
| S07–S08 | DMS, verzije, dogodki in opravila | SP04.3, SP05 |
| S09 | outbox, konflikti, ACK, samostojni offline režim | SP05.2 |
| S10–S11 | podpisani manifest, rollback, Master brez privzete vidnosti tenantov | SP06 |
| S12 | prilagodljivi UI in Academy | SP06.2, SP07 |
| B01–B03 | računovodstvo, davki/e-računi, banke/blagajna | P09, SP04.3, SP07 |
| B04–B06 | CRM, prodaja, nabava | P09/P10, SP04.3 |
| B07–B08 | zaloge/LOT/serije, MRP, proizvodnja, projekti | P10, SP04.3, SP07 |
| B09–B10 | osnovna sredstva, kadri/plače/potni nalogi | SP06–07: preveri obstoječi runtime, dopolni manjkajoče kritične poti; brez realnih obračunov |
| B11–B12 | DMS in analitika/drill-down | P09/P12, SP04.3 |
| D01–D03 | OCR/AI, commerce/POS, terensko delo | P11, SP05 |
| D04–D06 | CRM plus, dodatni ERP/BI, varovane integracije | SP06–07: osnovne obvezne poti; razširitve po potrjenem obsegu |
Katalog je ciljna arhitektura, ne dokaz implementirane funkcije. V SP07 izdelati inventuro dejanskih modulov ACTIVE_QA / PARTIAL / NOT_IMPLEMENTED / EXTERNAL_BLOCKED. Brez zavajajočih gumbov ali označb. Obvezne funkcije ni dovoljeno izločiti iz prevzema.

## 5. Skupni preizkusni scenariji
- **T1** CRM → ponudba/naročilo → nabava/prejem → proizvodnja → dobava → faktura → plačilo → GL in KPI. Pravilnost količine, cene, davka, zaloge, kontov in revizije; neposredno in po odobritvi.
- **T2** plačana prodaja → celotno/delno vračilo → dobropis/refund → uskladitev, izvor nespremenjen, ponovitev ne podvoji dogodka, zaprtje obdobja zavrne nevaren poseg.
- **T3** enak sintetični primer WEB in Windows, primerjava celoštevilskih centov, dokumentov, stanj in dnevnika; mobilni terenski dogodek preko enkratnega ACK.
- **T4** ločeni podjetji, računovodja/bralec/admin, iztek seje, napačna identiteta, napačen ključ; zavrnitve preverjene na poslovnem sloju, ne le UI.
- **T5** obnova na novem profilu in novi napravi, napačna fraza brez izpisa podatkov, upgrade/migracija in rollback, čista namestitev brez povezave; UI na namizju in telefonu.
- **T6** podpisani sintetični webhook in izpad, retry/konflikt, OCR predlog z odobritvijo, neodvisni format/podpis (P09/P11); dostopnost P12.

## 6. Operativna organizacija in ocena
- Predvidoma 8 večjih izvedbenih ciklov (SP04.3, SP05.1/.2, SP06.1/.2, SP07.1/.2 ter vzporedni P09/P11/P12 prevzem). Število je načrt, ne zagotovilo rokov. Če je potreben dodatni razvoj modulov B09/B10/D04-D06, se obseg in cikli posodobijo po inventuri.
- Vsak cikel: pregled zadnjega commita, ena združena sprememba, ciljni testi spremenjenih poti in kritičnih odvisnosti, natančen CI head, merge, register, poročilo o blokadah; ne ponavljaj nespremenjenih širokih testov. Splošni RC1 preizkus enkrat pred testno aktivacijo.
- Hiper M samo za večjo varovano spletno/API izdajo po aktualni preflight izolaciji einteg86, database scope, SHA256, prejšnji release, rollback, HTTPS marker; brez rutinske diskovne kvote, brez posegov v Laškoteka/STNG/skupne nastavitve.
- Windows namestitveni paket na GitHubu, brez samodejne namestitve na uporabnikov računalnik; fizični preizkus na namenski napravi mora biti izrecno dogovorjen. Mobile prav tako na namenski testni napravi. Nobenega resničnega podatka, ključa, plačila ali javne objave.
- Formalni mejniki se spreminjajo samo po dokazih: trenutno 9/20; po sprejetju P13–14 največ 11/20 (55 %), če P09/P11/P12 še niso sprejeti; ko so vsi P09–P14 sprejeti 14/20 (70 %); P15–16 80 %, P17–18 90 %, P19–20 100 %. To ni odstotek napisane kode.
- Izvedljivi interni razvoj se nadaljuje brez čakanja na zunanjo oceno; ročni poseg samo za dokazila, ki jih CI ne more nadomestiti.

## 7. Končna predaja
Enoten release ID in manifest z exact commit/shas, povezave do treh artefaktov/domen, seznam aktivnih in omejenih modulov, testni računi brez skrivnosti v dokumentaciji, navodila za zagon/izvoz/obnovo, zapis GO/NO-GO in odzivni načrt za kritično napako. Interni testni pilot ni dovoljenje za produkcijo z resničnimi podatki.

## 8. Posodobitev 20. 12. 2026 — verified SP04.8 / SP05.1
#426 Windows 0.1.8, exact prior installer upgrade and synthetic native purchase-to-pay PASS; #428 mobile protected vault/outbox and static PWA artifact PASS, vključno z 20 brskalniškimi testi. Formal 9/20 (45%), ni TEST_ACTIVE. Windows in Mobile sta omejeni testni izdaji, ne ekvivalent celotnega kataloga. WEB protected synthetic #428 main d2bc3864de9d72ad83e16ba0ae620c9eb41462a8, Hiper M run 50636782557 stage/promote and exact live marker PASS; API zgodovinski #409, nespremenjen.

### Preostali konsolidirani cikli (ocena 7–10, ni garancija)
1. SP04.9A: večvrstična nabava, delni prevzemi in količinske/cenovne uskladitve, korekcije dobavitelja, DMS sintetičen uvoz in varna obnova.
2. SP04.9B: nativna proizvodnja in delovni nalogi, več avansov/vračil, uporabniške vloge/prilagoditve in ena nova ciljna Windows izdaja; P13/P14 fizična naprava in downgrade/rollback.
3. SP05.2: avtenticiran sintetičen poslovni ACK, trajna vrsta, retry/konflikt in ročna rešitev, OCR predlog s potrditvijo; Android in drugi ciljni brskalnik, offline zagon, prenos na drugo napravo in enkratna poslovna obdelava. P15/P16 odprta do dokazil.
4. SP06.1: Master in entitlements, odvisnosti, ločena platformna identiteta, RBAC in katalog vseh skupin (P17).
5. SP06.2: RapidUpdate manifest, rollback, Academy, dostopnost in adaptiven UI (P18); dopolni B09/B10 in D04–D06 po inventuri, ne izključi obveznih modulov.
6. SP07.1: skupni RC in ena sintetična baza, celoviti T1–T6, primerjava WEB/Windows/Mobile; neodvisni P09/P11/P12 uradni in fizični/varnostni testi (P19).
7. SP07.2: enoten manifest, varovana namestitev WEB/API, Windows in Mobile testni izdaji, smoke in rollback; ločeni GO/NO-GO (P20).
Dodatni do 3 cikli za ugotovitve po inventuri/QA; zunanji validatorji, ponudniški sandbox, fizični Windows/Android in neodvisni pregledi niso pod nadzorom CI in se ne štejejo kot opravljeni. Javna komercialna produkcija ostaja NO-GO.

### SP04.9A kandidat — 20. 12. 2026
Večpostavkovno naročilo in delni prevzemi prek rezerviranih podnaročil: vsak prevzem ima lasten račun/poravnavo v istem obstoječem GL. Uvoz omejene sintetične UTF-8 listine je povezan z naročilom in hranjen v šifrirani revizijski verigi. Kandidat 0.1.9; CI in nadgradnja še nista potrjena. Združeni račun več prevzemov, dobropisi/vračila, proizvodnja, več avansov, razširjeni DMS in fizični testi ostajajo odprti.

### 20. 12. 2026 – potrjena interna izdaja Windows 0.1.10
#432 je nadomestil omejitev ločenih računov. Podprti so združeni račun, vračilo blaga z dobropisom po prevzemu, delna povračila, zaključek proizvodnje po materialnem strošku in več avansov z vračili pred računom. Nadgradnja iz originalne 0.1.9 in prenosna obnova sta uspeli. Še odprto pri P13/P14 so načrtovanje in fazna proizvodnja, stroški dela in režije, širša prilagodljivost, uporabniške pravice ter čista fizična namestitev in povrnitev.
#433 je omejil ponovitve prejetih paketov na prvotno različico. Strežnik vrača UUID, izhodiščno različico in SHA256. Naslednji korak je preverjanje teh podatkov na odjemalcu ter ločena potrjena poslovna obdelava. Ostajajo OCR s potrditvijo, fizične naprave in neodvisni prevzemi. #434 omogoča izrecno izpustitev prenosa in objave API-ja z oznako [finai-no-host] v sporočilu združitve. Pred prihodnjim prenosom zahtevaj dokaz preverjanja baze in povrnitve pred pisanjem. Formalno 9/20.
