# R3.3D1 — kosovnice in načrt proizvodnje

Izključno lokalni/testni SQLite QA z obema obstoječima skladiščnima zastavicama in namenskima QA tabelama. Brez javnega vmesnika ali realnih podatkov. Pisec potrebuje projects.write in inventory.read; odobritelj projects.approve (sintetična pravica) in inventory.read.

qaDefineBom ustvari nespremenljivo različico enonivojske kosovnice za namenski končni artikel SYN-STOCK, z največ 40 različnimi materialnimi artikli v enoti SYN-KOS. perUnit je količina na končni kos v skali 10000 (20000 pomeni dva kosa). Različice se dodajajo zaporedno; stara se ne prepiše. Kosovnica ne more neposredno vsebovati lastnega izdelka. Večnivojska razgradnja in kontrola posrednih ciklov nista vključeni.

qaProductionOrder sprejme izdelek, trenutno različico kosovnice, celo število končnih kosov, ciljno lokacijo in seznam skladiščnih lokacij komponent. Strošek dela in režije se vnese v centih za celoten nalog. Izračun preview prikaže potrebne, proste in manjkajoče količine v skali 10000 ter sorazmerni materialni strošek iz natančne QA vrednosti. Rezerviran material ni prost. Če kateri material manjka, je skupna kalkulacija nedoločena in odobritev oziroma potrditev načrta ni dovoljena. Vrednosti so v skali 100000000.

Dejanja review, approve in plan upoštevajo politiko production_order. Posnetek SHA-256 veže točno različico kosovnice, lokacije, verzije zalog, stroške in politiko. Sprememba katerega koli od teh podatkov zavrne staro odobritev. Potrjeni načrt se shrani kot production_planned, ne kot obstoječi projektni work_order. Nova kosovnica zahteva nov posnetek in pri stari čakajoči odobritvi novo referenco.

Primer: za 4 izdelke potrebujemo 8 enot materiala A po 12,50 EUR in 2 enoti B po 8 EUR. Material 116 EUR, delo 20 EUR, režija 10 EUR, načrtovani strošek 146 EUR oziroma 36,50 EUR na izdelek.

Načrt ne rezervira materiala, ne garantira razpoložljivosti po potrditvi in ne porablja zaloge. Več načrtov lahko zahteva isto zalogo. Izvedba proizvodnje, rezervacija za proizvodnjo, dejanski stroški, prevzem končnih izdelkov, povezava s projektnimi delovnimi nalogi, večnivojski MRP, UI in računovodski QA ostajajo naslednje naloge. Ni novih strežniških migracij. Ročni poseg ni potreben.
