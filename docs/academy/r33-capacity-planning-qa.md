# R3.3D4A — načrtovanje proizvodnih kapacitet (izračunsko jedro)

CapacitySchedule::project je čisto izračunsko jedro za sintetični enodnevni razpored. Stroji SYN-M in delovna mesta SYN-WC imajo po eno izmeno na dan, opredeljeno z začetkom in koncem v minutah UTC. Operacija SYN-OP zahteva sklic SYN-VAL-WO, stroj, delovno mesto ter začetno in končno minuto. Prekrivanje istega stroja, delovnega mesta ali istega naloga ter operacija zunaj izmene se zavrnejo. Sosednji časovni intervali so dovoljeni.

Rezultat prikazuje razvrščene operacije, kapaciteto, zasedene in proste minute, izkoriščenost v bazičnih točkah ter proste intervale po virih. Primer: izmena 480 minut, dve operaciji po 120 minut, zasedenost 50 %, 240 prostih minut. Omejitve: 100 strojev, 100 delovnih mest, 200 operacij na dan. Podatki se ne shranjujejo, ne rezervirajo kapacitet in ne potrjujejo obstoja nalogov v bazi. Ni samodejnega razporejanja, večizmenske ali večdnevne optimizacije, lokalnega koledarja, API-ja ali UI-ja.

Varnostna odvisnost: po novem opozorilu Composer audit (CVE-2026-142611) mora biti Laravel najmanj 13.43.0; prevzet je natančen pregledan lock iz PR #266. Ne združuj pred potrditvijo varnostnega popravka in CI. Namenska testa preverjata zasedenost, proste intervale, prekrivanje, meje izmene in neveljavne datume. Brez strežniških migracij ali potrebnega ročnega posega.
