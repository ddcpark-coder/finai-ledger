# FinAI Universal Visual Designer V4.1 — RC01 Release Guide

Datum: 2026-12-21 · Stanje: **Kandidat za izdajo (RC01, nepodpisana razvojna izdaja, sintetični podatki)**.

## 1. Vključeni paketi in vrstni red ročne združitve v `main`

1. **PR #450** (`docs/uvd-v41-foundation`) — arhitektura UVD V4.1, ADR-001–010, funkcionalni register
2. **PR #451** (`feature/uvd-sp01-core-studio`) — kanonični `LayoutNode`, JSON Schema Draft 2020-12, prvi urejevalnik `/uvd/`, Playwright QA + posnetki zaslona
3. **PR #452** (`feature/uvd-sp02-advanced-engine`) — profili `system → tenant → role → user`, neponareljiv `hostContext`, deny-by-default, zaklepi, OCC, zamrznjena zgodovina, Design Linter, audit sled
4. **PR #453** (`feature/uvd-sp03-advanced-designer`) — `flex`/`split`/`dock`/`tabs`/`bounded-absolute`, meniji, obrazci, zasloni, Analyst mode, Discovery Engine, Visual Diff, `Ctrl+K`, `/uvd/designer/`
5. **PR #454** (`feature/uvd-sp04-windows-app`) — izolirana samostojna Windows aplikacija `desktop/uvd-studio/`, DPAPI + **prenosljiva AES-256-GCM varnostna kopija** (`PortableConfigBackup.cs`), `STANDARD` in `FULL OFFLINE` nepodpisana namestitvena paketa + `SHA256SUMS.txt`
6. **PR #455** (`feature/uvd-sp05-universal`) — sintetični univerzalni projektni profili, izolirani adapterji, Web + Windows Discovery, migracije, GitHub dry-run manifest, deterministični AI pomočnik za osnutke (`liveAiConnected: false`), večdimenzionalni pivot

## 2. Namestitveni paketi in preverjanje SHA256 (GitHub Actions artifacts)

Workflow: `.github/workflows/uvd-sp04-windows-build.yml` (`windows-latest`):
- **`finai-uvd-studio-RC01-STANDARD-unsigned-win-x64`**: uporablja obstoječi Microsoft Edge WebView2 Runtime na računalniku.
- **`finai-uvd-studio-RC01-FULL-OFFLINE-unsigned-win-x64`**: vključuje `MicrosoftEdgeWebView2RuntimeInstallerX64.exe` za čiste offline naprave.
- **`finai-uvd-studio-RC01-SHA256SUMS`**: kontrolne vsote SHA256 obeh datotek.

Preverjanje v PowerShell pred namestitvijo:
```powershell
Get-FileHash .\FinAI-UVD-Studio-RC01-FULL-OFFLINE-win-x64-unsigned.exe -Algorithm SHA256
```

## 3. Prenosljiva šifrirana obnovitev med računalniki
- **Lokalno shranjevanje (DPAPI `CurrentUser`)** v `EncryptedConfigStore.cs` deluje hitro in brez gesla na isti napravi, vendar **ni prenosljivo med računalniki**.
- **Prenosljiva varnostna kopija (`PortableConfigBackup.cs`)** uporablja **AES-256-GCM + PBKDF2-SHA256 (310.000 iteracij)** z uporabniškim geslom (≥ 12 znakov) za varno obnovitev na drugem računalniku. Geslo se nikoli ne shranjuje na disk in ne gre v WebView2/JavaScript.

## 4. Kratek postopek fizičnega Windows QA (ročno)
1. Prenesite `FULL OFFLINE` paket in preverite SHA256 proti `SHA256SUMS.txt`.
2. Odklopite omrežno povezavo (offline) in namestite aplikacijo (brez skrbniških pravic).
3. Zaženite `FinAI.UvdStudio.exe` in potrdite prikaz `/uvd/` v WebView2 zavihku ter oznako `DEMO / SINTETIČNI PODATKI`.
4. Preklopite na zavihek `WinForms Native Adapter (PoC)`, preizkusite `Široka postavitev`, `Kompaktna postavitev`, `Skrij/prikaži tabelo` in gumb `Dogodek ohranjen`.
5. Preverite prikaz na **DPI 125 %** in **150 %** ter premik okna med dvema zaslonoma.
6. Preverite preklop teme (`svetla`/`temna`), jezika (`SL`/`EN`) in izvoz/uvoz JSON konfiguracije.

## 5. Znane omejitve in licence
- Oba Windows paketa sta **nepodpisana razvojna paketa (unsigned dev builds)** — za produkcijo je potrebno podpisovanje kode s certifikatom.
- Fizično Windows QA (DPI 125 % / 150 %, več zaslonov, čista offline naprava) v tem Linux VM še ni bilo izvedeno.
- `generateAiLayoutDraft` je **deterministični pomočnik za osnutke** (`mode: "deterministic_template"`, `liveAiConnected: false`), ne pa povezan zunanji LLM model.
- `RoslynControlAnalyzer.cs` uporablja read-only allowlist regex pogodbo; dejanska povezava na NuGet `Microsoft.CodeAnalysis.CSharp` bo dodana po odobritvi in preverjanju licenc/tranzitivnih odvisnosti.
- V VD-SP01–05 ni bila uvedena nobena nova nepreverjena npm odvisnost (kandidati RGL/TanStack/ECharts/Ajv so dokumentirani v `docs/uvd/UVD_DEPENDENCY_REVIEW.md`).
