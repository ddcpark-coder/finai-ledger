# FinAI 1.0 – ocena preostalih ciklov, 8. 12. 2026

Izhodišče: PR #306 združen, oba CI uspešna in zasebni API deployment potrjen. Novi finančni demo je kandidat, CI ni potrjen. Paketi 01–04 imajo delne sintetične dokaze; niso sprejeti kot produkcijsko zaključeni. Paketi 05–20 (16 večjih paketov) ostanejo v načrtu. Dosedanja ocena 20–24 večjih faz ni ocena števila NN. 

## Ocena po sprejemu trenutnega kandidata
Operativna, okvirna ocena števila združenih razvojnih ciklov do prve celovite stabilne testne izdaje 1.0, s sintetičnimi podatki. Cikel pomeni smiselno združeno implementacijo in sprejem dokazov; lahko vključuje več PR. En NN ni zagotovilo enega zaključenega cikla.

| Sklop | Cikli |
|---|---:|
| Paketi 05–07: osnovna sredstva, potni stroški, kadri/plače | 6–9 |
| Paketi 08–12: CRM, prodaja/nabava/DMS, proizvodnja, integracije, analitika | 10–15 |
| Paketi 13–16: Windows, Mobile in sinhronizacija | 8–12 |
| Paketi 17–20: Master, Academy, RC in izdaja | 6–9 |
| Preostale povezave in sprejemne kontrole paketov 01–04 | 5–8 |
| Skupaj | 35–53 |

Za planiranje zaokroženo 35–55 ciklov; orientacijska sredina 45. To ni časovni rok, verjetnost uspeha ali zagotovljen obseg. Ocena ni rezultat neodvisnega pregleda celotne kode in se lahko bistveno poveča pri zahtevah trajnega integriranega knjiženja, platformni enakovrednosti, zakonskih formatih, plačah ali varnostnem QA. Po vsakem večjem paketu oceniti preostanek glede na dejanske sprejemne dokaze.

## Merilo stabilnosti
Integrirane funkcije (ne le ločena in-memory jedra ali lokalni demo), trajni testni podatki, preverjene poslovne verige, ponovljiv namestitveni paket in obnova, izolacija podjetij, revizijska sled, ključni računovodski end-to-end scenariji, WEB/Windows/Mobile sprejem v potrjenem obsegu. Ni potrjene pripravljenosti na uporabo realnih podatkov ali javno produkcijo. Za dejanski GO ostajajo obvezni neodvisni računovodski in varnostni QA, aktualne uradne davčne/bančne specifikacije, šifriranje, preverjena obnova, infrastruktura in izrecna odobritev. Za komercialni GO ni zanesljive dodatne številčne ocene, dokler ti dokazi niso zbrani. 

## Pospešitev
Združevati povezane funkcije, prioriteta integriranih vertikalnih poslovnih tokov pred novimi nepovezanimi demo jedri; izvajati ciljne teste in nujne kritične odvisnosti, ne ponavljati že veljavnih dokazov. Varnostnih kontrol ne izključevati. Ročni poseg samo pri dejanskih blokadah, odobritvah ali fizičnih/platformnih sprejemnih korakih.
