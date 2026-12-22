# FinAI UVD V4.3 RC05 — Finalization & V1.0 Readiness Notes

> **Oznaka izdaje:** `4.3.0-rc05` — **nepodpisana razvojna izdaja** (`STANDARD` in `FULL OFFLINE` Windows x64). Ni produkcijska objava.

## 1. Novosti RC04.1 + RC05
- **Mobilni popravek `ProjectManagerPanel.jsx`:** dodan `flex-shrink: 0` in `box-sizing: border-box` v `ProjectManagerPanel.jsx` in `uvd-studio.css` (odpravljen prekrivajoči `<textarea>` nad gumbom `data-uvd-rc04-analyze` na ozkih mobilnih zaslonih brez prisilnih Playwright klikov). Dodani `aria-label` atributi za boljšo dostopnost.
- **Avtenticirana Windows runtime identiteta (`RuntimeIdentityProvider.cs`):** okoljske spremenljivke (`FINAI_TENANT_ID`/`FINAI_USER_ID`) niso več obravnavane kot avtenticiran dokaz (`Authenticated: false`, `Source: "unverified-env-hint"`). Samo `RegisterAuthenticatedSession(..., verifiedByAuthHost: true)` postavi `Authenticated: true`.
- **Pair WAL `.tx` za `.json` + `.sha256`:** `ProfileToWinFormsConverter.WriteAtomic` zapiše `.tx` marker okrog atomarne zamenjave obeh datotek; `UvdRuntimeApplier.cs` zavrne nekončan zapis in samodejno pade na `.last-valid`.
- **Adapter SDK v2.0.0-rc05 (`adapterSdk.mjs`):** popolno SemVer 2.0.0 primerjanje predizdaj (`alpha.2 < alpha.10 < beta < rc.1 < release`), `requireStrictTyping` za obvezno tipizacijo vseh `allowedProps`, ter `deepFreeze` nad gnezdenimi `propSpecs`/`enumValues`.
- **Windows RC05 paketi:** `FinAI.UvdStudio.csproj`, `UvdStudio-Standard.iss`, `UvdStudio-FullOffline.iss` in `.github/workflows/uvd-sp04-windows-build.yml` posodobljeni na `4.3.0-rc05`.

## 2. Pregled pripravljenosti V1.0
- **Prenosljiva šifrirana obnova:** obstoječi `PortableConfigBackup.cs` (AES-256-GCM + PBKDF2-SHA256, 310.000 iteracij) + lokalni DPAPI ščit.
- **Pregled licenc:** brez novih obveznih komercialnih odvisnosti; uporabljeni so obstoječi FinAI paketi in standardni Web/Node/.NET API-ji.
- **Preostale zunanje odvisnosti do podpisane V1.0:**
  1. Code-signing certifikat za Windows namestitvena paketa.
  2. Strežniški tenant-scoped API za centralno distribucijo **Mode B**.
  3. Omejen GitHub write token + `verifyBaseCommit` za samodejni PR v **Mode C**.
  4. Fizični Windows QA (DPI 125 % / 150 %, živ preklop profilov).
