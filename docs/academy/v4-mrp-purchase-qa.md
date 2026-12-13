# FINAI.B08.MRP.PURCHASE – od primanjkljaja do nabave
Status: QA-VERIFIED R85 (#360, CI 49163916299/49163916309 PASS). To je opis preverjenega sintetičnega procesa v zaledju, ne navodilo za še neobstoječ uporabniški zaslon.
Predpogoji: testno podjetje, artikli in kosovnica, zaloga, prednostni dobavitelj z neto ceno in dobavnim rokom, pravice projects.read, inventory.read, procurement.read/write; za prevzem inventory.write in morebitna odobritev.
1. V MRP pripravi več planiranih delovnih nalogov s količinami in roki. QA metoda qaMaterialRequirements. Preveri razpoložljivost in primanjkljaj na lokaciji.
2. Pripravi predlog nabave qaMrpPurchaseProposal; preveri dobavitelja, količino, neto ceno, datum in izrecno podano davčno stopnjo.
3. Potrdi natančen snapshot in ustvari osnutek createMrpPurchaseDraft. Preveri odobritveno politiko in sprosti dokument po obstoječem postopku.
4. Izvedi testni prevzem qaDocumentBatch z izvorno vezano lokacijo in artiklom.
5. Ponovno izračunaj MRP. Kontrolni primer: potreba 16, zaloga 10, prevzem 6, neto 75 EUR, primanjkljaj 0.
Če se predlog spremeni, ponovno pripravi predlog. Podvojena pretvorba, napačna lokacija in nezadostne pravice se zavrnejo. Enonivojska kosovnica, ena lokacija, celoštevilska količina; brez dejanskega pošiljanja, avtomatske davčne določitve ali realnih podatkov. WEB/Windows/Mobile UI in video: še nista potrjena.
