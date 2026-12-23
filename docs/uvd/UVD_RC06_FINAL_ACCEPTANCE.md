# Universal Visual Designer V1.0 — RC06 FINAL ACCEPTANCE

> **Status:** `4.4.0-rc06` — **nepodpisani razvojni Windows paketi (`STANDARD`, `FULL OFFLINE`)**. Ne združujte v `main` brez neodvisnega tehničnega prevzema.

## 1. Novosti RC06 (A01–A06)
- **A01 — Življenjski cikel seje in `FileSystemWatcher` (`desktop/windows/MainWindow.cs`):**
  - Dinamična zamenjava `FileSystemWatcher` ob vsaki menjavi uporabnika/podjetja (`SessionChanged`).
  - Števec epohe `activeSessionEpoch` zavrne zastarele dogodke prejšnje seje.
  - Ob odjavi (`!id.Authenticated`) se vmesnik takoj ponastavi na varne privzete nastavitve.
  - Ob zaprtju okna (`FormClosed`) se odjavi `SessionChanged` in sprosti `activeWatcher`.
- **A02 — Eksplicitni preverjevalnik Mode B:** `MainWindow.cs` posreduje `verifySystemAuthority` v `UvdRuntimeApplier.ApplySafe` (zahteva `Mode == "B"`, `TenantId`, `PublisherPermission == "uvd.publish"`, `SourceKind == "trusted-system-distribution"`, neprazen `PublishedBy`). SHA-256 zagotavlja integriteto, **ne** PKI avtentičnosti izdajatelja.
- **A03/A04 — Varnostna sanacija migracij (`configMigration.mjs`):** rekurzivno odstrani prepovedane poslovne/izvršljive ključe (`checked`, `value`, `onClick`, `amount`, `eval` ...) iz starejših profilov pred zaključkom migracije v `4.3.0`.
- **A05/A06 — Comment-safe React discovery (`componentDiscovery.mjs`):** izloči enovrstične in večvrstične komentarje pred analizo izvoženih komponent in `data-uvd-slot` atributov. (Polni Roslyn `Microsoft.CodeAnalysis.CSharp` in TypeScript compiler AST ostajata načrtovani nadgradnji ob odobritvi novih NuGet/npm paketov.)

## 2. Varno zaporedje združevanja PR #450 → #458
1. **PR #450** (`docs/uvd-v41-foundation` → `main`) — arhitektura in dokumentacijska osnova.
2. **PR #451** (`feature/uvd-sp01-core-studio` → `main`) — VD-SP01 core studio.
3. **PR #452** (`feature/uvd-sp02-advanced-engine` → PR #451) — profili, zaklepi, revizije, audit.
4. **PR #453** (`feature/uvd-sp03-advanced-designer` → PR #452) — napredni Designer `/uvd/designer/`.
5. **PR #454** (`feature/uvd-sp04-windows-app` → PR #453) — samostojni `FinAI.UvdStudio` in installerji.
6. **PR #455** (`feature/uvd-sp05-universal` → PR #454) — univerzalni profili in Roslyn PoC.
7. **PR #456** (`feature/uvd-rc02-profile-manager` → PR #455) — RC02 upravljalnik profilov.
8. **PR #457** (`feature/uvd-rc03-implementation-engine` → PR #456) — RC03/RC03.1 načini A/B/C in realna integracija FinAI.
9. **PR #458** (`feature/uvd-rc04-multi-project` → PR #457) — RC04/RC05/RC06 multi-project, SEC09–SEC22, RC06 paketi.

## 3. Odprti prevzemni pogoji (ne označeni kot PASS)
- Fizični Windows QA (DPI 100 %, 125 %, 150 %, 200 %, več zaslonov, živ preklop med `FinAI.UvdStudio.exe` in `EIntegrator.Desktop.exe`).
- Code-signing certifikat za podpisana paketa `STANDARD` in `FULL OFFLINE`.
- Strežniški tenant-scoped API za centralno distribucijo **Mode B** in PKI podpis sistemskih manifestov.
- Omejen GitHub write token za samodejno odpiranje PR v **Mode C** (`blocked_no_scoped_token`).
- Polna zamenjava regex discovery z uradnima `Microsoft.CodeAnalysis.CSharp` (NuGet) in TypeScript Compiler AST (npm) ob izrecni odobritvi novih odvisnosti.
