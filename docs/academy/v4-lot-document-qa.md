# FINAI.B07.LOT.DOCUMENT – sledljivost nabave in dobave
Status: DRAFT R86.1; CI novega kandidata še ni potrjen.
Predpogoji: izolirana sintetična baza, sledljivi artikel brez začetnih nepovezanih premikov, potrjen izvorni enovrstični dokument, pravice inventory.read/write ter procurement.read/orders.read. Trenutno le neposredni način za ustrezni skladiščni dokument.
1. Sprosti testno nabavno naročilo. Pripravi executeDocument s pravilnim LOT/serijsko oznako in lokacijo.
2. Preveri količino iz dokumenta in snapshot, potrdi apply. Ponovitev se zavrne.
3. Sprosti testno dobavnico in pripravi izdajo istega LOT-a. Preveri količino, potrdi.
4. V review preveri izvorne dokumente in količine. Primer 10 prevzetih, 4 izdanih, pričakovanih 6 na zalogi.
5. Preveri ponovno odprtje zasebne SQLite testne datoteke in zavrnitev spremenjenega izvornega dokumenta.
Spremenjena odobritvena politika zahteva ponovno veljavno izvorno dokazilo; ne spreminjaj različice politike za obhod. Ne uporabljaj hkrati drugega načina prevzema istega dokumenta. Vrednotenje, več LOT-ov na vrstico, odobritveni sledljivi prevzemi in MRP-managed dokumenti ostajajo odprti. Navodilo za UI in video po dejanski integraciji.
