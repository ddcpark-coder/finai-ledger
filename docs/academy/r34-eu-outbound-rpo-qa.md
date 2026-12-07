# R3.4M – izhodne dobave EU in kontrola RP-O (QA)

## Obseg
Obstoječi SyntheticVatRegister, brez novih tabel. Izdani pozitivni sintetični EUR račun, referenca SYN-EU-n, status issued, izrecna klasifikacija external_ref SYN-EU-GOODS ali SYN-EU-SERVICES. Partner istega podjetja, aktivni sintetični partner iz druge države EU, deklarirani vat_registered, namenski neveljavni identifikator v obliki DE-SYN-n (Grčija EL-SYN-n) in brez resničnih davčnih identifikatorjev. Enoličnost sintetične identitete znotraj podjetja. Oznaka ni resnična VAT-ID, VIES se ne kliče. Seznam držav je omejen na druge članice EU; posebna območja, Severna Irska in posebni režimi niso podprti. Izrecna klasifikacija ne dokazuje zakonske oprostitve ali kraja obdavčitve.

## Uskladitev
Datum izdaje, storitve in knjižbe mora biti enak in v obdobju. Račun in vrstice imajo zaračunani DDV 0, bruto = neto, tax_rate=0 in aktivno namensko oznako SYN-EU-OUT-GOODS oziroma SYN-EU-OUT-SERVICES. Knjižena nestornirana temeljnica istega podjetja, isti dokumentni sklic, partner ter aktivni sintetični konti. Debet terjatve = kredit prihodkov = neto osnova; prihodkovne vrstice nosijo natančni ID iste davčne oznake. Neodvisno pokritje davčnih temeljnic vključuje domače, reverse-charge in EU izhodne vire, brez dvojnega zajema. EU osnove so ločene od domačih osnov; neto DDV se zaradi teh ničelnih izhodnih zneskov ne spremeni.

## Kontrolni RP-O
FURS navaja, da je RP-O mesečno poročilo tudi pri trimesečnem davčnem zavezancu: https://www.fu.gov.si/novica_ajax/novica/pozivanje_za_predlozitev_rp_o_trimesecnih_davcnih_zavezancev_3-437834/ . Kontrolni rpoControl zato vedno razčleni izbrane vire po koledarskih mesecih, sintetični identiteti partnerja in blagu/storitvah, z viri ter kontrolnimi vsotami v centih. Pri trimesečnem pregledu DDV se ne sestavi eno trimesečno RP-O. fixtureScopeReconciled velja le za avtomatsko odkrito in usklajeno omejeno testno obdobje, ne za eksplicitni izbor. completeReturn=false in submissionAllowed=false vedno.

## Ciljni scenarij
November: nemški partner, dobavi blaga 100 EUR + 50 EUR in storitev 30 EUR; december: grški partner, storitev 200 EUR. Skupni pregled 380 EUR, od tega blago 150 EUR in storitve 230 EUR. Dodatni običajni domači račun in EU samoobdavčitev v istem četrtletju ohranita neto DDV 33 EUR. Testi preverijo mesečno razmejitev, partnerja, napačen davčni sklic in napačno klasifikacijo, zaračunani DDV, manjkajočo temeljnico, pravice, determinističnost ter nespremenljivost finančnih zapisov.

## Meje
Samo local/testing SQLite :memory:, obstoječa privzeto izključena zastavica, tenant/MFA, tax.read, tax.prepare in ledger.post. Dobropisi za EU dobave, popravki predhodnih RP-O, tristranske transakcije, dejanske VAT-ID/VIES, dokazila o prevozu, zakonska klasifikacija ter uradni obrazec in izvoz še niso podprti. Brez javnega API/UI, resničnih podatkov, dejanskega knjiženja, FURS oddaje ali gostovanih migracij. CI pred združitvijo. Naslednji sklop: kontrolni DDV-O in preverjeni tehnični formati FURS; ločeno dopolniti EU popravke in posebne obravnave. Ročni poseg ni potreben.
