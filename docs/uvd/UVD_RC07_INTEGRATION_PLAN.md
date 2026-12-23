# UVD V1.0 RC07 — Integration Plan (PR #450–#458 + PR #460 ↔ `main` @ `fcf5346`)

> **Status:** `4.5.0-rc07` — **nepodpisani razvojni Windows paketi (`STANDARD`, `FULL OFFLINE`)**. Brez samodejne združitve v `main`.

## 1. Novosti RC07
- **Asimetrično podpisani sistemski manifesti Mode B (`app/uvd/im/systemManifestSigner.mjs`):**
  - ECDSA P-256 + SHA-256 prek Web Crypto API (brez novih zunanjih odvisnosti).
  - Preverja identiteto izdajatelja (`issuerId` + `trustedPublicKey`), `mode === "B"`, `permission === "uvd.publish"`, `tenantId`, `projectId`, `screenId` in rok veljavnosti (`expiresAt`).
  - SHA-256 sam po sebi dokazuje le integriteto; podpis manifesta dokazuje avtentičnost izdajatelja.
  - Preverjeno s ciljnimi testi v `tests/uvd/uvd-rc07.test.mjs`.

## 2. Koordinacija z Work (`origin/main` @ `fcf5346`)
Datoteke, ki jih je spremenil Work v `f91d0a0..fcf5346`:
- `desktop/windows/EIntegrator.Desktop.csproj` *(skupna datoteka — pred združitvijo PR #458 uskladiti verzijo in `<Compile Include="..\\uvd-shared\\RuntimeIdentityProvider.cs" />`)*
- `docs/PROJECT_STATE.json` *(skupni register — pred združitvijo ročni rebase z ohranitvijo Work zapisov `SP04.16`/`SP06` in aktivnih agentov)*
- `desktop/windows/SyntheticDeliverySales.cs`, `SyntheticOrdersDialog.cs`, `OfflineInstallerUpgradeQa.cs`, `backend/*`, `app/field/*` *(brez prekrivanja z UVD ali PR #460)*

## 3. Varno zaporedje združevanja
1. **PR #460** (`feature/finai-b02-b05-dms-ledger-guard` → `main`) — popolnoma neodvisni novi moduli, **0 konfliktov** z `fcf5346`.
2. **PR #450 → #451 → #452 → #453 → #454 → #455 → #456 → #457 → #458** (ali en konsolidiran rebase PR #458 na `main` po neodvisnem pregledu).

## 4. Odprti pogoji do podpisane V1.0
- Code-signing certifikat za Windows namestitvena paketa (`STANDARD`, `FULL OFFLINE`).
- Fizični Windows QA (DPI 100/125/150/200 %, več zaslonov, živ preklop med `FinAI.UvdStudio.exe` in `EIntegrator.Desktop.exe`).
- Strežniški tenant-scoped API za centralno distribucijo Mode B z produkcijskimi PKI ključi.
- Omejen GitHub write token za samodejni PR v Mode C (`blocked_no_scoped_token`).
- Odobritev zunanjih NuGet/npm paketov za polno zamenjavo statičnega odkrivanja z `Microsoft.CodeAnalysis.CSharp` in TypeScript Compiler AST.
