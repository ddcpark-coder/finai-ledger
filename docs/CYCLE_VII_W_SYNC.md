# Cycle VII-W · W02 encrypted transactional sync
Date: 2026-12-30. Parent #486, #482. Pinned base e778ecac6f6805ac41c71e7742a90a33dab052b1.
Synthetic candidate only. No hosting or business posting. Formal 9/20 unchanged.

## Implementation
- Shared SP08 envelope/digest reused; tenant-specific AES-256-GCM snapshot with unique IV and the existing PWA PBKDF2 key derivation (250,000 SHA-256 iterations). AAD binds the tenant and format. No plain business payload, key, or passphrase stored.
- IndexedDB strict-durability readwrite compare-and-swap compares entire prior ciphertext; commits event, replay locks and audit together. No in-memory optimistic state; concurrent CAS loss returns CONCURRENT_WRITE_RETRY and requires explicit retry. No automatic replay.
- Strict decrypted snapshot schema, envelope/digest, duplicate ids, status, lease, retry bounds, nonce/audit consistency and tenant validation. Wrong key or changed ciphertext fails closed.
- Explicit two-minute sending lease, expired recovery only, maximum five attempts, retry delay and stale attempt rejection; conflict is preserved rather than automatically overwritten.
- ACK verifies configured P-256 SPKI key, HTTPS origin, signature, tenant/event/revision/digest, nonce and actual authenticated /api/me membership. Local audit actor is null (not authenticated); online ACK audit actor comes from session. No key is bundled; no ACK can be applied without configuration. Signature encoding is base64 64-byte raw ECDSA r||s; canonical sorted JSON includes userId and journalEntryId (null for receipt).
- stored_receipt is not posted_journal. ACK changes queue state only; it creates no accounting posting. The server must attach a real transaction result before emitting posted_journal.

## Acceptance and next steps
Local Node 24 targeted test: 4/4 pass (wrong password/tamper, tenant, concurrent CAS, failed write, lease/retry/conflict, ECDSA/session/nonce, receipt vs posting). Mock CAS and mocked /api/me are explicitly test doubles; not actual Laravel integration. Real two-tab browser QA added to isolated CI; local Chromium executable was missing, so browser result is pending CI.
The new module is not yet attached to the existing PWA UI or native SQLite/DPAPI outbox. No replacement/migration of v1, no live signing endpoint, current server signer's key rotation and lifecycle, offline user identity/RBAC, transport upload, transaction-level server deduplication, cross-device backup restoration or physical-device evidence. Authentication requires real first-party API configuration and correct CORS/session policy; no user-controlled key config. Whole-snapshot rollback/deletion by a privileged storage attacker cannot be detected locally; require server reconciliation/anchored generation. Conflict resolution must be explicit business review with a new validated revision; never simply clear replay locks. Queue cap 4 MiB; release must handle archival/retention. 
Run: node --test tests/business/cycle7-encrypted-sync.test.mjs
Browser: NODE_PATH=<isolated-playwright-core> CHROMIUM_PATH=<chrome> node tests/business/cycle7-indexeddb.cjs
