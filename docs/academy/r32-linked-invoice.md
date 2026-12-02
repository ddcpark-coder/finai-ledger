# R3.2B1 — račun iz dobavnice (sintetični pilot)

Samo lokalno/testno okolje, z obema obstoječima zastavicama synthetic_commercial_chain_enabled in synthetic_issued_invoice_policy_enabled. Spletni prikaz zahteva tudi obstoječo frontend zastavico za sintetične izdane račune, aktivno podjetje in ustrezno preverjeno sejo. Ni namenjeno resničnim poslovnim podatkom.

V testnem procesu pripravi ponudbo, simuliraj njen sprejem, iz nje izdelaj naročilo in nato celotno dobavnico. Vsak dokument mora prestati svojo politiko notranjih odobritev. V modulu izdani računi izberi Račun iz dobavnice, vnesi ID sintetične dobavnice, referenco SYN-OUT-123, datum izdaje in rok. Datum izdaje ne sme biti pred datumom dobavnice. Sistem sam prenese partnerja, postavke, količine, cene, testni DDV, zneske in datum storitve. Ne vnašaj postavk ponovno.

Pisec potrebuje orders.read in invoices.write. Sistem preveri povezavo vseh dokumentov, njihovo integriteto ter prepreči drugi račun istega naročila. Povezani osnutek je v tej fazi nespremenljiv; za spremembe je potreben še namenski proces revizije. Pred izdajo se ločeno upošteva politika issued_invoice; pri direct je mogoča neposredna testna izdaja, sicer je potrebna odobritev trenutnega posnetka. Odobritelj lahko pregleda račun z invoices.approve. Sprememba izvornih dokumentov ali politike blokira nadaljevanje. Simulacija dostave je ponovljiva brez dodatnega zapisa in ne pošilja e-pošte.

S tem pilotom ni podpisan dejanski prevzem, ni uradnega računa, knjiženja, premika zalog ali davčnega potrjevanja. Delne dobave, predračuni, revizije in celoten uporabniški vmesnik poslovne verige še niso implementirani. Nobena nova migracija ali produkcijska sprememba dovoljenj ni potrebna.
