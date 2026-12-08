# R50 – paket 09: prodaja, nabava in DMS

Paket 08 sprejet: PR #323, oba zaključna CI uspešna, merge e00eafdc2500ecf2c9acc6edec42ea3239dfba54. Sprejetih 8/20 sintetičnih paketov, ne komercialna pripravljenost. R50 kandidat.

## Ponovna uporaba obstoječega jedra
SyntheticCommercialDocumentChain že obvladuje ponudbe, predračune, naročila, dobavnice in nabavna naročila; obstoječe povezave za delne dobave, račune in vrednotenje zalog ostanejo. SyntheticDocumentVault že šifrira vsebino. R50 združi preverjeni izvor izdanega prodajnega/nabavnega naročila in dobavnice s šifrirano arhivsko evidenco. Generira deterministično enostransko sintetično PDF kontrolno potrdilo (ID, vrsta, hash izvora, število postavk in točni zneski v centih), ne izvirnega pravnega dokumenta, ne podpisanega računa. Brez poljubnega nalaganja ali pošiljanja. Preveri izvor pri predogledu, zapisu in branju. En zapis na dokument; ponovitev z istim posnetkom vrne obstoječi zapis; sprememba izvora ali metapodatkov zavrne dostop. Dva revizijska dogodka in preverjanje dešifrirane vsebine.

Pravice: obstoječi orders.read/procurement.read za branje, dodatni orders.write/procurement.write za arhiviranje, članstvo in obstoječi MFA. Novi rezervirani namespace synthetic-archive- ni dostopen prek splošnih store/read/listMetadata metod. Izključno local/testing in obstoječi strogi CRM QA SQLite gate; obe obstoječi zastavici za vault in commercial chain. Ni nove migracije ali HTTP poti. Obstoječi testni ključ ni produkcijski ključ; šifriranje celotne baze, rotacija ključev, obnovitev, nespremenljivost pred privilegiranim skrbnikom in dejanski dokumenti niso potrjeni. Ciljni test treh vrst dokumentov, zastarel posnetek, osnutek, tuje podjetje, read-only član, generični obvoz, podvajanje in sprememba vira/metapodatkov. CI še ni potrjen.

## Merila paketa 09 (predlagana razdelitev)
1. Izvorno vezan arhiv prodajnih in nabavnih dokumentov (R50 kandidat).
2. Vezan arhiv ponudb/predračunov in računov, verzije in sledljivost.
3. Avansi, dobropisi/vračila in periodični računi z izvorno kontrolo.
4. Nabavni tok in uskladitev obveznosti, prejemov ter dobaviteljev.
5. Varovani API, uporabniški prikaz in integrirani sintetični sprejem.

Obseg meril je delovna razdelitev, ni nova pravna ali produkcijska odobritev. Obstoječe potrjene dokaze iz prejšnjih ciklov ponovno uporabi; ne podvajaj poslovnega jedra. Laškoteka, STNG in skupni račun nedotaknjeni.
