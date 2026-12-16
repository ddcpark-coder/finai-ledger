# FinAI – MASTER PLAN 4.0 (potrjen)
Datum potrditve: 13. 12. 2026. Uporabnik: »izvedi vse predlagano. delaj po predvidenih fazah.«
Nadaljuje MASTER PLAN 3.0 in ohranja vse obvezne zahteve, ne ustvarja novega projekta. Velja izključno za FinAI / e-integrator.si. Ne dovoljuje javne produkcije, obdelave resničnih podatkov, gostovanih migracij, sprememb DNS/SSH/skupnega cPanel, stroškov ali posegov v Laškoteko/STNG.
## Referenčno stanje
R85 #360 sprejet, main dc15508e19767d36d94dbd0b79eddcc92eb6d6b7, CI 2/2 PASS; zasebni API 49164377921 PASS. R86 #361 prvotni head fad3a8abad6f6ce6250a7ee22d589ba7028551ff: artifact PASS, foundation 49164571772: 180 PASS/1 FAIL. Vzrok: različica politike sproščenega dokumenta se mora ujemati z aktualno; test je po preverjanju zavrnitve spremenil verzijo na 3 namesto povrnil originalno 1. Popravek uporablja savepoint in nespremenjene varnostne kontrole. R86.1 head a836ba5cc218bd3bd3936263453f1eadecea5cec: 2/2 CI PASS (49166517894, 49166517997); foundation 181/181, 3867 assertions. Združen main 2a45c2b8d1b72b417534be660e7e5a8e593a55a4. Zasebni deploy 49166982493: build/smoke in varovani stage/promotion PASS. Formalno 8/20 paketov; P09 3/5. To ni delež kode.
## Modularna zasnova
30 ciljnih modulnih skupin: 12 S sistemskih, 12 B poslovnih, 6 D izbirnih dodatkov. Normativni katalog za načrtovanje: [FINAI_MODULE_CATALOG_V4.json](FINAI_MODULE_CATALOG_V4.json). Ni runtime entitlement konfiguracija; trenutni backend/config/modules.php in frontend registri še niso migrirani. Podjetje aktivira potrebne poslovne/dodatne module; sistemska jedra se ne izključujejo; Sync ni obvezno omrežno dejanje v samostojni offline namestitvi, Master je ločena platformna storitev. Aktivacija ne podeli pravic, izklop ne izbriše podatkov. Poslovna pravila, revizija, obveznosti in zakonske odvisnosti veljajo tudi pri izbirnih modulih.
## Faze in dokaz sprejema
| Faza | Paketi | Izvedba | Gate |
|---|---|---|---|
| 0 | Stabilizacija | R86, popis dejanskih modulov in dokazov, register odvisnosti in Academy | exact-head CI PASS; potrditev matrike; brez lažnega PASS |
| 1 | 09, 10 | Komercialna vertikala, MRP/nabava, LOT/serije vrednotenje in rezervacije, kakovost/kooperanti, GL, DMS | celoten trajen sintetični tok, količine/vrednosti/GL, oba načina odobritev, obnovitev, platformne pogodbe; 10/20 |
| 2 | 11, 12 | Commerce/POS, API, idempotentni webhook, RMA, analitika, realno vezan WEB UI, dostopnost | ponovitve in napake integracij, KPI do izvora, UI E2E; 12/20 |
| 3 | 13, 14 | Windows samostojna lokalna šifrirana poslovna baza, engine, obnovitev, namestitev in nadgradnja | čista offline namestitev, enaki poslovni zneski, lokalne pravice, napačen ključ in prenosna obnova; 14/20 |
| 4 | 15, 16 | Mobile PWA terenska izvedba, varna lokalna hramba, outbox, konflikti, OCR/AI s potrditvijo | podpis/zajem, naprava brez omrežja, idempotenca in konflikt, AI brez samodejnega kritičnega knjiženja; 16/20 |
| 5 | 17, 18 | Master, licence, RapidUpdate, podpora, Academy in uvajanje | podpisani manifest, rollback, ločena platformna identiteta, verzionirana pomoč in navodila; 18/20 |
| 6 | 19, 20 | RC1, neodvisni QA, 1.0, GO/NO-GO | neodvisna računovodska/varnostna/pravna validacija, naprave, obnova, zmogljivost, podpisane izdaje in izrecni GO; 20/20 |
Faza 3 se začne vzporedno s fazo 1; fazi 4 in 5 gradita stabilne pogodbe in pomoč sproti. Odstotki so mejniki sprejema, ne ocena napisanega. Faza 6 vključuje RC1 pred ločenim komercialnim GO. P01–08 se ne testirajo ponavljajoče, vendar se odpre prizadeta kritična odvisnost, če se spremeni. Napredne kampanje in specializirane panoge lahko po 1.0; obveznih prvotnih meril ni dovoljeno izločiti.
## Takojšnji naslednji koraki
1. R86.1 je sprejet v main in zasebni deploy je PASS. Faza 0: stabilizacija in popis zaključena; nadaljuj fazo 1. Ne širi pomnilniških/sintetičnih vrat.
2. Enoten izvedbeni model za zaloge: LOT vrednost/rezervacije/več vrstic, vezava na MRP in dokumente brez dvojnih premikov. Oba načina odobritve, trajnost in uskladitev GL.
3. Komercialna zaključna matrika P09: plačani popravki, avansi, uradni dokumenti/formatne kontrole, popolna sled; loči pravno izdajo od sintetične.
4. Vzporedni Windows/Mobile: prioritetno trajno izvajanje enega celovitega procesa (ne le fixtures), skupna poslovna pogodba in obnovitev. Integracija platformnih testov v poslovni prevzem.
5. Academy: za vsak uporabniški proces stabilen help ID, dejanski zaslon ali jasno označen QA postopek, predpogoji, koraki, pričakovani rezultat, odpravljanje napak, status, revizija in platforma. Posnetki in 15–90 s videi iz preverjenih UI; ne simuliraj uporabniških zaslonov. Glej [ACADEMY_RELEASE_STANDARD_V4.md](ACADEMY_RELEASE_STANDARD_V4.md).
## Operativno
NN pomeni nadaljuj po fazah; združi največjo sklenjeno vertikalo in sledi testnim dokazom. Brez Vercela; WEB/API Hiper M izolirani einteg86, Windows brez interneta, Mobile PWA. Brez pisanja na laskot48. Brez nepregledanega spreminjanja dostopov ali gostovanih migracij. Vselej loči implementirano, testirano, združeno, nameščeno in odobreno za resnične podatke. Ob blokadi nadaljuj neodvisno varno delo; ne šteje se števila NN/PR kot napredka.

