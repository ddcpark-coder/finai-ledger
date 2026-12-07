# R3.4G – avtomatizirani računovodski predlogi za bančne transakcije (QA)

## Obseg
`proposeBankJournal(company, actor, account, reference, asOf, year, period, preview|confirm, expected?)` uporablja isto kanonično evidenco uvoženih bančnih transakcij. Samo local/testing SQLite :memory:, obe privzeto izključeni zastavici, ledger.post, bank.read ter bank.reconcile pri potrditvi, tenant/MFA. Zahteva predhodno potrjen in še aktualen predlog odprte postavke; brez zgodovine bančne povezave, veljaven konto, partner, sklic, smer, EUR in zadosten trenutni preostanek. Izvorni datum transakcije mora biti znotraj izbranega odprtega poslovnega obdobja. Uporablja obstoječa sintetična konta iz preverjenih virov, ne predpostavljenega uradnega slovenskega kontnega načrta.

## Dvostavno knjiženje – predlog, ne knjižba
Priliv: debet bančnega konta, kredit konta terjatev. Odliv: debet konta obveznosti, kredit bančnega konta. Dve uravnoteženi vrstici, celoštevilski centi, partner in izvorna odprta postavka. Posnetek veže podjetje/uporabnika, transakcijo, predhodno potrditev, izvorno postavko in zgodovino, poslovni datum, leto, obdobje ter predlagani kontni vrstici. Projekcija preostanka je na trenutno stanje pregledanih QA razporeditev, ne zgodovinski saldakonto. `postingAllowed=false`, `posted=false`, `reserved=false` vedno.

## Konzervativna kontrola možnega dvojnika
Če že obstaja katerakoli temeljnica istega podjetja z identičnim dokumentnim sklicem ali vrstica na istem bančnem kontu, datumu, smeri in znesku, novega predloga ni. Pregled omejen na 200 vrstic; presežena meja blokira predlog. Zajema osnutke in knjižene temeljnice, tudi zgodovinske zapise. Pri legitimnih enakih zneskih lahko nastane lažno pozitivna blokada. Kontrola ni dokaz izključitve vseh dvojnikov (npr. drug datum ali zbirna temeljnica). Brez avtomatske odprave dvoumnosti.

## Potrditev
Ponovni izračun in ujemanje SHA256, nespremenljiv zapis v `qa_bank_journal_proposals` (ena potrditev na transakcijo) ter revizijski dogodek. Ne ustvarja niti osnutka temeljnice v glavni knjigi niti razporeditve plačila. Potrditev ni rezervacija. Ponovitev vrne zgodovinski dokaz; `preview` prikaže aktualnost. Zaprto obdobje, sprememba izvora ali nova možna podvojena temeljnica spremeni predhodno potrditev v zgodovinsko. Popravki/revizije potrditev še niso podprti. Podatki ne zapustijo sintetičnega QA.

## Ciljni testi
Priliv 35 EUR (debet banka/kredit terjatve), odliv 20 EUR (debet obveznosti/kredit banka), ravnotežje in izvorni konti, preverjanje pravic in podjetij, napačno obdobje, zastarel SHA, sprememba zapadlosti, že knjiženo plačilo, obstoječi osnutek z istim dokumentnim sklicem, zaprtje obdobja, ponovitev, nastanek kasnejše možne podvojene knjižbe. Finančne tabele in nerazporejeni zneski ostanejo nespremenjeni zaradi predloga. Nova testna migracija izključno pod tests/fixtures/settlement-migrations. Brez gostovane migracije, dejanskih podatkov, javnega API/UI, davčne politike ali avtomatske knjižbe. CI pred združitvijo. Naslednji sklop: računovodski davčni pregled in DDV, ob preverjanju trenutno veljavnih zahtev pred implementacijo realnih formatov.
