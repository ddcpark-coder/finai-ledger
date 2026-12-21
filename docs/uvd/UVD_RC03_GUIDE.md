# FinAI UVD V4.1 RC03 — Universal Implementation Engine Guide

## 1. Pregled

**Implementation Center** (`/uvd/implementation/` na spletu in gumb `Aktiviraj v FinAI (A)` v `FinAI.UvdStudio.exe`) povezuje profile iz RC02 z dejanskimi zasloni FinAI brez spreminjanja poslovne logike, računovodskih izračunov, validacije ali uporabniških pravic.

## 2. Trije načini implementacije

### Način A — Osebna implementacija (Personal)
- Takojšnja lokalna aktivacija profila za izbrani zaslon (`finai.screen.issued_invoices`, `finai.windows.main_window`, `finai.screen.uvd_studio`).
- Brez ponovne namestitve aplikacije.
- Trajno shranjevanje po podjetju (`tenantId`) in zaslonu (`screenId`).
- Varnostna kopija `:last-valid` in varen povratek prek Rollback Center.
- Na Windows `FinAI.UvdStudio.exe` atomsko zapiše `%LocalAppData%\e-integrator\UvdStudio\runtime-windows.json`.

### Način B — Sistemska implementacija (System)
- Nadzorovana aktivacija z obveznim dovoljenjem `uvd.publish` (deny-by-default).
- Upošteva hierarhijo `SYSTEM → TENANT → ROLE → USER` in zaupanja vredne sistemske zaklepe (`TrustedLockRegistry`).
- Atomska aktivacija, revizijska sled (`auditLog`) in povrnitev (`uvd.rollback`).

### Način C — Razvojna implementacija (Development)
- Dovoli izključno registriran repozitorij (`ddcpark-coder/finai-ledger`) in dovoljene poti (`app/uvd/`, `app/issued/`, `desktop/windows/`, `desktop/uvd-studio/`, `docs/uvd/`).
- Zavrača `..` prečkanje poti in neveljavne `baseCommit` SHA vrednosti.
- Pripravi deterministični paket `uvd-dev-bundle-v1` s hash kontrolno vrednostjo (`digest`) in predlagano vejo `uvd-impl/<hash>`.
- **Pošteno poročanje blokade:** Če ni nastavljen namenski omejen GitHub write token, vrne `githubWriteStatus: "blocked_no_scoped_token"`. Nikoli ne simulira uspešnega zapisa na GitHub.
- `autoProductionDeploy` je vedno `false`.

## 3. Pretvorba profilov (A ↔ B ↔ C)

Funkcija `convertProfileMode` varno kopira `LayoutNode`, validira strukturo in ohrani sled izvora (`inheritedFrom`), pri čemer je `grantsAdditionalPermissions` vedno `false`.

## 4. Dejanska integracija FinAI (adapterji)

| Platforma | Zaslon | Datoteka | Adapter |
| --- | --- | --- | --- |
| WEB | Izdani računi | `app/issued/IssuedInvoicesWorkspace.jsx` | `app/uvd/im/runtimeConfigAdapter.mjs` (`loadActiveScreenPresentation`) |
| Windows | Glavno okno | `desktop/windows/MainWindow.cs` | `desktop/windows/UvdRuntimeApplier.cs` (`ApplySafe`) |

Oba adapterja spreminjata **izključno predstavitveni sloj** (gostota, poudarek, vidnost vrstice toka / predogleda oziroma oznake/statusa). Če konfiguracije ni ali je poškodovana, se samodejno uporabijo privzete varne nastavitve.

## 5. Znane omejitve in odprte blokade

- **Nepodpisani Windows namestitveni paketi:** `STANDARD` in `FULL OFFLINE` sta razvojni nepodpisani izdaji.
- **Fizični Windows QA:** V tem Linux oblačnem okolju ni fizičnega namizja Windows / WebView2 Runtime za vizualno preverjanje DPI 125 % / 150 %.
- **Mode C samodejno odpiranje PR:** Zahteva namenski omejen GitHub App/token z najmanjšimi privilegiji; brez njega deluje samo varna priprava paketa (`blocked_no_scoped_token`).
- **Centralna strežniška distribucija Mode B:** Trenutno uporablja lokalni adapter za shranjevanje (demo/offline); strežniški tenant-scoped API še ni povezan.
