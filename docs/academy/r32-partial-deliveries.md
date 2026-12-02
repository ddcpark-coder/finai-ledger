# R3.2C1 — delne dobave in računi (sintetični pilot)

Samo lokalno/testno okolje, z obstoječima zastavicama za poslovne dokumente in izdane račune ter ustreznima frontend zastavicama. Potrebna je preverjena seja, aktivno podjetje, bralna/pisalna dovoljenja in sintetični partner. Za račune je potrebna tudi namenska številčna serija.

1. Pripravi in testno izdaj prodajno naročilo. V njegovi kartici izberi Pregled realizacije količin. Prikazane so naročene količine, količine rezervirane v osnutkih, testno izdane količine in prosti preostanek.
2. V modulu Dobavnice izberi Nova delna dobavnica, vnesi ID naročila in preveri preostale količine. Vnesi referenco, datum in količino za vsako postavko. Nič pomeni, da postavka ni vključena. Strežnik ponovno preveri količine in razpoložljivost.
3. Osnutek rezervira količino v sintetični evidenci. Za testno izdajo upoštevaj politiko notranje odobritve dobavnice. Testno izdana dobavnica ni dejansko potrjen prevzem ali premik zaloge.
4. Iz posamezne izdane dobavnice v modulu Izdani računi ustvari račun. Partner, cene, DDV in količine izvirajo iz naročila in dobavnice. En račun na dobavnico; ločena politika odobritve računa. Nobeno dejanje ne pošilja dejanske e-pošte ali knjiži.
5. Nadaljnje delne dobave uporabljajo prosti preostanek. Celotnih in delnih dobav na istem naročilu ni mogoče mešati. Največ 100 dobav na naročilo.

Pilot je konservativen: delitev, pri kateri se seštevek DDV posameznih dobav in preostanka po zaokroževanju razlikuje od prvotnega DDV postavke, se zavrne. To ni končna računovodska rešitev; pred produkcijo je potreben pregled pravil zaokroževanja, modela povezav in sočasnosti. Osnutkov delnih dobav trenutno ni mogoče preklicati ali prerazporediti; revizije, mobilni podpis, uradni prevzem in dejansko fakturiranje ostajajo izključeni. Ni novih migracij ali produkcijskih dovoljenj.
