# NEXT44: zasebna obnovitvena točka baze

## Ugotovitev pred prvo aktivacijo API-ja

Na namenskem računu `einteg86` je bil 29. 11. 2026 v R1Soft prebran zadnji
razpoložljivi posnetek z dne **28. 11. 2026 ob 22:00 CET**. Ob bralnem pregledu
je imel ta posnetek 10 tabel FinAI; trenutna namenska baza ima 122 tabel in 26
izvedenih migracij. Zgolj obstoj stare kopije zato ne pomeni, da vsebuje novejšo
poslovno shemo. Pri tem ni bila izvedena nobena obnova in ni bil spreminjan API.

## Dodatni posnetek

`ops/finai-next44-db-snapshot.py` je namenjen samo za preverjeno začetno izdajo
`bc2777637e8a44bcf2cac51bb670127ac4df36e4` in obstoječi namenski račun.
Pred pisanjem preveri OS identiteto, izolacijo, dejanske poti in dovoljenja,
SHA256 arhiva in manifesta, zasebno konfiguracijo, DB identiteto ter pričakovano
shemo. V namenskem zasebnem `finai-laravel-private/next44-recovery/` ustvari
nove datoteke SQL in JSON z dovoljenji 600. Geslo posreduje klientu izključno
prek začasne datoteke v pomnilniku; ne izpisuje skrivnosti in ne spreminja `.env`.

Skript izrecno zavrne shemo, ki pri pregledu vsebuje poglede, sprožilce,
procedure, dogodke ali tabele, ki niso InnoDB. Posnetek je namenjen shemam in
vrsticam pregledanih tabel, ne nevidnim objektom ali drugim podatkovnim bazam.
Po izvozu preveri seznam vseh tabel in SHA256. V primeru napake odstranjuje samo
svoje na novo ustvarjene datoteke. Nedokončan posnetek brez spremljajočega JSON
manifesta ni veljavna obnovitvena točka.

Datoteko SQL je dovoljeno obnoviti samo v **prazno, ločeno in preverjeno FinAI
bazo**. V skriptu ni `migrate:fresh`, ne izvaja migracij, ne spreminja pravic
in ne objavi API-ja. V GitHub CI se ločeno preizkusita izvoz in obnova zgolj
v začasno sintetično bazo. Uspešna CI obnova ne dokazuje obnovitve dejanskega
posnetka na gostovanju, prav tako ustvarjen posnetek sam po sebi ne potrjuje
pripravljenosti za javni računovodski promet.
