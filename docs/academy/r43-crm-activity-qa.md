# Paket 08/20 – CRM aktivnosti in roki (QA)

Obstoječi CRM 360 že podpira sintetični prodajni lijak, kontakte, aktivnosti in lokalne osnutke ponudb/naročil. Ločeno obstaja varovan testni strežniški tok komercialnih dokumentov. Ne ustvarjamo novega vzporednega CRM modela.

Dodani so roki aktivnosti, dnevni pregled po referenčnem demo datumu (zamujeno, danes, prihodnje, brez roka, zaključeno), sprememba roka, izrecen zaključek aktivnosti, različica zapisa in revizijski dogodki v obstoječi pomnilniški seji. Zaključene aktivnosti so nespremenljive. Izbor kartice je omejen na filtrirane priložnosti. Testi preverijo koledarske datume, različice, podjetje, zaključek in razvrščanje.

Ni trajne hrambe, pošiljanja, koledarske sinhronizacije, obvestil ali dejanskih podatkov. Naslednji prioritetni sklop: izvorno vezan prehod priložnosti v obstoječi varovani komercialni tok ter trajne sintetične evidence. Uporabniški prikaz ni dokaz produkcijske integracije. Pred združitvijo obvezni CI na točnem SHA.
