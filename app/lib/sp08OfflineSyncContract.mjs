// FinAI SP08 (C01 + C04) — Shared Cross-Platform Offline Sync Contract & Queue Engine.
// Used identically by WEB, Windows Desktop (WebView2/contract parity), and Mobile PWA.
// Guarantees:
//   - Canonical versioned envelope (schemaVersion: "1.0.0").
//   - Strict tenant isolation, integer revisions, SHA-256 payload digest (isomorphic).
//   - Replay deduplication via unique (tenantId, eventId) and idempotencyKey.
//   - Authenticated ACK verification: NEVER marks an event 'acked' unless eventId, tenantId,
//     revision, and payloadSha256 match the queued event verbatim!
//   - Explicit revision conflict state ('conflict') and bounded exponential backoff retry.

import { sha256SyncHex } from "./sha256Sync.mjs";

export const SYNC_SCHEMA_VERSION = "1.0.0";
export const SUPPORTED_PLATFORMS = Object.freeze(["web", "windows", "mobile_pwa"]);

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function canonicalPayloadString(payload) {
  if (payload === null || typeof payload !== "object") return JSON.stringify(payload);
  if (Array.isArray(payload)) return `[${payload.map(canonicalPayloadString).join(",")}]`;
  const keys = Object.keys(payload).sort();
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonicalPayloadString(payload[k])}`).join(",")}}`;
}

function assertJsonPayload(value, ancestors = new Set()) {
  if (value === null || typeof value === "string" || typeof value === "boolean" || (typeof value === "number" && Number.isFinite(value))) return;
  if (typeof value !== "object" || ancestors.has(value)) throw new Error("INVALID_JSON_PAYLOAD");
  const array = Array.isArray(value);
  if (!array && Object.getPrototypeOf(value) !== Object.prototype && Object.getPrototypeOf(value) !== null) throw new Error("INVALID_JSON_PAYLOAD");
  if (array && Object.keys(value).length !== value.length) throw new Error("INVALID_JSON_PAYLOAD");
  ancestors.add(value);
  for (const key of Reflect.ownKeys(value)) {
    if (array && key === "length") continue;
    const d = Object.getOwnPropertyDescriptor(value, key);
    if (typeof key !== "string" || !d.enumerable || !Object.hasOwn(d, "value") || (array && (!/^(0|[1-9][0-9]*)$/.test(key) || Number(key) >= value.length))) throw new Error("INVALID_JSON_PAYLOAD");
    assertJsonPayload(d.value, ancestors);
  }
  ancestors.delete(value);
}

export function createSyncEnvelope({ tenantId, eventId, platform, entityType, entityId, revision, idempotencyKey, payload, occurredAt }) {
  if (typeof tenantId !== "string" || !tenantId.trim()) throw new Error("TENANT_ID_REQUIRED");
  if (typeof eventId !== "string" || !eventId.trim()) throw new Error("EVENT_ID_REQUIRED");
  if (!SUPPORTED_PLATFORMS.includes(platform)) throw new Error(`UNSUPPORTED_PLATFORM: '${platform}'`);
  if (typeof entityType !== "string" || !entityType.trim()) throw new Error("ENTITY_TYPE_REQUIRED");
  if (typeof entityId !== "string" || !entityId.trim()) throw new Error("ENTITY_ID_REQUIRED");
  if (!Number.isSafeInteger(revision) || revision < 1) throw new Error("INVALID_REVISION");
  if (typeof idempotencyKey !== "string" || !idempotencyKey.trim()) throw new Error("IDEMPOTENCY_KEY_REQUIRED");

  assertJsonPayload(payload);
  const payloadSha256 = sha256SyncHex(canonicalPayloadString(payload));
  return deepFreeze({
    schemaVersion: SYNC_SCHEMA_VERSION,
    tenantId: tenantId.trim(),
    eventId: eventId.trim(),
    platform,
    entityType: entityType.trim(),
    entityId: entityId.trim(),
    revision,
    idempotencyKey: idempotencyKey.trim(),
    payloadSha256,
    payload: deepFreeze(structuredClone(payload)),
    occurredAt: occurredAt ?? new Date().toISOString(),
  });
}

