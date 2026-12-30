# FinAI Windows 0.1.18 — consolidated unsigned synthetic release candidate
Base dd1ed4ee787e265e45866ad324a32541089a402c, W08 / #486. Two editions from identical self-contained native .NET 10 win-x64 output and embedded static UI. Development release only, no real data, no production or signed distribution.

| Edition | Installer | Prerequisite |
|---|---|---|
| FULL OFFLINE | e-integrator-desktop-offline-setup-win-x64-unsigned.exe | Bundled Microsoft full offline WebView2 runtime (verified Microsoft signature during CI). |
| STANDARD | e-integrator-desktop-standard-setup-win-x64-unsigned.exe | Existing Microsoft Edge WebView2 Runtime; setup refuses otherwise and does not download anything. |

Both installers use the existing FinAI AppId and local user install root. They are alternatives, not two simultaneous installations. Each artifact includes its own SHA256 file and schema V2 RapidUpdate manifest, tied to the exact CI checkout commit. Both unsigned synthetic manifests are explicitly barred from production and automatic installation.

## Installation and QA
1. Download only the intended candidate from its verified GitHub Actions artifact. Unzip it locally. Verify SHA256 via Get-FileHash (PowerShell) against the published manifest and checksum file; neither a hash nor an unsigned manifest alone establishes production trust.
2. On a disposable Windows x64 synthetic test environment, install STANDARD only with an already installed Microsoft WebView2 Runtime; otherwise use FULL OFFLINE. Launch offline and verify the local synthetic ledger and login.
3. For upgrade from 0.1.17, verify an independent encrypted portable recovery export before changing the app; do not overwrite or reset existing business storage. Existing FinAI data is held outside the installation directory. The isolated CI checks the exact prior W07 installer from run 52716807830, artifact 18226846740, binary SHA256 20405D83B73ACFF44AA844CBBC02FCAFF1945F31015D2EAC3B45F22B32063364. If it is expired or does not match, CI fails closed rather than substituting a reconstruction.
4. FULL OFFLINE CI validates both new installer manifests/digests and the encrypted recovery point, upgrades actual prior 0.1.17, verifies 0.1.18 and restores encrypted fixtures. STANDARD CI then reinstalls the same 0.1.18 on that disposable installation (runtime present), verifies identical executable hash and graphical startup. This is not a separate STANDARD prior-version upgrade or clean-device offline acceptance.
5. For recovery, use FinAI's verified encrypted portable backup restore into a NEW empty vault; never overwrite existing vault without independently verified recovery. Automatic atomic updater rollback remains unimplemented.

The two candidate files, SHA256 sums, exact build SHA, CI run status and artifact links are to be recorded after actual CI. Retention seven days. No physical Windows device certification or signed installer; formal 9/20 (45%) remains until acceptance gates independently met. Public production NO-GO.
