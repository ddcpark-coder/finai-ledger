# FinAI UVD V4.2 RC04 — Release Notes, Migration & RC05/V1.0 Readiness

> **Oznaka izdaje:** `4.2.0-rc04` — **razvojna izdaja (nepodpisani Windows paketi)**. Ni končni produkcijski release kandidat.

## 1. Povzetek sprememb (RC03.1 → RC04)
- **RC03.2 Final Acceptance:** odstranjeni fiksni identiteti iz `MainWindow.cs` / `MainForm.cs` (`RuntimeIdentityProvider.cs`), obvezno sidecar `.sha256` preverjanje (SEC10), atomarna povrnitev (`.rollback.tmp`), prepoved `Checked` in `TextBox.Text` (SEC11), popolna pred-validacija + obnovitev posnetkov vseh kontrol (SEC12), strogo preverjanje izvora/pooblastil Mode B (SEC13).
- **RC04 Universal Multi-Project Designer:** `/uvd/projects/` (`ProjectManagerPanel.jsx`), `projectManager.mjs`, `projectRegistry.mjs` (zaščita `finai-ledger`, `deepFreeze`, stroga validacija ID/platform/identitet — SEC14–SEC16), `adapterSdk.mjs` (tipizirani `propSpecs`, SemVer — SEC16–SEC18), `componentDiscovery.mjs` (React/TS), `winformsDiscovery.mjs` (WinForms/C#), `configMigration.mjs` (`4.0.0 → 4.1.0 → 4.2.0`).

## 2. Nadgradnja in migracija profilov
- Profili `4.0.0` (RC01) in `4.1.0` (RC02/RC03) se samodejno nadgradijo prek `migrateConfig(config, "4.2.0")` ob ohranitvi `LayoutNode` in oblikovalskih tokenov.
- Stare Windows datoteke `runtime-windows.json` se migrirajo izključno prek `MigrateLegacyConfigIfOwned` ob ujemajočih `TenantId`, `UserId` in `ScreenId`.
- Ob poškodovanem JSON ali manjkajočem `.sha256` se aktivira `.last-valid` ali varni privzeti način (`SafeMode`).

## 3. Fizični Windows QA (obvezen pred V1.0)
1. Namestitev `FinAI-UVD-Studio-RC04-FULL-OFFLINE-win-x64-unsigned.exe` brez internetne povezave.
2. Preverjanje skaliranja pri **125 %** in **150 %** DPI.
3. Ustvarjanje dveh različnih profilov, aktivacija prek `Aktiviraj v FinAI (A)`, potrditev živega prenosa v `EIntegrator.Desktop.exe` brez ponovnega zagona.
4. Ponovni zagon obeh aplikacij in preverjanje trajnosti ter `Povrni (A)`.
5. Preverjanje, da `win.toolbar.secureOrders` ostane viden in omogočen.

## 4. Priprava RC05 / V1.0 (ocena pripravljenosti: ~88–90 %)
- **Odvisnosti od uporabnika/infrastrukture:**
  - Code-signing certifikat za Windows pakete (`STANDARD` / `FULL OFFLINE`).
  - Strežniški tenant-scoped API za centralno distribucijo profilov **Mode B**.
  - Namenski omejen GitHub write token + `verifyBaseCommit` za samodejni PR v **Mode C**.
  - Fizični Windows testni zagon na realnem stroju.
- **Ocena preostalih ciklov do V1.0:** **2 konsolidirana cikla** (povezava Mode B/C API-jev + podpisana V1.0 izdaja po fizičnem QA).
