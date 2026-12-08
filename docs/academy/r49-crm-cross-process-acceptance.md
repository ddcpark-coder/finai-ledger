# R49 – integrirani sprejem CRM (kandidat)

R48 PR #322 je sprejet z obema uspešnima CI potekoma. R49 razširi isti sintetični scenarij z neodvisnim PHP procesom. Proces zažene Laravel brez konfiguracijskega predpomnilnika, privzeto uporablja SQLite :memory:, nato izrecno preklopi na isto namensko zasebno QA datoteko z obstoječim strogim CrmQaDatabase preverjanjem. Nastavi PRAGMA query_only=ON; ne izvaja migracij in ne spreminja podatkov. Primerja SHA256 celotnega CRM zapisa in preverjene zgodovine računa/terjatve s starševskim procesom, zavrne tujega uporabnika. Podatki: 550 EUR neto + 121 EUR testnega DDV, 300 + 371 EUR sintetičnih razporeditev. Odstrani se samo lastna začasna fixture. Rezultat še ni potrjen.

## Merila paketa 08
- R43 aktivnosti in koledar: CI sprejeto.
- R44 izvor ponudbe, naročilo, dobavnica: CI sprejeto.
- R45 račun in terjatve: CI sprejeto.
- R46 varovani API in demo vmesnik: CI sprejeto, ne brskalniški E2E.
- R47/R48 trajna sintetična evidenca: CI sprejeto.
- R49 neodvisen proces in bralna kontrola verige: kandidat.

Po uspešnem exact-head CI se sprejme omejeni sintetični paket 08 (8/20 paketov). Še vedno odprto: brskalniški večprocesni HTTP sprejem, trajni CRM UI za kontakte/leade/komunikacije, splošni register strank, delne dobave, avtomatske knjižbe, bančna potrditev, šifriranje, varnostna obnova in neodvisni računovodski QA. Ne enačiti paketnega sprejema s celovito stabilnostjo.

## Okvirna preostala ocena po sprejemu paketa 08
Paketi 09–12: 8–12 ciklov; 13–16: 8–12; 17–20: 6–9; odprte integracije in sprejem paketov 01–08: najmanj 5–8. Skupaj orientacijsko 27–41 oziroma zaokroženo 30–45 združenih ciklov do celovite sintetične stabilne izdaje, če se obseg ne poveča. Gre za posodobitev prejšnje okvirne ocene, ne neodvisno izmerjeno preostalo delo, rok ali zagotovilo. Integracija in platformne omejitve lahko število bistveno povečajo. Komercialni GO brez zanesljive ocene.
