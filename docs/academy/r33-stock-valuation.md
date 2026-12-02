# R3.3B1 — sintetično vrednotenje zalog

Izračunsko jedro uporablja količino in ceno na enoto s štirimi decimalnimi mesti ter skupno vrednost z osmimi decimalnimi mesti. Vse operacije so celoštevilske in omejene na varno območje. Pri prevzemu se prištejeta količina in nabavna vrednost; nova povprečna cena je skupna vrednost deljena s skupno količino. Pri izdaji se sorazmerni del vrednosti zaokroži na osem mest (half-up); preostanek se ohrani v stanju. Pri prenosu med lokacijama se popolnoma ista vrednost odšteje na izvoru in prišteje na cilju.

Primer: 10 enot po 10 EUR in prevzem 5 enot po 16 EUR: skupaj 15 enot, 180 EUR, povprečje 12 EUR. Prenos 4 enot prenese 48 EUR; izvor obdrži 11 enot v vrednosti 132 EUR. Če ima cilj 2 enoti po 8 EUR, po prenosu vsebuje 6 enot v vrednosti 64 EUR in prikazano povprečno ceno 10,6667 EUR. Skupna vrednost obeh lokacij ostane 196 EUR.

Aplikacijska predogleda sta dovoljena samo lokalno/testno, z obstoječo zastavico synthetic_warehouse_transfer_enabled in inventory.write. Začetno vrednost izračunata iz obstoječega zaokroženega average_cost; pri nenicelni zalogi brez znane cene dejanje zavrneta. Ne spreminjata zalog, vrednosti, rezervacij, odobritev ali glavne knjige. Ne gre za dokončno računovodsko vrednotenje, potrjeno transakcijo ali odobren prenos.

Pred produkcijo: trajno shranjevanje natančne vrednosti in preostankov, povezava z nabavo/izdajo/prenosom, vezava odobritev na stroškovni posnetek, obravnava popustov, dodatnih stroškov, valut, vračil in razknjiževanja, sočasnost, obnovljivost ter računovodska uskladitev. Zaokroženo povprečje ne sme postati vir za rekonstruiranje natančne vrednosti pri zaporednih dejanskih transakcijah. Brez novih migracij ali ročnega posega v tej izdaji.
