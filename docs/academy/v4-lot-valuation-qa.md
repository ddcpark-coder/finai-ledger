# FINAI.B07.LOT.VALUE – količinska in vrednostna sledljivost
Status: DRAFT R87. Platforma: izolirani Laravel QA, samostojni Windows kontrolni primer; uporabniški zaslon še ni potrjen.
Predpogoji: FINAI.B07.LOT.DOCUMENT, inventory.read/write, procurement.read, orders.read, celotna cenovno dokazljiva LOT zgodovina. Metoda: tehtano povprečje po LOT-u in lokaciji (predlog za ta omejeni QA obseg, ne potrjena računovodska politika podjetja).
1. Prevzemi 10 kosov po 12,50 EUR neto iz sproščenega nabavnega dokumenta. Vrednost 125 EUR.
2. Izdaj 4 kose po izvorni nabavni vrednosti; zmanjšanje 50 EUR, ne prodajna cena.
3. Prenesi 2 kosa na drugo lokacijo; skupna vrednost ostane 75 EUR.
4. Na prvi lokaciji zabeleži manjko 1 kosa; zmanjšanje 12,50 EUR.
5. Preveri 3 + 2 kosa in 62,50 EUR preostale vrednosti. Ponovno odpri zasebno testno SQLite datoteko in primerjaj dokazila.
6. Windows QA: ista datoteka primera, lokalna šifrirana knjiga, trije sintetični uravnoteženi zapisi; ponovni zagon mora ohraniti neto 62,50 EUR na QA kontu. To ni avtomatski prenos strežniških temeljnic ali lokalni skladiščni engine.
Napake: necenjen prevzem ali pozitivna inventurna razlika se pri popolni cenovni zgodovini zavrne; nepopolna zgodovina ni označena kot vrednostno potrjena. Več LOT-ov na dokument, rezervacije, odobritev, dejanska finančna knjižba/GL povezava, uradno vrednotenje, Mobile UI ter video še odprti. CI čaka.
