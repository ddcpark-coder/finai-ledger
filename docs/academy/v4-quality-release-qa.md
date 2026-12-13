# FINAI.B08.QUALITY.RELEASE – kontrola kakovosti in kooperant
Status: QA-VERIFIED R84 (#359, CI 49163416331/49163416334 PASS).
Predpogoji: testni rezerviran delovni nalog brez izvedenih faz, neodvisni potrjevalec projects.approve/inventory.read, izvajalec projects.write/inventory.read/write; pri kooperantu aktivni sintetični partner.
1. Neodvisni potrjevalec pripravi in shrani politiko kakovosti qaConfigureProductionQuality; po želji partner in ponujena cena na kos.
2. Izvedi faze delovnega naloga z odloženim skladiščnim prevzemom. Neposredni zaključek brez kontrole je blokiran.
3. Pri kooperantu evidentiraj predajo in vrnitev celotne serije (qaProductionQualityEvent).
4. Neodvisni pregledovalec evidentira sprejete kose; če vsi niso sprejeti, ostane prevzem blokiran. Po uspešnem ponovnem pregledu je dovoljen prevzem.
5. Prevzem qaProductionOutputReceipt veže na snapshot pregleda. Kontrolni primer: 2 kosa, predvidena zunanja storitev 7 EUR, sprejet 1 kos – blokada; sprejeta 2 – dovoljen prevzem.
Ne gre za dejanski transport, nabavno naročilo, knjiženje zunanjih stroškov ali delno sprostitev kakovosti. WEB/Windows/Mobile UI in video nista potrjena.
