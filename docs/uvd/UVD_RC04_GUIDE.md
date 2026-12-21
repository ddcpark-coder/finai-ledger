# FinAI UVD V4.2 RC04 — Universal Multi-Project Designer & Adapter SDK Guide

> **Status:** Razvojna izdaja (`RC04`, nepodpisani Windows paketi). Centralni strežniški API za Mode B, podpisovanje Windows izvršljivih datotek in živi GitHub zapis za Mode C še niso povezani.

## 1. Pregled

**Universal Project Manager** (`/uvd/projects/`) omogoča upravljanje več projektov, popolno izolacijo projektnih profilov, read-only analizo React/TypeScript komponent s predlogi pogodb, migracije konfiguracij (`4.0.0 → 4.1.0 → 4.2.0`) ter ločeno zgodovino in povrnitev za vsak projekt.

## 2. Registracija novega sintetičnega projekta

Varnostna meja: dodatni projekti v RC04 morajo biti označeni kot **`synthetic: true`** (peskovnik). Nikoli ne dostopajo do repozitorijev ali infrastrukture drugih projektov.

```js
import { createUniversalProjectManager } from "./app/uvd/rc04/projectManager.mjs";
const pm = createUniversalProjectManager();
pm.registerSyntheticProject({
  id: "synthetic-demo-app",
  name: "Demo aplikacija",
  platforms: ["WEB", "Mobile"],
});
```

## 3. Izdelava dodatnega adapterja (Adapter SDK)

```js
import { defineComponentContract, validateComponentPatch } from "./app/uvd/rc04/adapterSdk.mjs";
const contract = defineComponentContract({
  id: "win.toolbar.secureOrders",
  platform: "Windows",
  controlType: "Button",
  allowedProps: ["backColor", "fontSize"],
  lockedProps: ["visible", "enabled"],
  eventsPreserved: true,
});
```

## 4. Read-only React/TypeScript analiza

`analyzeReactSource(sourceText, { platform, filePath })` statično prepozna izvožene komponente, atribute `data-uvd-slot` / `data-uvd-screen` in morebitne nevarne konstrukcije (`eval`, `new Function`, `dangerouslySetInnerHTML`) brez izvajanja kode.

## 5. Varnostne izboljšave RC03.2

- **Odstranjeni fiksni identiteti** `demo-company-1` in `local-desktop-user` iz `MainWindow.cs` in `MainForm.cs` (`RuntimeIdentityProvider.ResolveCurrent()` uporabi `FINAI_TENANT_ID`/`FINAI_USER_ID` ali identiteto OS).
- **Sidecar SHA-256 manifest** (`s-{hex}.json.sha256`) z dejanskim preverjanjem bajtov UTF-8 pri nalaganju.
- **Atomarna povrnitev** (`RollbackLastValid`) prek začasne datoteke `.rollback.tmp` in hkratne obnovitve `.sha256`.

## 6. Znane omejitve in preostale naloge do V1.0

1. Centralni strežniški **tenant-scoped API za Mode B** (trenutno lokalna shramba / `system-distribution` mapa).
2. Namenski omejen GitHub token in `verifyBaseCommit` za **samodejni PR v načinu C** (`blocked_no_scoped_token`).
3. **Podpisovanje kode** za Windows namestitvena paketa (`STANDARD` in `FULL OFFLINE`).
4. **Fizični Windows QA** (DPI 125 % / 150 %, živ preklop med `FinAI.UvdStudio.exe` in `EIntegrator.Desktop.exe`).