## SP01 • kandidat za fazi 1 in 2
R87 065d665, CI 49170173854 in 49170173861 PASS. [Postopek in arhitektura](academy/sp01.md).
Potrjenih ostaja 8/20. Meritve SP01 so omejene na sintetični tok.
- P09 – preveriti plačane popravke, avanse, formatne kontrole in celotno sled DMS.
- P10 – en prevzem na LOT, rezervacije, drugi odobritelj in sintetični dnevnik. Odprti so večvrstični MRP, serije, kakovost, kooperanti, uskladitev s poslovno GL in prenosna obnova.
- P11 – interni dogodki in RMA. Odprti so podpisani zunanji webhooki, sočasnost na ciljni bazi in preizkus pogodbe na napravah.
- P12 – znesek strani in izvorni dogodki. Odprti so preverjanje v prijavljenem brskalniku, dostopnost ter povezava do uradnih dokumentov.

### SP01 • drugi sklop
Dodani so paketna rezervacija in odobritev, neodvisna rekonstrukcija LOT in knjižb, preverjanje tipov ter podpisan interni vhod za dogodke. Posebni testni shemi ostajata zunaj običajnih migracij. Preizkus brskalnika uporablja simuliran API. Za formalni sprejem ostajajo dejanski prijavljeni E2E, zunanji adapterji in preostala merila prvega sklopa.

