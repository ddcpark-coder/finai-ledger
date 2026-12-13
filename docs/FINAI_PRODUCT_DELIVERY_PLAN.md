# FinAI — produktni in izvedbeni načrt NEXT46–59

Status: potrjen razvojni načrt; posamezne funkcije niso dokončane, dokler ni zabeležen dokaz izvedbe. Samo sintetični podatki do varnostnega in računovodskega QA.

## CORE
NEXT46: aktivno podjetje, seje, pravice, profil, nato administracija uporabnikov.
NEXT47: povezovanje dokumentov, računovodstva, CRM, prodaje, nabave, skladišč, proizvodnje in analitike.
NEXT49: Windows offline in mobilna aplikacija, šifriranje, obnovitev, podpisane izdaje.
NEXT50–51: UX, poslovna analitika, računovodski in varnostni QA.

## CONTROL — NEXT52–53
RapidUpdate: ločeni release kanali za web, API, namizje, mobilno in vsebino; nespremenljive izdaje, atomaren preklop in rollback. Prenos samo spremenjenih vsebinsko naslovljenih objektov šele po preverjanju celotnega manifesta; brez prepisovanja aktivne izdaje. Ob spremembi sheme nadzorovana migracija. Centralni design tokens in prevodi. Feature flags privzeto izključeni, strežniška avtorizacija neodvisna od UI zastavic, revizija sprememb in omejitev po podjetju.
Master Control Center: ločena platformna identiteta, MFA, minimalne pravice, revizija, brez privzetega vpogleda v poslovne podatke strank. Najprej read-only pregled zdravja, izdaj in sintetičnih kazalnikov; nato licence, paketi, podpora, zastavice, nadzor varnostnih kopij in stroškov. Brez oddaljene lupine ali neposrednih SQL ukazov iz nadzorne plošče.

### Selektivno testiranje
Register dokazov: test suite, rezultat, CI run, revizija, hash relevantnih virov in testov, lock datotek, runtime in konfiguracije, schema/fixture fingerprint. PASS se ponovno uporabi le ob enakem relevantnem fingerprintu in veljavnem dokazu. Neznana odvisnost pomeni razširjen test, ne avtomatski PASS. Spremenjena avtentikacija, tenant meja, knjiženje, migracije ali deployment zahtevajo prizadete kritične teste. Release health/boundary smoke ostane ob vsakem dejanskem preklopu. Dokumentacija in marketing ne sprožita namestitve aplikacije. Najprej poročanje o obsegu, nato preverjena selekcija; obstoječih zaščit ne odstranimo brez nadomestnega dokaza.

## ACADEMY — NEXT54–55
Enotna izvorna navodila v Markdown, stabilni help ID-ji po funkcijah, lokalizacija SL najprej, različica in datum pregleda. Iz istega vira spletna pomoč in PDF priročnik. Kontekstna pomoč znotraj aplikacije.
Video: 15–30 s posamezna funkcija, 30–90 s poslovni postopek. Zajem dejanskega UI s sintetičnimi podatki, animiran kazalec/poudarki, podnapisi, dostopen prepis, MP4 za splet. Posnetek povezan z različico UI; ob spremembi regeneriramo prizadeti prizor, ne celotne knjižnice.
Prvi sklop: prijava, izbira podjetja, nadzorna plošča, prejeti račun, izdani račun, pregled zalog. Javna objava šele po potrditvi dejanskih funkcij.

## MARKETING — NEXT56–59
Smer: Manj administracije. Več poslovanja. / Celotno podjetje. En sistem.
Enotna tipografija, logotip, barvni sistem, UI posnetki, modularne predloge. Tisk: A4/A5, brošura, plakat, CMYK 300 dpi, ustrezen ICC in 3 mm vsebinsko podaljšan bleed, če tiskarna ne zahteva drugače. Digital: 1080x1080, 1080x1350, 1080x1920, 1200x628, spletne pasice, kratki videi. Izvorne predloge in različice ločeno od aplikacijske izdaje.
Ciljne skupine: MSP, računovodski servisi, trgovina, proizvodnja. Trditve v oglasih samo za preverjeno razpoložljive funkcije. Javna kampanja po QA in odobritvi cen, licenc, podpore in pravnih dokumentov.

## Vrstni red
1. NEXT46A/B in testni dokaz; brez odpiranja javne prijave.
2. NEXT52: popis odvisnosti in evidence testov; nato selektivni CI in ločeni vsebinski kanali.
3. NEXT53: read-only master pilot.
4. NEXT47 in NEXT49/50 vzporedno po odvisnostih.
5. Academy in marketing vzporedno po potrjenih UI pogodbah.
6. NEXT51, licence, podpora in tržni GO/NO-GO.

## Aktivni vrstni red 4.0
Uporabnik je potrdil [MASTER_PLAN_V4.md](MASTER_PLAN_V4.md) 13. 12. 2026. Academy standard je [ACADEMY_RELEASE_STANDARD_V4.md](ACADEMY_RELEASE_STANDARD_V4.md); pomoč nastaja sproti, ne šele v fazi 5. Hiper M ostaja edino ciljno spletno gostovanje, Vercel ni potreben.