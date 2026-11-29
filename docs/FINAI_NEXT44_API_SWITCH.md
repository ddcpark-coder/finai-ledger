# NEXT44: prvi povrnljiv preklop API-ja

`ops/finai-next44-activate-api.py` je omejen na prvi preklop preverjene izdaje
`bc2777637e8a44bcf2cac51bb670127ac4df36e4` na namenskem računu `einteg86`.
Zahteva ime že izdelanega zasebnega posnetka baze in njegov SHA256. Gesel ne
sprejema in jih ne izpisuje; obstoječi `.env` in `APP_KEY` ostaneta nedotaknjena.

Pred pisanjem znova preveri identiteto, dejanske poti in pravice, arhiv in
manifest, vsako datoteko razpakirane izdaje, DB principal in 122 tabel ter
celovitost zasebnega posnetka. Po prej opaženem zasebnem zagonu sta v izdaji
nastala `bootstrap/cache/packages.php` in `services.php`: skript ju prepozna kot
edini dovoljeni dodatni runtime datoteki in ju novi javni vhod ne uporablja.
Nov predpomnilnik in `storage` se ustvarita v zasebnih mapah zunaj izdaje in
javnega spletnega korena.

Obstoječi `.htaccess` se pred preklopom ohrani v zasebni obnovitveni mapi.
Obstoječe nastavitve PHP, `.well-known` in document root ostanejo na mestu;
usmerjanje zahtev se doda z atomarno zamenjavo samo `.htaccess`. Javna vstopna
datoteka uporablja zasebno aplikacijo in varovan zasebni kazalec izdaje.
Oznaka `/finai-api-build.json` je ustvarjena iz preverjene izdaje. Skript ob
nepričakovanem stanju zavrne poseg, pri neuspešnem HTTPS ali varnostnem preizkusu
pa poskuša povrniti prejšnje javno stanje. Če so se datoteke medtem neodvisno
spremenile, jih ne prepiše in javi `FINAI_API_ROLLBACK=NO_GO`.

Preverjajo se `/up`, točen marker, DB readiness, anonimna zavrnitev `/api/me`,
izbrane zasebne poti ter preusmeritev HTTP na HTTPS. Prijava in sintetični
poslovni API-ji ostanejo izklopljeni do ločenega varnostnega QA. Uspešen preklop
ne pomeni opravljenega QA za delo z resničnimi podatki. Migracije, pravice baze,
SSH, DNS in druge domene s tem skriptom niso spremenjeni.

To ni prihodnji samodejni Laravel SSH prehod. Obstoječega statičnega prehoda
ne razširjaj; poznejša avtomatizacija zahteva lasten pregled, varovan ključ,
nespremenljive izdaje in preizkušen rollback.
