# Academy – standard 4.0
Potrjen razvojni proces 13. 12. 2026. Navodilo je del vsake funkcionalne izdaje, ne šele končne faze 5.
- Stabilni help ID: FINAI.<modul>.<postopek>. Jezik sl-SI; prevodi šele po potrditvi izvornega besedila.
- Obvezna polja: namen, platforma, zahtevani modul, dovoljenja, predpogoji, koraki, pričakovani rezultat, napake, omejitve, revizija in dokaz prevzema.
- Statusi: DRAFT (še ni potrjeno), QA-VERIFIED (sintetično), USER-VERIFIED (dejanski UI), RELEASED (potrjen obseg). Testni API/CLI ni uporabniški UI.
- Zajem dejanskega UI s sintetičnimi podatki; stabilni help ID v kontekstni pomoči; kratko 15–30 s za funkcijo, 30–90 s za tok; podnapisi/prepis in različica. PDF iz istega vira. Video ni pogoj za merge backend popravka; manjka, dokler ni preverjen UI.
- Dokumentacija se pregleda ob spremembi funkcije, ne ponovno generira celotna knjižnica. Pred dejansko objavo uporabniku preveri pravilnost zaslona in pravic.
## Register začetnih navodil
| Help ID | Dokument | Status |
|---|---|---|
| FINAI.B08.MRP.PURCHASE | academy/v4-mrp-purchase-qa.md | QA-VERIFIED R85; UI še ni integriran |
| FINAI.B07.LOT.DOCUMENT | academy/v4-lot-document-qa.md | QA-VERIFIED R86.1; UI še ni integriran |
| FINAI.B08.QUALITY.RELEASE | academy/v4-quality-release-qa.md | QA-VERIFIED R84; UI še ni integriran |
Obstoječa navodila R31–R82 ostanejo; migracija help ID po relevantnih poslovnih izdajah, ne množično preimenovanje.

| FINAI.B07.LOT.VALUE | academy/v4-lot-valuation-qa.md | DRAFT R87; CI in UI še nista potrjena |
