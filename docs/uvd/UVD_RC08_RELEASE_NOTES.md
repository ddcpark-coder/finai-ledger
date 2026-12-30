# FinAI UVD Studio 4.5.0-RC08 (unsigned development candidate)

Cycle VII-W / W06, #486. Base e778ecac6f6805ac41c71e7742a90a33dab052b1. No hosting or production activation.

- Native personal profile catalog uses Windows DPAPI CurrentUser and a cross-instance exclusive file lock. A profile is selected and persisted by exact tenant + user; independent instances reread the durable catalog. No environment-variable identity hint can access a Finance tenant in standalone.
- Personal profile actions seed, select, duplicate, delete, choose default, export/import, and append revision history. Theme, language and density changes in the native sample UI are persisted immediately as a new revision. History restore appends a revision; last-valid snapshot recovery is fail-closed when both snapshots are damaged.
- Seven named native presentation presets provide light/dark and compact/comfortable sample views; they are not seven new business modules or a full WebView2 layout bridge.
- Local personal editing works without a verified FinAI session. Live FinAI Mode A activation and rollback require an authenticated matching identity; native Mode B publication is blocked until signed distribution is wired, and Mode C remains disabled. No permission or accounting calculation is changed.
- Native .uvdprofile export/import preserves presentation JSON only, importing into a new personal copy. Portable cross-device catalog backup/import and native↔browser profile synchronization remain open; legacy profiles are never silently reassigned to a new identity. Browser editor remains a separate storage path.
- RC08 STANDARD requires an existing WebView2 runtime. FULL OFFLINE bundles the runtime; both are unsigned candidates and must not be used with real data. Installer build runs only in an explicit CI build or the relevant PR; inspect the artifact manifest for exact build commit and SHA256.

## Verification & installation
Windows workflow builds static UI and native shell, runs `FinAI.UvdStudio.exe --profile-self-test` against a temporary synthetic directory, and only then builds the two installer candidates. Inspect run conclusion and download both SHA256SUMS and release-manifest JSON before installation. Upgrade only from a backed-up synthetic RC07 catalog on a clean Windows test machine. Profile selection survives application restart; if history recovery is needed use Varnost in prenos → Zgodovina / obnovi revizijo. To return to an earlier app candidate retain the previous installer and its profile folder independently; do not overwrite a damaged catalog. No signed release, clean-device install, prior-version rollback, real native multi-monitor/DPI run, or production acceptance is asserted.

Formal FinAI implementation remains 9/20 (45%) pending acceptance gates.
