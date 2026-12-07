# R3.4P – e-SLOG 2.0 XML razčlenjevanje (QA)

## Obstoječi modul in razširitev
PR #73 je dodal frontend metapodatkovni preflight (app/issued/eInvoiceReadiness.mjs); ne preverja XML. SyntheticEslogInvoice::parse je novo neodvisno računsko/strukturno jedro, brez HTTP poti ali podatkovne baze. Sprejema izključno namensko sintetično referenco SYN-ESL-n, partnerja SYN-PART-n z usklajenima sintetičnima nazivoma in postavke Synthetic item n. Ne kliče zunanjih storitev, ne ustvarja računa, ne knjiži in ne oddaja.

## Podnabor
Namespace urn:eslog:2.00, Invoice/M_INVOIC, referenci UNH/BGM se ujemata, INVOIC D01B UN, tip 380. Datumi izdaje (137), dobave (35), opcijski deklarirani davčni datum (131) in zapadlost (13) v G_SG8; veljaven koledarski datum, zapadlost ni pred izdajo. Valuta EUR, domača partnerja SE in BY, različni identiteti. 1–100 postavk, C62, količina na tri decimalke, neto cena na dva decimalna mesta, pozitivna neto osnova; natančen celoštevilski izračun in zaokrožitev postavke na cent. G_SG26, G_SG27/203, G_SG29/AAA in G_SG34 s kategorijo S, VAT, 22 %, 9,5 % ali 5 %. G_SG52: ločena osnova 125 in DDV 124 po stopnji. DDV se zaokroži na kategorijski osnovi, ne s seštevanjem zaokroženega DDV posameznih vrstic. G_SG50: obvezni 79/389/176/388/9, opcijski ničelni 260/259/113/366. Samo pozitivni običajni računi brez popustov, dodatkov, predplačil, posebnih davčnih kategorij in posebne izravnave. Rezultat je determinističen, normaliziran, SHA256, brez dejanskega uvoza.

## Varnost in kontrole
Največ 256 KiB UTF-8 XML, brez NUL, DTD, CDATA, komentarjev ali procesnih ukazov (razen omejene začetne XML deklaracije). LIBXML_NONET, LIBXML_NO_XXE kjer je na voljo, brez substitucije zunanjih entitet. Strogi dovoljeni elementi po nivojih, preverjanje namespace, kardinalnosti in atributov; zavrne nepodprte dokumentne elemente, podvojene vrstice in kategorije, neveljavne datume, neujemajoče se reference in zneske. Ne gre za XSD validator; vrstni red segmentov in celoten nabor obveznih polj standarda nista validirana. Namenska QA struktura je ožja od pravih dokumentov in ni namenjena pošiljanju.

## Viri
- EPOS, dokumentacija e-SLOG 2.0, avgust 2020, poznejša pojasnila: https://www.epos.si/eslog
- UJP, strukture: https://www.gov.si/drzavna-uprava/organi-v-sestavi/uprava-za-javna-placila/storitve/strukture-in-sifranti-za-elektronsko-izmenjavo-datotek-z-ujp/
- SAOP, razlaga struktur: https://help.proizvodnja.saop.si/help/e-racun-2-vsebina
- Dopolnilni zemljevid EN16931: https://invoicevalidator.eu/eslog-fields
Polne uradne XSD in poslovne validacije EN16931 ta izdaja ne izvaja. Pred produkcijo je treba pridobiti in pripeti preverjene različice XSD/Schematron, upoštevati aktualne zahteve in neodvisno preveriti poslovna pravila, identitete, ovojnice, podpis in dostavo. EPOS navaja novo izdajo EN 16931-1:2026; nadaljnje preslikave morajo upoštevati veljavni profil.

## Ciljni QA
Štiri postavke: 150,06 EUR neto, 26,76 EUR DDV, 176,82 EUR za plačilo; 22 % kategorija z osnovo 100,06 EUR in DDV 22,01 EUR (razlika od seštevanja po vrsticah). Preveri ponovljivost, napačno valuto, datum, tip, identiteto, količino, ceno, dvojnik, stopnjo, seštevek, nepodprt element in nevaren XML. CI pred združitvijo. officialSchemaValidated=false, postingAllowed=false, submissionAllowed=false. Brez novih migracij, pravih podatkov, dejanskega uvoza ali oddaje. Naslednji sklop: vezava na obstoječi izolirani prejeti/izdani račun in kontrolni posnetek; vzporedno uradne sheme in validacija, nato računovodski izkazi. Ročni poseg ni potreben.
