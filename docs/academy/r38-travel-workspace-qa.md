# Paket 06/20 – potni nalogi in obračuni: uporabniški prikaz (QA)

## Povezovanje
Pri znanem odobrenem potnem nalogu skupna storitev SyntheticTravelClaims::submit atomarno zapiše povezavo claim_id in revizijski dokaz, tudi ob neposredni oddaji obračuna. SyntheticTravelOrders::claim uporablja isto storitev in preverja povezavo namesto podvajanja zapisov. Replay in nadaljnja odobritev oziroma uskladitev preverjajo povezavo ter audit. Manjkajoča povezava se zavrne. Starejši samostojni obračuni brez obstoječega naloga ostanejo podprti v QA; to ni dokončna produkcijska politika obveznih potnih nalogov. Ciljni test vključuje neposredno oddajo, replay in poškodovano povezavo.

## WEB
Knjiženje → Potni nalogi → Nalogi / Obračuni / Poravnave. Lokalna simulacija z izračunom kilometrine, dnevnic, dodatkov in predplačila, kontrola proračuna in razdalje. Zaporedje osnutek → zahteva → odobritev ali zavrnitev → obračun → odobritev obračuna → simulirano ujemanje temeljnice → simulirana poravnava. Vrednosti se po oddaji zaklenejo; ponastavitev vrne demo. Referenca, namen in datumi so ilustrativni; spreminjanje dni je računski scenarij, ne koledarska evidenca. Nobena odobritev ni dejanska, podatki se ne shranijo in niso povezani z API. Tarife so izmišljene. Node testi izračuna in prehodov, skupna navigacijska regresija in spletna gradnja v CI. Vizualni sprejem ostaja odprt.

Ni novih strežniških migracij, dejanskih plačil, resničnih dokazil ali podatkov. Pred produkcijo so potrebni avtorizirani trajni model, pravila tarif, priponke, dejanska časovna sled, popravki in preklici. Naslednji paket 07: kadri, evidence delovnega časa, odsotnosti in kontrolni obračun plač. Zakonske obračune implementirati šele ob preverjenih aktualnih specifikacijah.
