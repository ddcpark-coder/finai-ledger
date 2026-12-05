# R3.4F – korekcija bančne povezave

## Namen
`revokeBankPaymentLink` prekliče napačno povezavo med sintetično bančno transakcijo in že knjiženim sintetičnim plačilom. Ne stornira temeljnice, ne spreminja odprte postavke in ne izvaja bančnega plačila. Isti kanonični model, local/testing, SQLite :memory:, obe privzeto izključeni zastavici, ledger.post, bank.read, bank.reconcile, tenant in MFA. Testna shema povezav zdaj omogoča več zgodovinskih zapisov; dodatna testna tabela qa_bank_link_revocations ohranja en nespremenljiv preklic na povezavo. Največ 20 povezav v zgodovini posamezne transakcije ali plačila. Največ ena aktivna povezava na vsaki strani se preveri v transakciji storitve v izolirani SQLite bazi; to še ni produkcijski večuporabniški mehanizem.

## Postopek
1. Preveri `bankPaymentLinkHistory`: aktivni posnetek in zgodovinski dogodki.
2. Če obstaja aktivna razporeditev, jo najprej razveljavi z obstoječim `reverseAllocation` v odprtem obdobju. Preklic bančne povezave ob aktivni razporeditvi ni dovoljen.
3. `revokeBankPaymentLink(..., SYN-BREV-…, effectiveDate, yearId, periodId, 'preview')` pripravi SHA256, vezan na povezavo, oba vira, zgodovino obeh strani in razporeditev, uporabnika, datum in obdobje. `apply` zahteva isti posnetek. Zaprto obdobje, časovni konflikt ali zastarel posnetek se zavrne. Ponovitev enake zahteve vrne zgodovinski dokaz in ne prekliče nove povezave.
4. `linkBankPayment` za ponovno povezavo uporabi izrecni datum, leto in obdobje. Datum ne sme biti pred zadnjo povezavo/preklicem na nobeni strani; veljaven nov SHA256 vključuje zgodovino. Stari posnetek ne aktivira stare povezave. Preverijo se obstoječi znesek, konto, partner, datum plačilne knjižbe in smer. Prvi, nekorigirani klic ostane združljiv s prejšnjim API.

## Pregled
`bankStatementOverview` ponovno pokaže nepovezano transakcijo po preklicu. Pri `asOf` se zavrne datum pred relevantnim dogodkom povezave; ne gre za zgodovinsko rekonstrukcijo. Prejšnja potrditev predloga je zgodovinska tudi po preklicu povezave. Povezava in razporeditev sta še vedno ločena sintetična postopka; neposredni settlement QA ostaja samostojen.

## Ciljni QA
Aktivna razporeditev 60 EUR blokira preklic; po razveljavitvi se terjatev vrne na 100 EUR. Zavrnitev napačnega SHA in zaprtega obdobja, izvirni zapis ostane, idempotenten preklic, ponovna povezava plačila s tretjo uvoženo transakcijo po novem posnetku ter zavrnitev starega datuma. Preverjanje nespremenljivosti temeljnic in ločenih revizijskih zapisov. CI pred združitvijo. Brez novih gostovanih migracij, realnih podatkov, dejanskega knjiženja, javnega API/UI ali avtomatskega storniranja. Naslednji sklop: računovodski predlogi in DDV, ob ohranitvi zapore produkcijskega knjiženja.