### SP01.3 • P10 • enonivojski MRP
Kosovnica → uskladitev dnevnika → prosti LOT po prevzemih → strošek in primanjkljaj → primerjava shranjenega predloga z aktualnim. Uporablja izolirane testne tabele. Odprti ostajajo izvedba nabavnega naloga, dejanska izdaja v proizvodnjo, večnivojska kosovnica in prevzemna merila prejšnjih sklopov. Formalno 8/20.

### SP01.4 • proizvodnja in nabava
Testna pot povezuje večnivojsko kosovnico, predlog nabave, sledljive izdaje LOT in kalkulacijo s sintetičnim dnevnikom. Izolirana migracija database/sp01/2026_12_14_000004_create_sp01_work_documents.php ostaja izven rednih migracij. Odprti so naročanje pri dobavitelju, prevzem gotovih izdelkov, obračun dela in režije v poslovni GL, uradni DMS, serijske številke, kakovost, kooperanti in prenosna obnova. Formalno 8/20.

### SP01.5 • proizvodni nalogi in prevzem
Izdaja materiala → nalog z oznako kooperanta → neodvisna kontrola → prevzem po vrednostnih serijah → sledenje po serijski številki. Stroški se uskladijo v sintetičnem dnevniku. Izhodni LOT je na voljo za naslednjo kosovnico. Integracijska veja brez namestitve. Odprti so register in dokumenti kooperantov, izhodna sled serij pri prodaji, poslovna GL, uradni dokumenti, prenosna obnova in prevzem na napravah. Formalno 8/20.

### SP01.6 • povezave med nabavo, prodajo in evidencami
Dobavitelj → naročilo → delni prevzemi → zaloga. Kooperant → izdelava → serijska številka → prodaja → vračilo. Pomožna knjiga in posnetki zaključenih dokumentov imajo preverjanje obnove v pomnilniku. Za izdelke s serijskimi številkami je nadaljnja izdaja prek splošne rezervacije ali proizvodnje omejena do uvedbe izbire serije pri porabi. Odprti so poslovna GL, uradni DMS, zunanje naročanje, prenosna obnova in celoviti preizkusi platform. Formalno 8/20.

### SP01.7 • testna glavna knjiga in dokumentni register
Pomožna knjiga → preverjanje premikov → par knjižb po viru → bruto bilanca. Arhiv → različice opomb → kontrola verige. Obnova SP01 → neodvisna SQLite → primerjava vrstic, relacij in zneskov. Formalno 8/20. Preostajajo povezava s poslovnim kontnim načrtom in obdobji, uradni dokumenti, prenosna šifrirana obnova in integrirani E2E.

### SP01.8 • testni mesečni obračun
Avans → izdani račun → dobropis. Prejeti računi → stroški. Pregled po osmih testnih kontih → uskladitev → zaprtje obdobja. Šifriran prenos 16 tabel SP01 in obnova v ločen SQLite. Ostajajo potrjen poslovni kontni načrt, davčni izračun, poenotenje poročanja z zalogami, hramba ključev in trajna obnova na napravi. Formalno 8/20.

### SP01.9 • finančna evidenca in poravnave
Stopnja → izračun DDV in register → račun → ujemanje po oznaki in smeri → delna ali celotna poravnava → odprte postavke in finančni izkazi. Šifrirani preizkus vključuje 18 tabel SP01. Odprti so plačilne datoteke dejanskih bank, zakonska davčna pravila, povezava poslovnih knjig in preizkus na napravah. Formalno 8/20.

## SP03 • development acceptance checkpoint (2026-12-17)
P10 accepted for development scope: complete persisted synthetic workflow, both policies, quantities/GL/restore and platform contract evidence reviewed in [SP03 acceptance evidence](SP03_ACCEPTANCE_EVIDENCE_20261215.md). 9/20 (45%) formal packages; phase 1 remains incomplete (P09). P09, P11 and P12 retain their outstanding official document/signature, provider/device and independent accessibility evidence as listed in the matrix. No change to public release, real-data, or phase 3–6 gates. Parallel P13/P14 work is permitted by the plan while external evidence is obtained.
