# Prehod na preverjeni postopek za API

Kandidat za namensko okolje FinAI. Postopek je omejen na zgodovinsko izdajo #409 iz preverjenega artefakta 17058633833, shemo 27 in bajtno enako avtomatizacijo V2. Ne spremeni ključev, pravic SSH, SQL sheme, aktivnega kazalca aplikacije ali drugih projektov.

## Predpogoji

Preveri pristnost izvedbenih datotek proti pregledanemu commitu in neodvisno pridobljeni kontrolni vsoti. Kontrolna vsota v samem paketu ne dokazuje avtorstva. Uporabi samo predhodno potrjeno namensko operatersko sejo einteg86 in preverjene zasebne poti. Prek obstoječega omejenega ključa ni dostopa do lupine. Brez dodatnega preverjanja ni dovoljeno prenašati ali nameščati datotek na gostovanje.

V izoliranem operaterskem okolju program finai-guarded-upgrade.py pričakuje ob sebi preverjeni finai-install-schema27-automation.py. Slednji zagotavlja obstoječe kontrole in povrnitev. Njegov samostojni zastareli namestitveni tok se ne uporablja. Vhod je notranji guarded-v3.zip. Zagon zahteva Python v izoliranem načinu brez pisanja predpomnilnika. Način --verify je samo za branje, --install ponovi vse pogoje pred preklopom. CI izvaja le --build in sintetične teste. Vsaka razlika v pričakovanem osnovnem stanju ustavi prehod.

## Prevzem in povrnitev

Pred prvim pisanjem se preverijo sistemska identiteta, lastništvo, CageFS, zaklep, obstoječi mehanizem, kontrolne vsote, obnovitvena pot, aktivna izdaja, omejeni SQL dostop, spletne poti in HTTPS. V3 ostane ločena od V2. Prejšnja vstopna datoteka se preverjeno shrani v namensko mapo za obnovo. Preklop uporablja atomarno zamenjavo. Ob neuspešni neposredni kontroli se povrne prejšnja datoteka. Prekinjenega pisanja ali nepričakovanih datotek ni dovoljeno slepo prepisati.

Po uspešnem preklopu posebej preveri omejeno operacijo finai:api:status:v1. Potrebni so FINAI_API_STAGE_GUARD=db-recovery-v1, pričakovani commit in SHA256 aktivnega arhiva. Če potrditev manjka, ne objavljaj izdaje. Dejanska strežniška povrnitev, fizični testi in podpisani univerzalni RapidUpdate ostajajo odprti. Uspešno preverjanje lokalnega paketa ni dovoljenje za javno objavo.
