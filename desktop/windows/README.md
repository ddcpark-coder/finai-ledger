# e-integrator / FinAI — Windows namizna različica OFFLINE-01

**Zahteva:** FinAI je samostojna namizna aplikacija z namestitvenim programom, ki mora ob vsakodnevnem delu delovati **brez povezave z internetom**. Hiper M je **spletna produkcija in prihodnji sinhronizacijski strežnik**, ne odvisnost lokalnega zagona.

## Kaj je izvedeno v OFFLINE-01

- Windows aplikacija v `.NET 10` s funkcionalnim lokalnim vmesnikom, sestavljena kot self-contained `win-x64` paket.
- Next.js UI se vgradí kot datoteke `wwwroot/**` ter v WebView2 naloži prek lokalnega navideznega HTTPS gostitelja `finai-desktop.invalid`. Internet, DNS `app.e-integrator.si`, Hiper M, Next server in Laravel za prikaz **niso potrebni**.
- Posebni zaslon `/offline/` omogoča **testne lokalne osnutke** (ustvarjanje, seznam, brisanje, ponovni zagon). Osnutki so v SQLite `%LOCALAPPDATA%\e-integrator\Desktop\drafts.db`.
- Vsebina SQLite osnutkov je šifrirana z Windows DPAPI in vezana na aktualnega uporabnika Windows. Podatki se ne sinhronizirajo; prenos datoteke v drug Windows profil sam po sebi ne omogoča dešifriranja. Zamisel potrebujeta varno izvozno/backup politiko pred resnično uporabo.
- WebView2 `postMessage` uporablja zgolj fiksne tipe `draft.list`, `draft.create`, `draft.delete` in `offline.status`; preverja točen izvor, ne dovoljuje direktnih SQL poizvedb, ne vklopi JavaScript host object mostu in ne odpira `file:`/HTTP URL.
- GitHub Actions sam sestavi nepodpisani `.exe`, vključi statične datoteke in ločeni **offline WebView2 Runtime Standalone Installer** s preverjenim Microsoft Authenticode podpisom ter ustvari notranji preizkusni `setup.exe` z Inno Setup. Ni produkcijske objave.
- Minimalni avtomatizirani test `EIntegrator.Desktop.exe --self-test` ustvari šifriran lokalni osnutek, zapre in ponovno odpre SQLite, preveri, da vsebina na disku ni v jasnem besedilu, in ga izbriše.

## NEXT-01 — šifrirana sintetična dobavniška vrsta (Windows)

- Zaslon `/offline/` vključuje izbor demonstracijskega podjetja in gumb za dodajanje **fiksne sintetične dobavnice** v lokalno vrsto; ponovni vnos je idempotenten.
- Namenska SQLite `synthetic-delivery-queue.db` vsebuje samo identifikator in ID podjetja v običajnih stolpcih; vsebina vsakega zapisa je za trenutnega uporabnika Windows šifrirana z **DPAPI CurrentUser** in preverjena pred prikazom. Dejanske poslovne dobavnice ali drugi dokumenti niso dovoljeni.
- Izbira podjetja omejuje izpis in brisanje; tuje podjetje ne more izbrisati drugega zapisa. Vrsta nima strežniških zahtevkov, prenosa ali funkcije »sinhroniziraj« in ne predstavlja trajne produkcijske shrambe.
- Vključeno v obstoječi Windows CI s ciljnim `--delivery-queue-self-test`: ponovno odprtje, različna podjetja, ni dvojnikov, ni nezavarovanega besedila dokumenta v SQLite in zavrnitev spremenjene šifrirane vsebine.
- Šele pozneje: izolirana mobilna offline vrsta, avtoriziran strežnik, idempotentni dogodki, sinhronizacijski konflikti, varovana obnova in resnična prijava. Ne uporabljati realnih podatkov.

## Omejitve prve izdaje

To **še ni celovita offline računovodska aplikacija**. Obstoječi Next.js moduli so večinoma demonstracijski, vse prave knjižbe, davčne evidence, fakturiranje, zaloge, dokumenti, več podjetij in sinhronizacija zahtevajo nadaljnjo implementacijo. Lokalna SQLite za zdaj vsebuje samo testne osnutke; ne sprejemamo pravih finančnih ali osebnih podatkov.

