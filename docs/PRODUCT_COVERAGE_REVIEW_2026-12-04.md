# FinAI – pregled funkcionalne pokritosti (4. 12. 2026)

## Metoda
Pregled MASTER_PLAN.md, FINAI_PRODUCT_DELIVERY_PLAN.md in DEVELOPMENT_STATUS.md (dokazi do #274, kandidat #275), primerjava uradnih opisov izdelkov. Ocena funkcionalne pokritosti načrta, ne certifikat ali test konkurenčnih aplikacij. DEMO/QA ni produkcijska funkcionalnost. Noben delež dokončanosti ni izračunan iz števila PR ali tabel.

## Referenčni ponudniki
- Minimax: dvostavno knjigovodstvo, plače, osnovna sredstva, plačilni promet in enostavna proizvodnja. https://www.minimax.si/sl-si/funkcionalnosti ; https://help.minimax.si/help/knjigovodstvo
- PANTHEON: finance, blago, kadri in plače, proizvodnja, delovni nalogi, terminiranje, analitika. https://www.datalab.si/primerjava-funkcionalnosti/ ; https://www.datalab.si/pantheon/manufacture/
- Saop: povezani računovodstvo, kadri, prodaja, nabava, proizvodnja; serije/LOT in kakovost. https://www.saop.si/sl-si/funkcionalnosti ; https://www.saop.si/sl-si/proizvodnja
- Vasco: glavno knjigovodstvo, osnovna sredstva, plače, kadrovanje, potni nalogi. https://www.vasco.si/produkti/ ; https://www.vasco.si/produkti/kadrovski-podsistem/
- Odoo: CRM, prodaja, računovodstvo, zaloge, proizvodnja, projekti, podpora, marketing in e-trgovina. https://www.odoo.com/page/all-apps
- FURS uradne e-storitve za davčne povezave: https://www.fu.gov.si/e_storitve/ ; aktualne pravne specifikacije je treba preveriti ob implementaciji in pred GO.

## Matrika obveznih poslovnih sklopov
| Področje | Dokaz / vrzel | Zahteva in dokaz sprejema |
|---|---|---|
| Računovodstvo | Sintetično jedro, predogled in omejeni testni postopki | Kontni načrt, temeljnice, dnevnik, kartice, bruto bilanca, bilanca stanja, IPI, saldakonti, odprte postavke, zapiranje in prenos leta, poslovni datumi, storno/popravki, začetna stanja, stroškovna mesta/nosilci, tečajne razlike, razmejitve, uskladitev; neodvisni računovodski primeri |
| Prodaja, nabava, dokumenti | Sintetična veriga, ne polna produkcija | Ponudba/predračun, naročilo, dobava, račun, avans, dobropis, vračilo, terjatve/opomini, ponavljajoči računi, priloge, DMS, odobritev ali neposredno, dobavitelji in obveznosti; celotna sled in idempotenca |
| CRM | Demo pipeline in partnerji; premalo razčlenjen | Potencialne stranke, kontakti, podjetja, priložnosti, faze, aktivnosti, opomniki, koledar, zgodovina komunikacije, segmentacija, napoved prodaje, konverzije, dvojniki/združevanje, vloge, povezave ponudb/računov/plačil, GDPR pravice; več uporabnikov in trajni zapisi |
| Plače in kadri | Ni dokaza celovitega modula v pregledanem načrtu | Kadrovska evidenca, pogodbe, delovni čas, dopusti/odsotnosti, nadure, bruto/neto, prispevki, povračila, drugi dohodki, REK-O, plačilne liste/SEPA, knjiženje; verzionirani predpisi, kontrolni obračuni in stroga ločitev pravic. Opcijsko integracija zunanjega ponudnika, dokler lastni obračun ni potrjen |
| Osnovna sredstva | Ni dokaza celovitega modula | Register, pridobitev, aktivacija, amortizacija po obdobjih, dograditve, premiki, izločitev, inventura, knjigovodska/davčna vrednost; uskladitev z glavno knjigo |
| Potni nalogi in stroški | Ni eksplicitnega celovitega sklopa | Potni nalogi, kilometrina/dnevnice, predujmi, povračila, priloge, obračun/odobritev, knjiženje, povezava s plačami |
| Banke/blagajna/davki | Predvideno R3.4, delni demo | Izpiski, SEPA, ujemanje in razdelitev plačil, blagajna in fiskalizacija, DDV-O in evidence DDV, RP-O/OSS/Intrastat kjer relevantno, eSLOG/UJP/PEPPOL, eDavki, AJPES letna poročila in DDD/DDPO; preveriti aktualne obveznosti in formate pred izvedbo |
| Zaloge in proizvodnja | Obsežni sintetični testi, koledar demo | Več skladišč, inventura, vračila, rezervacije, FIFO/tehtano povprečje po potrjeni politiki, serije/LOT/rok, večnivojske kosovnice, MRP, kakovost, kooperanti, sledljivost, WIP in odstopanja, uskladitev količin/vrednosti s knjižbami |
| Poslovna analitika | Sintetični KPI | Poročila po podjetju/obdobju/projektu, likvidnost, denarni tok, marže, proračuni, izvoz, drill-down do dokumenta; brez seštevanja neprimerljivih enot |
| Dodatni CRM/ERP | Delno načrtovano | Podpora/reklamacije/RMA, servisne pogodbe, portal kupcev, kampanje s privolitvami, e-trgovina, POS, API/webhook, uvoz/izvoz. Napredne kampanje in specializirane panoge lahko po 1.0; ne obljubljati pred dokazom |
| Platforma | Ločene testne komponente | Več podjetij/poslovnih enot, računovodski servis, RBAC/MFA, revizija, šifriranje, varnostna obnova, GDPR, onboarding/migracija začetnih stanj, podpisani Windows offline, mobile, sinhronizacija, uporabniška pomoč in podpora |

## Prioritete
P0: popravek varnostnih odvisnosti, računovodska pravilnost, dokončanje R3.3, povezani trajni CRM/prodaja/nabava in obveznosti davčnega okolja. P1: osnovna sredstva, potni nalogi, kadri/plače (lastni obračun ali certificirana integracija z dokazom), uvoz začetnih stanj, izpisi za računovodske servise. P2: naprednejši CRM, kakovost/servis, povezave s trgovinami in POS; jedro CRM ostaja P0. Vzporedno R3.5 in R3.6. Za vsako fazo dokaz WEB/API, Windows offline ali eksplicitna meja ter mobilni obseg; ne šteje se prikaza demo UI kot integracija.

Ocena nadaljnjih velikih paketov je orientacijska: zaradi novih P1 zahtev in integracij približno 20–30 večjih sklopov, z odvisnostjo od računovodskega, pravnega in varnostnega QA, ne garancija števila NN. Za ožji sintetični spletni pilot najprej skleniti R3.3, integrirano računovodsko/CRM jedro in testne R3.4 povezave; produkcijski GO je ločen. Razširitev načrta ne odobri resničnih podatkov, javne prijave ali novih strežniških migracij. Laškoteka, STNG in laskot48 nedotaknjeni.
