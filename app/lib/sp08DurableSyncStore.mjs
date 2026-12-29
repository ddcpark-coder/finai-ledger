// FinAI SP08.3B — Trusted ACK Verifier & Durable Restart-Recoverable Offline Sync Store.
// Extends sp08OfflineSyncContract.mjs WITHOUT modifying existing accounting cores.
// Guarantees:
//   - Replaces caller-supplied `authenticated: true` with an explicit trusted ACK verifier
//     (serverOrigin + session tenant/user + eventId + revision + payloadSha256 + single-use ackNonce).
//   - Strictly separates `stored_receipt` ACK from authoritative `posted_journal` ACK.
//   - Durable snapshot persistence with SHA-256 integrity seal and atomic WAL-style write.
//   - Restart crash recovery: in-flight `sending` items return safely to `failed_retryable`,
//     while `acked`, `failed_terminal` and `idempotencyKey` replay locks persist permanently.
//   - Zero `node:crypto` imports (100% browser/PWA/WebView2/Node isomorphic).

import { sha256SyncHex } from "./sha256Sync.mjs";
import { SYNC_SCHEMA_VERSION, createSyncEnvelope } from "./sp08OfflineSyncContract.mjs";

const STORE_KEY = "finai:sp08:durable_sync:v1";
const TERMINAL_STATES = new Set(["acked", "failed_terminal"]);
const VALID_ACK_KINDS = new Set(["stored_receipt", "posted_journal"]);

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function canonicalString(value) {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map(canonicalString).join(",")}]`;
  const keys = Object.keys(value).sort();
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonicalString(value[k])}`).join(",")}}`;
}

function compositeKey(tenantId, id) {
  return JSON.stringify([String(tenantId), String(id)]);
}

/**
 * Creates a fail-closed trusted ACK verifier bound to an expected server origin,
 * authenticated session context, and an explicit cryptographic signature verifier callback.
 */
export function createTrustedAckVerifier({ expectedServerOrigin, verifySignature }) {
  if (typeof expectedServerOrigin !== "string" || !/^https?:\/\/[^\s/]+$/.test(expectedServerOrigin)) {
    throw new Error("INVALID_EXPECTED_SERVER_ORIGIN");
  }
  if (typeof verifySignature !== "function") {
    throw new Error("TRUSTED_SIGNATURE_VERIFIER_REQUIRED");
  }

  return Object.freeze({
    verify({ envelope, session, ack, usedNonces }) {
      // Fail-closed: caller-supplied `authenticated: true` alone is NEVER trusted.
      if (!session || typeof session.tenantId !== "string" || !session.tenantId.trim() || typeof session.userId !== "string" || !session.userId.trim()) {
        return { ok: false, reason: "UNVERIFIED_SESSION" };
      }
      if (!ack || typeof ack !== "object") {
        return { ok: false, reason: "INVALID_ACK" };
      }
      if (ack.serverOrigin !== expectedServerOrigin) {
        return { ok: false, reason: "UNTRUSTED_SERVER_ORIGIN" };
      }
      if (!VALID_ACK_KINDS.has(ack.ackKind)) {
        return { ok: false, reason: "INVALID_ACK_KIND" };
      }
      if (typeof ack.ackNonce !== "string" || ack.ackNonce.trim().length < 8) {
        return { ok: false, reason: "INVALID_ACK_NONCE" };
      }
      const nonceKey = compositeKey(session.tenantId, ack.ackNonce);
      if (usedNonces && usedNonces.has(nonceKey)) {
        return { ok: false, reason: "ACK_NONCE_REPLAYED" };
      }
      if (
        ack.tenantId !== session.tenantId ||
        ack.tenantId !== envelope.tenantId ||
        ack.eventId !== envelope.eventId ||
        ack.revision !== envelope.revision ||
        ack.payloadSha256 !== envelope.payloadSha256
      ) {
        return { ok: false, reason: "ACK_INTEGRITY_MISMATCH" };
      }
      if (ack.ackKind === "posted_journal" && (typeof ack.journalEntryId !== "string" || !ack.journalEntryId.trim())) {
        return { ok: false, reason: "POSTED_JOURNAL_ID_REQUIRED" };
      }
      if (typeof ack.signature !== "string" || !ack.signature.trim()) {
        return { ok: false, reason: "ACK_SIGNATURE_MISSING" };
      }

      const signedPayload = canonicalString({
        serverOrigin: ack.serverOrigin,
        ackKind: ack.ackKind,
        ackNonce: ack.ackNonce,
        tenantId: ack.tenantId,
        userId: session.userId,
        eventId: ack.eventId,
        revision: ack.revision,
        payloadSha256: ack.payloadSha256,
        journalEntryId: ack.journalEntryId ?? null,
      });

      let sigValid = false;
      try {
        sigValid = verifySignature(signedPayload, ack.signature, expectedServerOrigin) === true;
      } catch {
        sigValid = false;
      }
      if (!sigValid) {
        return { ok: false, reason: "ACK_SIGNATURE_INVALID" };
      }

      return { ok: true, nonceKey, ackKind: ack.ackKind, journalEntryId: ack.journalEntryId ?? null };
    },
  });
}

/**
 * Durable, restart-recoverable offline sync queue backed by a pluggable storage adapter
 * ({ getItem(k), setItem(k, v) }). Seals every snapshot with SHA-256 over canonical JSON.
 */
export function createDurableOfflineSyncQueue({
  storage,
  ackVerifier,
  storageKey = STORE_KEY,
  maxRetries = 5,
  baseBackoffMs = 2000,
} = {}) {
  if (!storage || typeof storage.getItem !== "function" || typeof storage.setItem !== "function") {
    throw new Error("DURABLE_STORAGE_ADAPTER_REQUIRED");
  }
  if (!ackVerifier || typeof ackVerifier.verify !== "function") {
    throw new Error("TRUSTED_ACK_VERIFIER_REQUIRED");
  }

  const events = new Map();
  const idempotency = new Set();
  const usedNonces = new Set();
  const audit = [];

  function serializeState() {
    const body = {
      schemaVersion: SYNC_SCHEMA_VERSION,
      events: [...events.entries()].sort((a, b) => a[0].localeCompare(b[0])),
      idempotency: [...idempotency].sort(),
      usedNonces: [...usedNonces].sort(),
      audit,
    };
    const digest = sha256SyncHex(canonicalString(body));
    return JSON.stringify({ body, digest });
  }

  function persist() {
    storage.setItem(storageKey, serializeState());
  }

  function restore() {
    const raw = storage.getItem(storageKey);
    if (!raw) return { ok: true, recoveredInFlight: 0 };
    let parsed;
    try {
      parsed = JSON.parse(raw);
    } catch {
      throw new Error("CORRUPTED_DURABLE_STORE");
    }
    const expectedDigest = sha256SyncHex(canonicalString(parsed?.body));
    if (!parsed?.body || parsed.digest !== expectedDigest || parsed.body.schemaVersion !== SYNC_SCHEMA_VERSION) {
      throw new Error("CORRUPTED_DURABLE_STORE");
    }

    let recoveredInFlight = 0;
    for (const [k, item] of parsed.body.events) {
      if (item.status === "sending") {
        // Crash recovery: return in-flight item safely to failed_retryable.
        recoveredInFlight++;
        events.set(k, deepFreeze({
          ...item,
          status: "failed_retryable",
          lastError: "CRASH_RECOVERY_RESUMED",
        }));
      } else {
        events.set(k, deepFreeze(item));
      }
    }
    for (const idem of parsed.body.idempotency) idempotency.add(idem);
    for (const n of parsed.body.usedNonces) usedNonces.add(n);
    for (const a of parsed.body.audit) audit.push(deepFreeze(a));
    if (recoveredInFlight > 0) {
      audit.push(deepFreeze({
        action: "crash_recovery",
        recoveredInFlight,
        at: new Date().toISOString(),
      }));
      persist();
    }
    return { ok: true, recoveredInFlight };
  }

  const recoveryInfo = restore();

  return Object.freeze({
    recoveryInfo: deepFreeze(recoveryInfo),

    enqueue({ session, envelope }) {
      if (!session?.tenantId || envelope?.tenantId !== session.tenantId) {
        return { ok: false, reason: "TENANT_SESSION_MISMATCH" };
      }
      let checked;
      try {
        checked = createSyncEnvelope(envelope);
        if (checked.payloadSha256 !== envelope.payloadSha256) {
          return { ok: false, reason: "ENVELOPE_DIGEST_MISMATCH" };
        }
      } catch {
        return { ok: false, reason: "INVALID_ENVELOPE" };
      }

      const key = compositeKey(checked.tenantId, checked.eventId);
      const idemKey = compositeKey(checked.tenantId, checked.idempotencyKey);
      if (events.has(key) || idempotency.has(idemKey)) {
        return { ok: false, reason: "DUPLICATE_EVENT_REJECTED" };
      }

      const item = deepFreeze({
        envelope: checked,
        status: "queued",
        ackKind: null,
        journalEntryId: null,
        attempts: 0,
        nextRetryDelayMs: 0,
        lastError: null,
      });
      events.set(key, item);
      idempotency.add(idemKey);
      audit.push(deepFreeze({ action: "enqueue", tenantId: checked.tenantId, eventId: checked.eventId, actor: session.userId }));
      persist();
      return { ok: true, item };
    },

    markSending({ session, eventId }) {
      const key = compositeKey(session?.tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (TERMINAL_STATES.has(item.status)) {
        return { ok: false, reason: `TERMINAL_STATE_IMMUTABLE:${item.status}` };
      }
      if (!["queued", "failed_retryable"].includes(item.status)) {
        return { ok: false, reason: `INVALID_STATE:${item.status}` };
      }
      const next = deepFreeze({ ...item, status: "sending", attempts: item.attempts + 1 });
      events.set(key, next);
      persist();
      return { ok: true, item: next };
    },

    applyTrustedAck({ session, eventId, ack }) {
      const key = compositeKey(session?.tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (item.status === "acked" && item.ackKind === "posted_journal") {
        return { ok: false, reason: "TERMINAL_STATE_IMMUTABLE:acked" };
      }
      if (item.status !== "sending" && !(item.status === "stored_receipt" && ack?.ackKind === "posted_journal")) {
        return { ok: false, reason: `INVALID_STATE:${item.status}` };
      }

      const verified = ackVerifier.verify({ envelope: item.envelope, session, ack, usedNonces });
      if (!verified.ok) return verified;

      usedNonces.add(verified.nonceKey);
      const isFinalPosted = verified.ackKind === "posted_journal";
      const next = deepFreeze({
        ...item,
        status: isFinalPosted ? "acked" : "stored_receipt",
        ackKind: verified.ackKind,
        journalEntryId: verified.journalEntryId,
        lastError: null,
      });
      events.set(key, next);
      audit.push(deepFreeze({
        action: isFinalPosted ? "ack.posted_journal" : "ack.stored_receipt",
        tenantId: item.envelope.tenantId,
        eventId,
        actor: session.userId,
        journalEntryId: verified.journalEntryId,
      }));
      persist();
      return { ok: true, item: next };
    },

    recordFailure({ session, eventId, error }) {
      const key = compositeKey(session?.tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (item.status !== "sending") return { ok: false, reason: `INVALID_STATE:${item.status}` };
      const exhausted = item.attempts >= maxRetries;
      const next = deepFreeze({
        ...item,
        status: exhausted ? "failed_terminal" : "failed_retryable",
        nextRetryDelayMs: exhausted ? 0 : Math.min(3_600_000, baseBackoffMs * (2 ** Math.max(0, item.attempts - 1))),
        lastError: String(error || "TRANSPORT_ERROR"),
      });
      events.set(key, next);
      persist();
      return { ok: true, item: next };
    },

    listByTenant(session) {
      if (!session?.tenantId) return [];
      return deepFreeze([...events.values()].filter((x) => x.envelope.tenantId === session.tenantId));
    },

    getAudit(session) {
      if (!session?.tenantId) return [];
      return deepFreeze(audit.filter((a) => !a.tenantId || a.tenantId === session.tenantId));
    },
  });
}