export function createOfflineSyncQueue({ maxRetries = 5, baseBackoffMs = 2000 } = {}) {
  if (!Number.isSafeInteger(maxRetries) || maxRetries < 1 || maxRetries > 20 || !Number.isSafeInteger(baseBackoffMs) || baseBackoffMs < 1 || baseBackoffMs > 60000) throw new Error("INVALID_RETRY_POLICY");
  const events = new Map();
  const idempotency = new Set();

  const k = (tenantId, eventId) => JSON.stringify([tenantId, eventId]);

  return Object.freeze({
    enqueue(envelope) {
      if (!envelope || envelope.schemaVersion !== SYNC_SCHEMA_VERSION) {
        return { ok: false, reason: "INVALID_SCHEMA_VERSION" };
      }
      try {
        assertJsonPayload(envelope);
        const checked = createSyncEnvelope(envelope);
        if (checked.payloadSha256 !== envelope.payloadSha256 ||
            ["tenantId", "eventId", "entityType", "entityId", "idempotencyKey"].some(key => checked[key] !== envelope[key]) ||
            typeof envelope.occurredAt !== "string" || !Number.isFinite(Date.parse(envelope.occurredAt))) {
          return { ok: false, reason: "INVALID_ENVELOPE_INTEGRITY" };
        }
        envelope = checked;
      } catch {
        return { ok: false, reason: "INVALID_ENVELOPE_INTEGRITY" };
      }
      const key = k(envelope.tenantId, envelope.eventId);
      const idem = k(envelope.tenantId, envelope.idempotencyKey);
      if (events.has(key) || idempotency.has(idem)) {
        return { ok: false, reason: "DUPLICATE_EVENT_REJECTED" };
      }

      const item = deepFreeze({
        envelope,
        status: "queued",
        attempts: 0,
        nextRetryDelayMs: 0,
        ackedAt: null,
        conflictServerRevision: null,
        lastError: null,
      });
      events.set(key, item);
      idempotency.add(idem);
      return { ok: true, item };
    },

    markSending({ tenantId, eventId }) {
      const key = k(tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (!["queued", "failed_retryable"].includes(item.status)) {
        return { ok: false, reason: `INVALID_STATE:${item.status}` };
      }
      const next = deepFreeze({ ...item, status: "sending", attempts: item.attempts + 1 });
      events.set(key, next);
      return { ok: true, item: next };
    },

    /**
     * Strictly verifies server ACK before marking event 'acked'.
     * Rejects unauthenticated, cross-tenant, wrong-revision, or digest-tampered ACKs.
     */
    verifyAndAcceptAck({ tenantId, eventId, ack }) {
      const key = k(tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (item.status !== "sending") return { ok: false, reason: `INVALID_STATE:${item.status}` };
      if (!ack || ack.authenticated !== true) {
        return { ok: false, reason: "ACK_NOT_AUTHENTICATED" };
      }
      const env = item.envelope;
      if (
        ack.tenantId !== env.tenantId ||
        ack.eventId !== env.eventId ||
        ack.revision !== env.revision ||
        ack.payloadSha256 !== env.payloadSha256
      ) {
        return { ok: false, reason: "ACK_INTEGRITY_MISMATCH" };
      }

      const next = deepFreeze({
        ...item,
        status: "acked",
        ackedAt: ack.ackedAt ?? new Date().toISOString(),
        lastError: null,
      });
      events.set(key, next);
      return { ok: true, item: next };
    },

    recordConflict({ tenantId, eventId, serverRevision, reason = "REVISION_CONFLICT" }) {
      const key = k(tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (!["sending", "failed_retryable"].includes(item.status)) return { ok: false, reason: `INVALID_STATE:${item.status}` };
      if (!Number.isSafeInteger(serverRevision) || serverRevision < 1) return { ok: false, reason: "INVALID_SERVER_REVISION" };
      const next = deepFreeze({
        ...item,
        status: "conflict",
        conflictServerRevision: serverRevision ?? null,
        lastError: String(reason),
      });
      events.set(key, next);
      return { ok: true, item: next };
    },

    recordTransientFailure({ tenantId, eventId, error }) {
      const key = k(tenantId, eventId);
      const item = events.get(key);
      if (!item) return { ok: false, reason: "EVENT_NOT_FOUND" };
      if (item.status !== "sending") return { ok: false, reason: `INVALID_STATE:${item.status}` };
      const exhausted = item.attempts >= maxRetries;
      const nextRetryDelayMs = exhausted ? 0 : Math.min(3600000, baseBackoffMs * (2 ** Math.max(0, item.attempts - 1)));
      const next = deepFreeze({
        ...item,
        status: exhausted ? "failed_terminal" : "failed_retryable",
        nextRetryDelayMs,
        lastError: String(error || "NETWORK_ERROR"),
      });
      events.set(key, next);
      return { ok: true, item: next };
    },

    listByTenant(tenantId) {
      return deepFreeze([...events.values()].filter((x) => x.envelope.tenantId === tenantId));
    },
  });
}
