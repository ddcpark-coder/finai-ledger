# R3.3D5C – trajni testni proizvodni koledar

Lokalni/testni SQLite, obe obstoječi QA zastavici. qaCapacityCalendar preview in save zahtevata projects.write in inventory.read; qaReadCapacityCalendar zahteva projects.read in inventory.read. En aktualen koledar na podjetje, do 100 različic in 31 dni na različico. Vsaka operacija se navezuje na obstoječi sintetični proizvodni nalog istega podjetja v stanju production_planned ali production_reserved, s trenutno veljavno politiko in kosovnico. Stroj in delovni center sta sintetični oznaki, ne samostojni šifrant.

Preview vrne natančen posnetek in projekcijo. Save zahteva isti vhod, prejšnji posnetek (null pri prvi različici) in novi posnetek. Sprememba različice ali stanja naloga zavrne zastarelo potrditev. Prejšnja različica ostane arhivirana. Ponovitev zadnjega enakega shranjevanja istega uporabnika ne ustvari nove različice. Branje po številki omogoča pregled zgodovine. Vsak shranjen koledar je zgodovinska projekcija; spremembe nalogov po shranjevanju se ne odražajo samodejno. Za osvežitev je potreben nov preview in save.

Koledar ne rezervira dejanskih kapacitet in nima pravnega ali računovodskega učinka. Brez novih migracij, javnih poti, UI, avtomatske optimizacije ali operaterskega posega. Delni prevzem končnih izdelkov ostaja ločena naloga.
