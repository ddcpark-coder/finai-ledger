# R3.2C2 — preklic in revizija delnih dobavnic

Samo lokalni sintetični pilot. V poslovnih dokumentih odpri osnutek delne dobavnice. Za preklic ali revizijo potrebuješ orders.read in orders.write. Preklic sprosti rezervirane količine, obdrži stari dokument in postavke ter zabeleži razlog in prstni odtis v revizijski sledi. Preklicanega osnutka ni mogoče izdati ali fakturirati.

Za spremembo izberi Pripravi nadomestni osnutek, vnesi novo enolično referenco, datum in popravljene količine ter potrdi. Preklic in izdelava novega osnutka sta ena transakcija; če katera koli kontrola ne uspe, prvotni osnutek ostane veljaven. Stara odobritev ne velja za nadomestni dokument. Za testno izdajo veljajo trenutne nastavitve odobritev. Ob nejasnem izidu osveži seznam; ne ponavljaj dejanja na slepo.

Na testno izdanem prodajnem naročilu izberi Pregled realizacije količin, nato Pregled fakturiranja (potrebni sta orders.read in invoices.write). Prikazane so izdane dobavnice, osnutki računov, testno izdani računi in dobavnice brez računa ter povezave z ID-ji. Prikaz je samo bralen in ne pomeni plačila, uradne dobave ali knjiženja.

Omejitve: preklic samo neizdanih delnih dobavnic; celotne in izdane dobavnice ter druge izdane listine še nimajo revizij. Meja 100 dobavnih zapisov na naročilo vključuje preklicane. Konzervativna kontrola zaokroževanja DDV lahko zavrne tudi preklic ali nadomestitev, če vmesno stanje ni usklajeno. Mobilni podpis, uradni prevzem, resnično pošiljanje in knjiženje niso vključeni. Brez nove migracije.
