# Paket 07/20 – kadri, čas in kontrolni obračun (prvi kandidat)

Čista sintetična mesečna kontrola v SyntheticPayrollControl. Za vsako deklarirano sintetično podjetje in zaposlenega zahteva točno en zapis za vsak koledarski dan meseca. Redne minute, plačane in neplačane odsotnosti morajo skupaj ustrezati deklariranemu razporedu; nadure so ločene. Razpored in nadure skupaj ne smejo preseči 1440 minut na dan. Podvojeni, manjkajoči, tuji in napačno tipizirani zapisi se zavrnejo.

Bruto ilustracija: redne minute + plačane odsotnosti, pomnoženo z deklarirano urno tarifo; nadure z deklariranim faktorjem. Celoštevilska aritmetika v centih, zaokrožitev na ravni mesečne komponente. Kanonični SHA-256 veže vhodne podatke, rezultate in omejitve. Snapshot ni podpis ali dokaz pristnosti.

To ni zakonski obračun plač ali evidenca po predpisih. Ni shranjevanja, dejanske avtentikacije, odobritev, osebnih podatkov, prispevkov, dohodnine, neto plače, REK-O, knjiženja, nakazil ali migracij. Deklarirane sintetične identitete niso nadomestilo za strežniško izolacijo. Naslednji korak: povezava z avtoriziranimi QA kadrovskimi evidencami in neodvisno odobritvijo, uskladitev temeljnic ter prikaz vmesnika. Zakonske izračune in izvoz ločeno preveriti z aktualnimi uradnimi specifikacijami in računovodskim QA.

Ciljni PHPUnit: natančen izračun, zaokrožitev, stabilnost snapshot, zavrnitev nepopolnih, podvojenih, tujih in neveljavnih vrstic. Združitev šele po CI na točnem SHA.
