# Paket 02/20 – interaktivni računovodski prikaz in storno (QA)

## Uporaba
Knjiženje → Glavna knjiga. Lokalni demonstracijski model s sedmimi sintetičnimi konti in štirimi temeljnicami. Izberi februar, marec ali prvo četrtletje 2026; bruto bilanca, kartica konta (tudi klik na konto), dnevnik, bilanca stanja in poslovni izid. CSV izvoz bruto bilance ima oznako DEMO, začetni/končni saldo ter promet v breme/dobro. Ob spremembi podjetja se ponastavi lokalna izbira. Ne bere podatkov podjetja ali strežniškega API, ne shranjuje sprememb in ne knjiži. Tabela je vodoravno pomična na ozkih zaslonih. Model ima iste kontrolne zneske kot Laravel test #299; to je primerjalna pogodba, ne neposredna integracija ali dokaz enakovrednosti na vseh platformah. Namenska CI kontrola modela in spletne gradnje; vizualni sprejem še ni opravljen.

## Storno
ReverseJournal zavrne datum pred originalom, preveri pripadnost partnerja istemu podjetju in ohrani partner_id pri kopiranju knjižne vrstice (tudi združljivost s prvotno shemo brez partner_id). Obstoječi zahtevani odprti period, pravice, transakcija, ravnotežje in revizija ostanejo. Testi razširijo obstoječi scenarij z napačnim datumom, tujim partnerjem in enakim partnerjem v stornu. Ne izvajajo usklajevanja odprtih postavk, avtomatskega storniranja računov ali čezletnih popravkov.

## Dokaz
Februar: 183 EUR prometa na vsaki strani, dobiček 50 EUR, sredstva 1133 EUR; marec: 122 EUR prometa, rezultat obdobja -100 EUR in kumulativno -50 EUR. CSV označen kot neuradni demo. CI pred združitvijo. Brez novih migracij, realnih podatkov, javnega API ali produkcijskega knjiženja. Naslednji sklop: začetna stanja, zaključek leta in preizkus prenosa med leti; dejanska povezava UI z avtoriziranim virom in skupna WEB/Windows pogodba ostajata odprti.