Potrjena končna usmeritev:
1. Poslovna logika mora biti pravilno definirana v skupnih determinističnih pravilih in testih, čeprav jo izvajata ločeni Laravel in namizni lokalni runtime.
2. Lokalna produkcijska shema: tenant/company isolation, zaporedno številčenje, transakcije, double-entry, irreversible audit log, obnovitev in šifrirana varna hramba. Tega ni dovoljeno prikazovati kot izvedeno.
3. Sinhronizacija z Hiper M, kadar je internet na voljo: varovana dvosmerna vrsta dogodkov, idempotency keys, verzioniranje, nadzor konfliktov, varen izvoz/obnova. Brez avtomatičnega spreminjanja že potrjenih računov/knjižb.
4. Šele nato testna podpora realnim poslovnim podatkom; podpisan distribuiran namestitveni program in test na dejanskem Windows 11.

## Lokalni razvoj

Na Windows z .NET 10 SDK:

```powershell
npm install
npm run build
dotnet restore desktop/windows/EIntegrator.Desktop.csproj --runtime win-x64
dotnet publish desktop/windows/EIntegrator.Desktop.csproj -c Release -r win-x64 --self-contained true -p:PublishTrimmed=false -o dist/windows
Copy-Item -Recurse out dist/windows/wwwroot
.\dist\windows\EIntegrator.Desktop.exe --self-test
```

Za GUI zaženi `dist/windows/EIntegrator.Desktop.exe`. Lokalni test deluje brez aktivnega spletnega API.

### Preizkusni namestitveni program

Workflow `FinAI Hiper M web + Windows desktop build` v GitHub Actions zgradi `eintegrator-win-x64-offline-installer-unsigned-review`. Paket vključuje lastno aplikacijo, statične UI datoteke, .NET self-contained runtime in Microsoftov polni WebView2 offline installer. Installer je **nepodpisan** in primeren samo za notranji QA, ne za končne uporabnike.

Vsaka izdaja zahteva: verzioniranje, podpis kode, nadgradnjo brez izgube lokalnih podatkov, varno obnovo, preizkus brez aktivne internetne povezave ter ERP domain tests.

## Izboljšava DESKTOP-ZOOM-01 (namizna uporabnost)

Windows aplikacija ima v zgornji orodni vrstici tri dostopne gumbe **− / 100 % / +**, ki neodvisno od spletnega CSS nadzorujejo lokalno povečavo vmesnika WebView2 od **80 do 160 %** v korakih po 10 %. Sprememba je omejena na trenutno sejo aplikacije in ne vpliva na računovodske podatke, shrambo, operacijski sistem ali strežnik. Gumbi imajo dostopna slovenska imena za bralnike zaslona. Povečava v namizju je dodatna k prilagoditvam posameznih poslovnih podpogledov.

Omejitve: ni individualnega shranjevanja namizne povečave med zagoni, ni univerzalnega preurejanja vseh notranjih oken ali končnega preverjenega WCAG AA; ciljni test je sestava Windows aplikacije in obstoječi offline/šifrirani ledger self-testi. Ni prisilne posodobitve obstoječe namestitve.


## NEXT-13C — varovan izvorni Windows obrazec za sintetična naročila

V zgornji orodni vrstici namizne aplikacije je gumb **Šifrirana naročila**. Odpre nativno Windows Forms okno, ki ne sprejema JavaScript sporočil in ne izvaja HTTP klicev. Uporabnik mora lokalni šifrirani trezor izrecno ustvariti oziroma se vanj prijaviti. Testni trezor je v zasebnem uporabniškem območju LocalApplicationData/e-integrator/Desktop/SyntheticOrderVault-v1 in vsebuje samo dve ustvarjeni izmišljeni podjetji in sintetične osnutke.

Vnos zahteva lokalno 15-minutno sejo, izbiro podjetja, fiksni izmišljeni SKU, količino in ceno v centih. SQLite3MC šifrira podatke, DPAPI varuje ključ, HMAC zagotavlja preverjanje celovitosti in zapis spremembe doda revizijski dogodek. Native varnostna kopija AES-GCM ter obnova samo v še neobstoječi trezor ne prepisujeta podatkov. To ni povezano z resničnim ERP knjiženjem.

## NEXT-13D — samostojna QA namestitvena izdaja

Nov ciljni potek GitHub Actions finai-windows-installer-qa.yml izdela preizkusni Inno Setup paket z vsemi lokalnimi sredstvi, .NET runtime in Microsoftovim polnim podpisno preverjenim WebView2 offline installerjem.

