# R3.4O – KIR/KPR: preslikava denarnih polj (QA)

## Obseg
SyntheticKirKprMapping ponovno prebere avtorizirano, usklajeno kontrolno obdobje prek SyntheticVatReturnControl. Podprte sintetične domače dobave in nabave, dobropisi, samoobdavčitev in deklarirane EU izhodne dobave. Preslikava v posamezne denarne oznake KIR/KPR; ni izdelava uradne datoteke. Vir ostane sledljiv po smeri, računu in temeljnici.

| Dogodek | KIR | KPR |
|---|---|---|
| Domači izdani račun | P7; P14/15/16 | – |
| Domači prejeti račun | – | P8; P17; P18/19/20 |
| EU izhodno blago/storitve | P10 | – |
| EU pridobitev blaga | P17/19/21 | P10; P17; P18/19/20 |
| EU prejete storitve | P18/20/22 | P11; P17; P18/19/20 |
| Domača samoobdavčitev prejemnika | P23/24/25 | P9; P17; P18/19/20 |

V navedeni testni pogodbi se za samoobdavčitev uporablja isto deklarirano obdobje obračuna in odbitka. Pri odbitku/obračunu po stopnjah je vrstni red 22 %, 9,5 %, 5 %. P17 v KPR je neodbitni DDV. Znesek zaračunanega domačega vhodnega DDV je redundantna kontrola, ne dodatno polje: preveri se njegova razdelitev na odbitni in neodbitni DDV. Samoobdavčitev je pravilno prikazana v obeh knjigah; v KIR z davkom in v KPR z osnovo in delitvijo odbitka. EU dobave blaga/storitev imajo skupno polje P10 v KIR, ločen RP-O ostane v registru. Podprti negativni dobropisi ohranijo predznak.

## Kontrole in izvoz
Vsaka podprta semantična oznaka mora imeti znano preslikavo ali izrecno redundantno vlogo. Kontrola sledljivosti po vrsticah, vsote po knjigi in polju, primerjava z neodvisnimi vsotami kontrolnega DDV, ponovno preverjanje neto obveznosti. Celoštevilski centi, točen decimalni prikaz z dvema mestoma in omejitev posameznega denarnega polja po JSON shemi (-5 milijard EUR, +5 milijard EUR, izključujoče). IzvozQaJson zahteva svež SHA256. QA ovoj NOT_FOR_SUBMISSION in decimalni nizi so namenoma nezdružljivi z uradnim formatom; brez Glava, TaxPayerID ali uradne dokumentne metapodatkovne strukture. officialSchemaValidated=false, monetarySubsetOnly=true, completeReturn=false, submissionAllowed=false. Celotna shema ni validirana.

## Viri preverjeni 7. 12. 2026
- Uradna JSON shema: https://edavki.durs.si/Documents/Schemas/DDV_KIR_KPR_1.json (denarni tipi, obvezna polja, omejitve).
- FURS: https://www.fu.gov.si/fileadmin/Internet/Davki_in_druge_dajatve/Podrocja/Davek_na_dodano_vrednost/Opis/Navodila_za_vpogled_in_preverjanje_evidenc_obracunanega_DDV_in_odbitka_DDV_v_eDavkih.pdf (str. 4, kontrole P7, P14–16, P8–11 in P18–20).
- FURS vprašanja 1.32–1.33 z dne 20. 5. 2025, kopija: https://www.piramida-lj.si/media/uploads/documents/19-06-25_17-27-15_Kratka_vprasanja_in_odgovori_Evidenca_obracunanega_DDV_in_Evidenca_odbitka_DDV.pdf (samoobdavčitev v obeh knjigah).
- Dopolnilna tabelarična preslikava: https://www.bass.si/wp-content/uploads/DDV_O_Navodila-za-oddajo-knjige-racunov-z-rocnimi-popravki.pdf (str. 7) in https://accbox.net/wp-content/uploads/2025/10/Evidenca-obracunanega-DDV-in-odbitka-DDV-KIR-in-KPR-navodila-v2.pdf (str. 4).
- Uradni DOC in ZIP s primeri na FURS sta bila nedostopna prek brskalniškega dostopa. Pred produkcijo je obvezna dodatna verifikacija aktualne celotne specifikacije, polj, pravnih pogojev, posebnih vrst, datuma prejema, identifikatorjev in uradna validacija.

## Ciljni QA
Mešani scenarij: KIR P7 100 EUR, P10 380 EUR, P14 22 EUR, P17 22 EUR; KPR P10 100 EUR, P17 11 EUR, P18 11 EUR; neto 33 EUR. Testi preverijo izvor, negativne popravke, decimalni zapis, ponovljivost, nedovoljene pravice in zastarel hash. CI pred združitvijo. Brez novih migracij, dejanskega knjiženja, javnega API/UI, resničnih podatkov ali oddaje FURS. Naslednji sklop: uradni podatkovni pogoji in validacija, e-SLOG oziroma neodvisni računovodski izkazi, če uradni viri ostanejo nedostopni. Ročni poseg ni potreben za trenutni QA.
