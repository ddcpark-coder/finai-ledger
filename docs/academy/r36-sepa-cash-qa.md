# Paket 04/20 – SEPA kontrolni paket in blagajna (QA)

## SEPA
SyntheticSepaBatch uporablja svež avtoriziran SyntheticLiquidityControl in obstoječi izolirani testni režim, brez nove podatkovne strukture. Samo pozitivne, v celoti pokrite že zapadle obveznosti iz izbranega bančnega konta in določene rezerve; izloči blokirane predloge, ohrani enolično referenco postavke in partnerja. Preveri število in kontrolno vsoto v centih. Izvoz zahteva svež hash in neprazen paket. XML generira DOM, uporablja namenske sintetične žetone namesto IBAN, namespace urn:finai:qa:sepa-control:1 in koren NOT_FOR_SUBMISSION. Nobene povezave z banko, rezervacije, zapisa v payment_batches ali dejanskega plačila. Obstoječi SepaPaymentExporter je še vedno vmesnik, ne produkcijski generator.

Aktualne javne smernice EPC, pregledane 8. 12. 2026:
- https://www.europeanpaymentscouncil.eu/document-library/implementation-guidelines/sepa-credit-transfer-customer-psp-implementation-1
- https://www.europeanpaymentscouncil.eu/what-we-do/epc-payment-schemes/sepa-credit-transfer-sct/sepa-credit-transfer-rulebook-and
- https://www.europeanpaymentscouncil.eu/news-insights/news/important-update-about-2025-epc-payment-scheme-rulebooks
- https://www.zbs-giz.si/sepa/
EPC 2025 SCT smernice temeljijo na ISO 20022 izdaji 2019; od 15. 11. 2026 nestrukturiran naslov ni dovoljen. Oznaka pain.001.001.09 je referenca ciljnega profila, ne trditev o validaciji. Pred uradnim izvozom pridobiti aktualno XSD, poslovne omejitve EPC in izbrane banke, pravila naslovov in identifikatorjev ter potrditi odobritveni postopek. QA XML namenoma ni uradni uvozni dokument.

## Blagajna
SyntheticCashRegister bere knjižene temeljnice iz avtoriziranih SyntheticLedgerReports, ki zdaj pozna sintetični konto gotovine kot sredstvo. Prvo leto, brez znane prenesene otvoritve, brez osnutkov do preseka. Natanko ena gotovinska in ena nasprotna vrstica, dovoljen konto banke/kapitala/prihodka/odhodka, namenski enolični sklic SYN-CASH-IN/OUT-n, brez saldakontov in davčnih/analitičnih dimenzij. Knjiženi nestornirani prejemki in izdatki z datumom, zneskom, temeljnico in tekočim stanjem. Negativno tekoče stanje se zavrne. Usklajevanje začetnega salda, prometa in končnega salda s knjigo. Deklarirani popis po podprtih apoenih od 1 centa do 200 EUR (500 EUR ni v tem QA podnaboru), razlika popis minus knjiga in kontrolni hash. Ne potrjuje fizičnega štetja, ne izdaja blagajniških ali davčno potrjenih računov, ne knjiži razlik ali stornov.

## Ciljni testi
SEPA: preostala obveznost 30 EUR, knjiženo 100 EUR, rezerva 70 EUR dopušča paket, 80 EUR ga blokira. Test neizvozljivega praznega paketa, napačnega/starega hasha, pravic, poškodovane alokacije in kontrolnih vsot XML. Blagajna: začetno 200 EUR + 75 EUR - 30 EUR = 245 EUR; popis 245 EUR se ujema, popis 244 EUR pokaže manko 1 EUR. Test neveljavnih apoenov in smeri sklica. CI pred združitvijo. Brez novih strežniških migracij, realnih podatkov, dejanske oddaje ali sprememb drugih projektov. Spletni prikaz novih kontrol še ni povezan. Naslednji sklop: integrirani demo bančnega UI in blagajne, nato osnovna sredstva (paket 05). Uradni SEPA, trajni odobritveni workflow in fiskalizacija ostajajo odprti.
