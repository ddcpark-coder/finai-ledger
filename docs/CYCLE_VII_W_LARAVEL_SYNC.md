# Cycle VII-W · W04 Laravel synthetic receipt sync hardening
2026-12-30 · #486 / #482 · branch work/cycle7-laravel-sync.
Base ac9e87669dadc2bcebd743fdd7e3afc6b41d34a9.

- Existing Laravel synthetic receipt service and API routes, no replacement ledger or migration.
- Strict exact JSON keys and native integer values; lowercase RFC UUID versions 1–8 / variant; canonical Base64 with decoded AES-GCM salt and nonce sizes, bounded ciphertext and request size. Reject unknown input rather than silently dropping it.
- Recheck active company, membership and documents.write under the existing company serialization transaction before replay or new storage.
- Status, latest, replay, new revision and reviewed delivery validate the restored stored envelope: Laravel authenticated decrypt, SHA-256, strict schema/tenant/document, user/event/revision selected from database. Corrupt records cannot be acknowledged or bypassed by appending a new revision. No automatic repair. Existing exact JSON digest order and client response contract remain unchanged.
- Storage ACK still does not create business documents, approve posting or qualify a signature. Existing local-only Windows RSA signer unchanged.
- Three focused new feature tests: noncanonical requests, corrupt/wrong-tenant restore + replay and SQLite audit failure rollback.
- PHP and Composer unavailable locally; feature execution pending isolated Laravel CI, not reported PASS. No physical or live service tests.
- Limit: client ciphertext GCM tag verified only client-side with private passphrase; server never obtains it. Row metadata is separately trusted database state, not cryptographically bound to ciphertext beyond tenant/document envelope and selected row; no protection against wholesale database rollback or attacker with APP_KEY. Existing company-lock serialization is not full concurrent permission-revocation isolation; MariaDB race QA is pending.
- Generic W02 P-256 ACK signing endpoint/transport, key provisioning and rotation, full cross-platform session linkage and authoritative journal ACK remain separate, not wired to this older synthetic contract. No production authorization or deployment.
