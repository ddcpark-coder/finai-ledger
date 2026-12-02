# R3.2C3 — mobilni testni zajem in PDF dobavnice

Samo lokalno/testno okolje, z obstoječo zastavico za sintetične poslovne dokumente in zaščitenim spletnim pogledom. Potrebna je preverjena seja, aktivno podjetje ter orders.read in orders.write. Odpri testno izdano dobavnico (ne osnutka ali preklicanega dokumenta). Sistem preveri celotno izvorno verigo.

V razdelku Mobilni zajem testnega znaka nariši izmišljen geometrijski znak s prstom ali miško oziroma izberi Vstavi vzorčni znak. Ne vnašaj imena ali resničnega podpisa. Potrdi sintetični namen in izberi Potrdi testni zajem. Strežnik zabeleži omejene koordinate, uporabniški ID, UTC čas in SHA-256, vezan na natančno vsebino dobavnice. Ponovitev enakega zahtevka istega uporabnika vrne isto dokazilo; spremenjeni zahtevek se zavrne. Ob nejasnem izidu izberi Osveži dokazilo.

Prenesi testni PDF izdela lokalni nepodpisan PDF z oznako TESTNA DOBAVNICA - BREZ PRAVNEGA PODPISA, postavkami, količinami, narisanim testnim znakom, časom in odtisi. Največ 100 postavk, 25 na stran. Brskalnik pred izvozom preveri odtis dokazila. PDF ni digitalno podpisan, ne potrjuje identitete, dejanskega prevzema ali zaupanja vrednega časovnega žiga. Ne pošilja se po e-pošti in se ne shranjuje kot uradna listina. Dokazilo je sintetični revizijski zapis, ne certifikat.

Pravi mobilni podpis, preverjanje identitete, eIDAS ponudnik, pravna veljavnost, dejanski prevzem, trajno arhiviranje in skladiščni premiki zahtevajo dodatno implementacijo in QA. Ni novih migracij. Preizkus na fizičnem telefonu še ni potrjen.
