# Evidenca sprememb: UVD V4.1 RC01 → RC02

Datum: 2026-12-21 · Veja: `feature/uvd-rc02-profile-manager` (iz `d943d6610c01fbdf2f99763395e1f0cfce12669c`)

## Novosti (PM01–PM07)
- **PM01 (Profile Manager):** stalna orodna vrstica in modalni upravljalnik (aktivni profil, nov, shrani, shrani kot, naloži, podvoji, preimenuj, izbriši, privzeti, iskanje/razvrščanje, opozorilo ob neshranjenih spremembah, samodejno shranjevanje, brez umetne omejitve števila profilov).
- **PM02 (Celovito shranjevanje):** celoten `LayoutNode`, navigacija, orodne vrstice, obrazci, zasloni, nastavitve naprav/ločljivosti, dovoljene WinForms kontrole, združljivost RC01.
- **PM03 (Hierarhija in izolacija):** združena popravljena veja VD-SP02 (`1945314` — neponareljiv `createVerifiedHostContext`), izolacija podjetij/uporabnikov, oznaka izvora podedovanih nastavitev (`inheritedFrom`).
- **PM04 (Zgodovina in obnovitev):** nespremenljive revizije, optimistična kontrola revizij (OCC), Diff predogled, obnovitev starejše različice, atomsko shranjevanje (`tmp` + zamenjava + `last-valid` kopija).
- **PM05 (Prenosljivi profili):** verzioniran format `.uvdprofile` (`uvd-profile-v1`) in zbirka (`.uvdprofile.bundle.json`), predogled uvoza, kontrolna vsota, migracija RC01.
- **PM06 (Knjižnica predlog):** 7 začetnih sintetičnih predlog (Privzeti, Računovodstvo, Vodstvo, Komerciala, Proizvodnja, Minimalistični, Napredni analitični).
- **PM07 (Splet + Windows):** integracija v `/uvd/` (`ProfileManagerBar.jsx`) in v samostojni Windows `FinAI.UvdStudio.exe` (`ProfileStore.cs` + orodna vrstica v `MainForm.cs`).
- **Paketi RC02:** `FinAI-UVD-Studio-RC02-STANDARD-win-x64-unsigned.exe`, `FinAI-UVD-Studio-RC02-FULL-OFFLINE-win-x64-unsigned.exe`, `SHA256SUMS.txt`.
