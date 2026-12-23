# UVD V4.1 RC02 — Navodila za upravljanje profilov (PM01–PM07)

Dostopno v spletnem urejevalniku (`/uvd/`) ter v samostojni Windows aplikaciji (`FinAI.UvdStudio.exe`).

## 1. Orodna vrstica profilov
- **Aktivni profil:** hitri izbor iz spustnega seznama brez ponovnega zagona.
- **Indikator neshranjenih sprememb:** oznaka `Neshranjeno` ob vsaki spremembi postavitve.
- **Opozorilo pri preklopu:** ob neshranjenih spremembah ponudi `Shrani in preklopi`, `Zavrzi` ali `Prekliči`.
- **Samodejno shranjevanje:** vklop/izklop v oknu `Upravljaj profile`.

## 2. Knjižnica predlog (PM06)
7 začetnih sintetičnih profilov: **Privzeti**, **Računovodstvo**, **Vodstvo**, **Komerciala**, **Proizvodnja**, **Minimalistični**, **Napredni analitični**.

## 3. Zgodovina različic in obnovitev (PM04)
Vsako shranjevanje ustvari novo nespremenljivo revizijo (optimistična kontrola revizij + atomsko shranjevanje). V zavihku `Zgodovina in Diff` lahko pregledate spremembe in obnovite katerokoli starejšo revizijo.

## 4. Prenosljivi format `.uvdprofile` (PM05)
- Izvoz posameznega profila (`.uvdprofile`, `uvd-profile-v1` s kontrolno vsoto).
- Izvoz zbirke profilov (`.uvdprofile.bundle.json`).
- Uvoz s **predogledom** pred potrditvijo in **samodejno migracijo starejših konfiguracij RC01**.
- Za prenos šifriranih nastavitev med računalniki na Windows uporabite `PortableConfigBackup.cs` (AES-256-GCM + PBKDF2-SHA256).

## 5. Varnost in hierarhija (PM03)
- Hierarhija `SYSTEM → TENANT → ROLE → USER`, izolacija podjetij in uporabnikov, neponareljiv `hostContext` in zaupanja vredni zaklepi.
- Nadgradnja RC01 → RC02 **ne izbriše** obstoječih uporabniških nastavitev.
