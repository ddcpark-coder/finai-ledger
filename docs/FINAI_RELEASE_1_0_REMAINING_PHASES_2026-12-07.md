# FinAI – poročilo o preostalem razvoju do izdaje 1.0
Datum: 7. 12. 2026. Ocena po R3.4R (kandidat, CI še ni potrjen).

## Metoda in izhodišče
Pregled MASTER_PLAN.md, FINAI_PRODUCT_DELIVERY_PLAN.md, PRODUCT_COVERAGE_REVIEW_2026-12-04.md in DEVELOPMENT_STATUS.md. PR #297: pet uspešnih CI, združen bba66ba5bb8cd296aa94b6ad730b5c0b413012f8; avtomatska namestitev potrjena. R3.4R dodaja generiranje omejenega e-SLOG XML in povratno validacijo, vendar kandidat še ni sprejet. Število PR, vrstic kode ali tabel ni merilo dokončanosti. Testni izračuni, demo zasloni, izolirani SQLite :memory: in nameščena zasebna API koda niso dokaz uporabnosti z resničnimi podatki. R3.1–R3.4 imajo obsežne delne dokaze; celovitost poslovnih procesov na vseh platformah ni potrjena. R3.5 in R3.6 ostajata odprta. Ni neodvisne revizije celotnega sistema.

## Ocena
20 načrtovanih večjih funkcionalnih paketov po sprejemu R3.4R, z rezervnim razponom 20–24, če bo potrebno ločeno delo na davčnih formatih, plačah, sinhronizaciji ali ugotovitvah QA. To je nova operativna razčlenitev dosedanjega načrta, ne obljuba točnega števila PR ali ukazov NN. Posamezni paket lahko vsebuje več PR, razvojna in sprejemna preverjanja. Paketi se združujejo ali izvajajo vzporedno, kadar odvisnosti dovolijo. Ne določamo datuma komercialnega GO brez merljivih sprejemnih dokazov.

| Št. | Paket | Minimalni dokaz sprejema |
|---:|---|---|
| 1 | E-računi in davčne povezave | Uskladitev zaokroževanja, odobritev, aktualna XSD/Schematron, KIR/KPR, DDV-O/RP-O in popravki; kontrolni primeri, brez pravih oddaj do GO |
| 2 | Glavna knjiga in računovodski izkazi | Dnevnik, kartice kontov, bruto bilanca, bilanca stanja in IPI, uskladitev do temeljnic |
| 3 | Zaključek leta in napredno računovodstvo | Začetna stanja, zaključek/prenos, storni, razmejitve, tečajne razlike, stroškovna mesta; preverjeni preseki |
| 4 | Banke, plačila, blagajna | Trajni saldakonti, razdelitve, SEPA, opomini, likvidnost, fiskalizacija kjer relevantna; brez dvojnega knjiženja |
| 5 | Osnovna sredstva | Register, pridobitve, amortizacija, izločitve, inventura, kontrola z glavno knjigo |
| 6 | Potni nalogi in stroški | Predplačila, povračila, priloge, odobritev in knjiženje |
| 7 | Kadri in plače | Kadrovska evidenca in čas; preverjen lastni obračun ali integracija ponudnika, REK-O, plačilne liste, knjiženje |
| 8 | Trajni CRM | Kontakti, priložnosti, aktivnosti, opomniki, komunikacije, deduplikacija in vloge; podatki preživijo ponovni zagon |
| 9 | Prodaja, nabava in DMS | Celovita trajna veriga ponudba–račun, nabava, avansi/vračila, priloge, politike odobritev |
| 10 | Zaloge in proizvodnja | Več skladišč, LOT/serije, inventura, MRP, kakovost, kooperanti, vrednotenje, WIP in dejanska uskladitev |
| 11 | Commerce in integracije | API za spletne trgovine, POS, uvoz/izvoz, webhook, reklamacije; varna idempotenca |
| 12 | Analitika in spletni uporabniški vmesnik | Realno povezani zasloni vseh ključnih modulov, KPI, denarni tok, marže, drill-down, odzivnost in dostopnost |
| 13 | Windows offline jedro | Samostojna namestitev, šifrirana trajna baza, prijava, tenant, revizija, ključni poslovni procesi |
| 14 | Windows izenačevanje in obnovitev | Enaki kontrolni rezultati, prenosna obnova, podpisan namestitveni paket in nadgradnja brez interneta |
| 15 | Mobile | Terenski zajem, podpis dobavnic, računi, zaloge, delovni nalogi, varna lokalna hramba in omejitve funkcij |
| 16 | Sinhronizacija in avtomatizacija | WEB/Windows/Mobile konflikti, idempotenca, obnovljiva opravila, OCR/AI predlogi in človeška kontrola |
| 17 | Master, licence in RapidUpdate | MFA platformne identitete, nadzor izdaj, podjetij, licenc, podpore, stroškov, backup/rollback brez privzetega dostopa do poslovnih podatkov |
| 18 | Academy in uvajanje | Pisna/video pomoč iz potrjenih zaslonov, začetni uvoz, namestitvena navodila, podpora |
| 19 | Celoviti sprejemni QA in RC | Neodvisni računovodski primeri, varnostna revizija, tenant/MFA, šifriranje, obnova, zmogljivost in platformni end-to-end preizkusi |
| 20 | Prva celovita izdaja 1.0 in GO/NO-GO | Preverjena izolacija, zakonitost RS/EU, potrjeni davčni formati, podpisani artefakti, obnovitvena točka, komercialni pogoji, izrecna odobritev produkcije |

Pogoj za ožji spletni pilot: paketi 1–4, 8–12 v primernem obsegu in ciljni varnostni/računovodski sprejem; ostane sintetičen, ne nadomesti 1.0. Prva celovita testna izdaja: integrirani paketi 1–18 in sprejemni RC; tržni GO ločen. Napredne kampanje in specializirane panoge lahko po 1.0, ne pa obvezni sklopi iz matrike. P7 ne predpostavlja izbire zunanjega ponudnika ali stroškov brez odobritve. Dejanska oddaja FURS, obdelava resničnih podatkov, javna prijava in gostovane migracije ostajajo blokirane do ustreznega dovoljenja in dokazov. Laškoteka, STNG in laskot48 nedotaknjeni.

## Način pospešitve
Po CI R3.4R združiti zaključne e-računske in davčne kontrole s pripravo poročil, če uradni viri niso dostopni, preiti na paket 2 in ne ustaviti razvoja. Preiti od novih samostojnih QA jeder k integriranim vertikalnim poslovnim procesom, skupaj s uporabniškim vmesnikom in trajnostjo podatkov v preverjenem okolju. Selektivni testi novih/spremenjenih funkcij in prizadetih kritičnih odvisnosti; veljavnih dokazov ne ponavljamo brez razloga. Varnostnih kontrol ne izklapljamo. Pri vsakem paketu poročati o dejanskem dokazu in ročnem posegu; oceno ponovno pregledati po vsakem večjem mejniku. Za sedanji razvoj ročni poseg ni potreben. Za produkcijsko odobritev in morebitne zunanje račune/stroške bo potreben.
