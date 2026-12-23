# SP05 · Potrjeno knjiženje pregledane dobavnice

Izključno sintetični preizkus v pomnilniškem SQLite. Nobena objava v živo, zunanji prenos ali davčno potrjevanje ni vključeno. Terenski uporabnik poveže pregledano dokazilo. Računovodja iz izvorne dobavnice pripravi in po pravilih odobri ter izda testni račun v obstoječem postopku. Podprte so cele količine kos. Nepodprte enote ostanejo zavrnjene.

Druga oseba z dvostopenjsko prijavo, branjem računov in dovoljenjem za knjiženje uporabi GET na poti `/api/companies/{companyId}/demo/sync-receipts/{documentId}/invoices/{invoiceId}/journal`. Preveri številko, davčno osnovo, DDV, bruto, obdobje, izdano listino in identifikator dokazila. Odjemalec mora ob izrecni potrditvi poslati POST na isto pot z izključno `confirmed: true` in prejetim `snapshot`. Ne ponavljaj potrditve samodejno. Ob konfliktu najprej preveri stanje računa in dnevnika.

Testni konti 9104, 9105 in 9106 pripadajo izbranemu podjetju. Osnutek temeljnice, odprta postavka, knjiženje in revizijska sled nastanejo v isti transakciji. Ne spreminjaj kontov na izdani listini. Ponovni poskus po uspešnem knjiženju se zavrne. Potrdilo o hrambi in zabeleženi podpis nista finančno dovoljenje. Fizični podpis in pravna veljavnost nista preverjena. Mobilni uporabniški vmesnik za končno knjiženje še ni povezan.
