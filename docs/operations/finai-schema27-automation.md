# Routine API automation — schema 27 candidate

2026-12-02: operator confirmed controlled migration 000027 and atomic API pointer switch PASS. The prior 122/26 schema is now 123/27. Existing business data unchanged, real restore proof verified, public auth disabled. Temporary DDL privileges must be removed immediately.

Run the offline builder on the reviewed repository sources (not on hosting):

    python3 -B ops/finai-build-schema27-automation.py --output /path/to/new/local-output

The generated automation-v2 modules and gate have a SHA256/Git-blob manifest. The six old source files are pinned; changing a source fails the build. The new gate differs only in the API module directory and exact pins. Existing restricted commands and their v1 protocol remain unchanged for compatibility. No migration command or new SSH key is introduced. Routine deployment checks 123 tables, exact migration names, policy table columns, narrow DB grants without CREATE/ALTER/INDEX/REFERENCES, and exact old/new migration manifest equality with the approved 000027 checksum. Snapshot checks use the new count.

## Installation not included
Do not copy the candidate over the existing gate or modify its pinned v1 directory manually. After the operator confirms original DB grants restored, prepare a separately tested installer: verify current isolated user, paths and ownership, installed v1 gate and all module pins, active release manifest and DB schema/grants, actual candidate artifact checksums and private backup, and same deployment lock. Install new private automation-v2 directory without touching v1, atomically replace only the dedicated FinAI gate after validation, run restricted status and read-only checks, restore gate on failure. Preserve authorized_keys, public config and production/login gates. Then demonstrate one successful same-schema routine CI promotion. No migration is part of this upgrade.

Candidate CI validates source pins, deterministic generated files, exact migration guard, original scope preservation, PHP syntax and creates a short-retention artifact. This does not certify the generated DB guard on the actual host or establish that automatic API promotion has resumed.
