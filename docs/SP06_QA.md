# FinAI · pregled izdaje · FIN-MASTER-ARTIFACTS · revizija 1

Samo za sintetični QA. [Navodila Windows](SP04_16.md) in [terenski pregled](SP05_3_FIELD_REVIEW.md). [Manifest](SP06_ARTIFACTS.json) povezuje vsako platformo z dejansko preizkušenim commitom. Paketi so izdelani na ločenih razvojnih vejah. Za skupno namestitev je potreben še preverjen skupni build.

## Pregled in preverjanje prenosov

Uporabi Python 3.11 ali novejši in pregledano kopijo repozitorija. V korenu izvedi

```sh
python ops/finai-master-release-report.py --evidence docs/SP06_ARTIFACTS.json --output pregled.html
```

Odpri pregled.html. Originalne ZIP arhive iz povezanih GitHub Actions shrani brez razpakiranja v mapo qa pod imeni web.zip, api.zip, windows.zip in mobile.zip. Nato izvedi

```sh
python ops/finai-master-release-report.py --evidence docs/SP06_ARTIFACTS.json --archives qa --output preverjeno.html
```

Ob neskladju preveri ID artefakta in izvor manifesta. Če se je hramba iztekla, je za novo gradnjo potreben pripadajoči nov manifest. Obstoječih poročil ukaz ne prepisuje. Preverjanje ZIP ne potrjuje podpisa, namestitve ali skladnosti za produkcijo.

## Omejitve namestitve

Windows je nepodpisan. Preizkus na fizičnem računalniku brez omrežja ostaja odprt. Za Hiper M uporabi [preverjeni prehod](SP06_2_GUARDED_TRANSITION.md). Pred pisanjem zahtevaj preverjeno izolacijo einteg86, lastništvo, dejanske poti brez preusmeritev, namensko bazo, dovoljenja, shemo, HTTPS in obnovitveno točko. Ob manjkajočih dokazih ustavi objavo. Po atomarnem preklopu preveri točno revizijo in kritični tok, ob napaki povrni prejšnjo preverjeno izdajo. Finančnega knjiženja iz terenskega dokazila ta izdaja ne vključi.

## Skupni prenos

V GitHub Actions izberi uspešen potek FinAI SP06 verified synthetic package collection. Pred razpakiranjem preveri zunanji SHA256 proti zapisu GitHub Actions. V razpakirani zbirki za ponovitev preverjanja uporabi naslednji ukaz.

```sh
python finai-master-release-report.py --evidence SP06_ARTIFACTS.json --archives . --output lokalno.html
```

Arhiv windows.zip vsebuje namestitveni program in njegovo kontrolno vsoto. SHA256 programa EXE je 582668AC0E6FE393E57FB730B810705838B2558A6996783A67AFEDD4D8F6BA17. Za sintetični preizkus uporabi izolirano okolje Windows x64 brez poslovnih podatkov. V datoteki pregled.html je stanje ob izdelavi zbirke. Po prenosu preveri še lokalno kopijo.