- GitHub Actions preverjen run: https://github.com/ddcpark-coder/finai-ledger/actions/runs/43850976824
- Artefakt: finai-next13d-win-x64-offline-qa-unsigned; 7-dnevna hramba.
- Nameščalnik FinAI je nepodpisan in primeren izključno za notranji sintetični QA.
- Uporabljati na testnem Windows 11 računalniku; pred resničnimi podatki sta nujna preverjena offline namestitev in varna nadgradnja brez izgube lokalne baze, podpis izdaje ter neodvisen varnostni in računovodski pregled.


## NEXT-13F — Windows 0.1.1 QA: prenosna obnova in ponovna namestitev

Napaka v prejšnjem Windows preizkusu je bila posledica zagona GUI aplikacije brez čakanja na njeno izhodno kodo. Zdaj vsak test uporablja \`Start-Process -Wait -PassThru\` in je preveril tudi postopek prenosne obnove.

**Aktualni interni testni namestitveni paket 0.1.1**:
- https://github.com/ddcpark-coder/finai-ledger/actions/runs/43860251753
- Razdelek \`Artifacts\` → \`finai-next13d-win-x64-offline-qa-unsigned\` (ZIP).
- SHA256 nameščalnika \`setup.exe\`: \`C39BDECFF29E183122FBD592CA9569506BC70A70EBBBD640BC49334C86D69510\`.

Na **namenskem testnem Windows 11 računalniku** (brez resničnih poslovnih podatkov) pred testiranjem z PowerShell preveri SHA256 datoteke z \`(Get-FileHash 'pot-do-setup.exe' -Algorithm SHA256).Hash\`; neskladje je razlog STOP. Nepodpisanega razvojnega paketa ne obravnavaj kot varno javno izdajo in ne izklapljaj zaščit Windows za potrebe realnega poslovanja.

CI je že samodejno namestil in znova namestil isto različico v izolirano začasno okolje ter potrdil ohranitev šifriranih podjetij, naročila in AES-GCM obnovitvene kopije. **Nista še preverjena** čista ročna offline namestitev na uporabnikovem računalniku in nadgradnja stare izdaje 0.1.0 → 0.1.1. Zato ne vključuj resničnih podatkov.

Obseg preizkusa: izvorni trezor uporablja Windows DPAPI in SQLite3 Multiple Ciphers. Prenosna varnostna kopija vsebuje **samo šifrirane** SQLite podatke in je dodatno zaščitena z AES-GCM/geslom. Pred njenim nastankom SQLite izdela ločen konsistenten šifriran posnetek, namesto neposrednega branja zaklenjene datoteke. Sinhronizacija z Hiper M še ni aktivirana.

## SP04.1 — pregled knjižene sintetične prodaje in obnova
V lokalnem trezorju izberite osnutek in **Plačana prodaja / pregled · QA**. Če je že knjižen, se odpre preverjena, samo bralna temeljnica brez ponovnega vnosa ali knjiženja. Pregled ponovno izračuna izvirne vrstice, preveri revizijsko sled in zahteva pravilno podjetje ter veljavno sejo. Ob potrditvi nove prodaje se modal zapre tudi ob izteku lokalne seje. Testna namestitev in ponovna namestitev zdaj preverjata sintetično prodajo (nabava 100,00 EUR, prihodek 150,00 EUR, izid 50,00 EUR, denar 61,00 EUR, testni DDV 11,00 EUR in obe strani temeljnice 710,00 EUR), bralne pravice ter prenosno obnovo. To so pričakovani testni zneski, ne dejanska transakcija; rezultati CI so še v preverjanju. Fizična offline naprava, dejanska nadgradnja stare različice in podpis nameščalnika ostajajo odprti.

## SP04.2 — celotno vračilo prodaje in različica 0.1.2
Izberite že knjiženo naročilo in **Vračilo prodaje / pregled · QA**. Vračilo je celotno, izrecno potrjeno, knjiži se ločeno in vrne nabavno vrednost na zalogo. Izvorna prodaja in dobaviteljeva nabava ostaneta nespremenjeni. Ponovitev odpre isto temeljnico, ne podvoji dogodka. V sintetičnem primeru po vračilu: zaloga 100,00 EUR, denar –122,00 EUR, vstopni testni DDV 22,00 EUR, izid 0,00 EUR, debet in kredit 1176,00 EUR. Nova namestitvena kontrola preverja prehod 0.1.1 → 0.1.2; originalni setup je preverjen z znanim SHA256, če ni več na voljo je zgrajen iz točno pripetega vira. Rezultat CI še ni potrjen; brez fizične naprave, podpisa in resničnih podatkov.

### SP04.3 – synthetic receivable (candidate 0.1.3)
Select a previously unposted encrypted synthetic draft and choose **Odloženo plačilo / poravnava · QA**. One original invoice per draft, supplier purchase and synthetic supplier payment, customer receivable. Open it again to review paid/open totals and enter a partial or final receipt. Stable settlement reference protects replay; overpayment and conflicting retry are rejected. Only the local authenticated company and permitted writer may post. Viewer may read. No actual bank activity; native QA ledger only. New test covers exact 18300 gross, first 6000, final 12300, balanced 71000 debit/credit and portable encrypted restore. Actual 0.1.2→0.1.3 upgrade candidate; no physical disconnected-device claim.

### SP04.4 – partial credit notes and irreversible UTC period close (candidate 0.1.4)
Select an existing synthetic credit invoice, choose **Delni dobropis · QA**, confirm quantity and amount. Credits only reduce remaining unpaid gross balance, restore stock cost, and reverse revenue/VAT. Cumulative VAT rounding reverses the original total exactly; no refund of received money. **Zaprtje obdobja · QA** is admin-only and irreversible; closing the current UTC month prevents all subsequent postings for that month. Audit marker and SQLite trigger survive restore; normal old binaries also encounter the persisted insert guard. QA only: not a certified tax period or legal close. Native responsive/personalization coverage remains incomplete. Physical disconnected-device validation remains open.

### SP04.5 – single pre-invoice advance (candidate 0.1.5)
Select a synthetic draft and **Prejeti avans / poravnava · QA**. Record net and test VAT; then issue the credit invoice with the same rate and allocate the entire advance. Application does not move cash; only remaining receivable can be paid. Before allocation further payments/credits are blocked. No actual bank operation, advance invoice issuance, multiple advances, refund, tax certification, downgrade or full responsive personalization claim. QA only.

### SP04.6 – local synthetic stock movement (candidate 0.1.6)
Use **Skladišča / LOT / serije · QA**. Record synthetic receive, transfer or issue with SKU, LOT, optional serial (one unit), warehouse and synthetic document reference. Current balances and latest 50 movements are shown. Revenue/GL and valued inventory are not affected; this is a separate quantity QA ledger, not the integrated ERP inventory. Serial reuse after issue is denied; returns, actual document attachment, full personalization and physical disconnected-device acceptance remain open. No real data.


### SP04.7 – valued synthetic stock and document archive (candidate 0.1.7)
Use a separate synthetic test company without previous quantity-only events. Receipt unit price in integer cents fixed per SKU/LOT/serial; new cost requires a new lot. Receipt posts 9191 debit / 9192 clearing credit; warehouse transfer has no GL effect; issue posts 9193 expense debit / 9191 credit. GL and stock and SHA256-checked generated stock-document bytes are one encrypted transaction. Document inspection uses the native UI. No import of external files, VAT, supplier invoice/settlement, production or migration of old quantity balances. No downgrade guarantee. CI target: receipt 10 at 12.50, transfer 4 and issue 1, remaining EUR 112.50, GL debit/credit totals EUR 137.50; check roles, immutable retries, value and archive restore. Physical Windows acceptance and full adaptive UX remain pending.

## SP04.8 procurement candidate — Windows 0.1.8
Open **Nabava in obveznosti · QA** in the encrypted native vault, select a synthetic company without legacy quantity-only history. Create a synthetic one-line order (supplier, SKU, LOT, warehouse, units, cents/unit, test rate in basis points). Select it and explicitly confirm full receipt, matching supplier invoice, and partial/final payments. Each confirmation is local only. Order, receipt, invoice and payment generated documents are readable in the encrypted archive with SHA256. The invoice clears receipt clearing rather than increasing stock again: 9191 stock, 9192 receipt clearing, 9194 input test VAT, 9195 payable, 9196 synthetic payment. Example 10 × 1250 cents, 2200 bps → 12500 net, 2750 tax, 15250 payable, 5000 + 10250 settlement, clearing and payable zero. No real bank payment, tax certification, external file import, partial deliveries, multiple invoice per receipt, general supplier directory or physical-device acceptance. No claim of full adaptable layout coverage; detail modes supplied for purchase view only. Candidate QA includes original 0.1.7 installer upgrade and portable restoration. Only after exact-head CI may this be described as verified.
