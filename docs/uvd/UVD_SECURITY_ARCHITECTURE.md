# FinAI UVD V4.2 — Security Architecture (SEC01–SEC18)

| ID | Zahteva | Implementacija | Status |
| --- | --- | --- | --- |
| SEC01 | Pravi kriptografski SHA-256 (UTF-8) | `app/uvd/im/implementationEngine.mjs` (`sha256Hex`) | Izvedeno |
| SEC02 | Izolacija po projektu, platformi, podjetju, uporabniku in zaslonu | `runtimeConfigKey` / `historyStorageKey` | Izvedeno |
| SEC03 | Injektivni ključi brez kolizij | `encodeURIComponent` + ločilo `:` | Izvedeno |
| SEC04 | Preverjanje lastništva profila pri vseh operacijah | `assertProfileOwnership` | Izvedeno |
| SEC05 | Sistemski zaklepi pri aktivaciji, pretvorbi in nalaganju | `checkTrustedLocks`, `systemLocks.mjs`, `runtimeConfigAdapter.mjs` | Izvedeno |
| SEC06 | Rollback dovoljenja, OCC in validacija posnetka | `rollbackImplementation` (`expectedRevision`, `uvd.rollback`/`uvd.publish`) | Izvedeno |
| SEC07 | Preverjanje GitHub `baseCommit` | `verifyBaseCommit` (fail-closed pri `writeTokenPresent: true`) | Izvedeno (čaka živi GitHub token) |
| SEC08 | Strogi seznam dovoljenih konfiguracijskih datotek | `REGISTERED_REPOS["finai-ledger"].allowedConfigFiles` | Izvedeno |
| SEC09 | Nadzorovana migracija starih konfiguracij brez obhoda identitete | `UvdRuntimeApplier.MigrateLegacyConfigIfOwned` | Izvedeno |
| SEC10 | Obvezno enotno SHA-256 sidecar preverjanje | `VerifyMandatorySha256Sidecar` (`CryptographicOperations.FixedTimeEquals`) | Izvedeno |
| SEC11 | Prepoved spreminjanja poslovnih vrednosti (`Checked`, `TextBox.Text`) | `UvdRuntimeApplier.cs` + `FORBIDDEN_BUSINESS_PROPS` | Izvedeno |
| SEC12 | Popolna validacija pred aktivacijo in atomarni povratek vseh lastnosti | `ValidateDocument` + `CaptureSnapshots`/`RestoreSnapshots` + WAL | Izvedeno |
| SEC13 | Preverjanje izvora/pooblastil sistemskih profilov B | `verifySystemAuthority`, `approvedBy`, `sourceKind` | Izvedeno (lokalna datoteka ni dokaz) |
| SEC14 | Zaščita rezerviranih/podvojenih projektnih ID (`finai-ledger`) | `projectRegistry.mjs`, `projectManager.mjs` | Izvedeno |
| SEC15 | Stroga validacija identifikatorjev, platform in identitet | `assertValidProjectId`, `assertValidPlatforms`, `assertValidIdentitySegment` | Izvedeno |
| SEC16 | Tipizirane pogodbe v Adapter SDK | `adapterSdk.mjs` (`propSpecs`) | Izvedeno |
| SEC17 | Natančno SemVer preverjanje in migracije | `parseSemVer`, `compareSemVer`, `configMigration.mjs` | Izvedeno |
| SEC18 | Nespremenljivost projektnih definicij in pogodb | `deepFreeze` + `Object.freeze` | Izvedeno |
| SEC19 | Avtenticirana seja (`Authenticated`, `SessionChanged`, `CanPublishSystem`) | `RuntimeIdentityProvider.cs`, `MainWindow.cs`, `UvdRuntimeApplier.cs` | Izvedeno |
| SEC20 | Preverjanje obstoječega `.json` + `.sha256` pred prepisom `.last-valid` | `ProfileToWinFormsConverter.cs` (`WriteAtomic`, `RollbackLastValid`) | Izvedeno |
| SEC21 | Transakcijska skladnost `.tx` para `.json` + `.sha256` pri aktivaciji in povrnitvi | `ProfileToWinFormsConverter.cs`, `UvdRuntimeApplier.cs` | Izvedeno |
| SEC22 | Dejansko evidentiranje nepodprtih kontrol in lastnosti | `ExtractControlPatchesWithReport` → `UnsupportedItems` | Izvedeno |

**Odprte varnostne/infrastrukturne omejitve:**
- Centralni strežniški tenant-scoped API za Mode B še ni povezan.
- Živi omejen GitHub write token za samodejni PR v Mode C ni nastavljen (`blocked_no_scoped_token`).
- Windows namestitvena paketa sta **nepodpisani** razvojni izdaji; fizični Windows DPI QA še ni bil izveden.
