# FinAI NEXT45 — prikaz dosegljivosti API

Na `https://app.e-integrator.si` demonstracijska aplikacija enkrat ob odprtju anonimno preveri izključno `https://api.e-integrator.si/api/readiness`. Zahteva je samo za branje, brez piškotkov in z osemsekundno omejitvijo. Drugje, vključno z razvojnimi predogledi, se zahteva ne pošlje.

Pozitiven odziv potrdi samo, da je API vrnil `database-reachable`; ne potrdi prijave, uporabniških pravic, strežniškega shranjevanja, pravilnosti računovodstva ali pripravljenosti za resnične podatke. Delovni prostor je še naprej demonstracijski in prijava ostane zaprta do dokončanega varnostnega QA.

Preverjanje: `node --test tests/finaiApiReadiness.test.mjs` in CI gradnja statične aplikacije. Dejansko delovanje je potrjeno šele po namestitvi preverjene statične izdaje in preizkusu v brskalniku na namenskem FinAI gostovanju.
