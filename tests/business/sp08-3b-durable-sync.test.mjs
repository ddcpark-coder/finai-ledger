import test from "node:test";
import assert from "node:assert/strict";
import { sha256SyncHex } from "../../app/lib/sha256Sync.mjs";
import { createSyncEnvelope } from "../../app/lib/sp08OfflineSyncContract.mjs";
import {
  createTrustedAckVerifier,
  createDurableOfflineSyncQueue,
} from "../../app/lib/sp08DurableSyncStore.mjs";

const ORIGIN = "https://api.e-integrator.si";
const SHARED_TEST_KEY = "synthetic-only-test-signing-key";

function makeMemoryStorage() {
  const data = new Map();
  return {
    getItem: (k) => data.get(k) ?? null,
    setItem: (k, v) => data.set(k, v),
    raw: data,
  };
}

function canonicalString(value) {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map(canonicalString).join(",")}]`;
  const keys = Object.keys(value).sort();
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonicalString(value[k])}`).join(",")}}`;
}

function signAck(ack, userId) {
  const payload = canonicalString({
    serverOrigin: ack.serverOrigin,
    ackKind: ack.ackKind,
    ackNonce: ack.ackNonce,
    tenantId: ack.tenantId,
    userId,
    eventId: ack.eventId,
    revision: ack.revision,
    payloadSha256: ack.payloadSha256,
    journalEntryId: ack.journalEntryId ?? null,
  });
  return sha256SyncHex(`${SHARED_TEST_KEY}:${payload}`);
}

const verifier = createTrustedAckVerifier({
  expectedServerOrigin: ORIGIN,
  verifySignature: (signedPayload, sig) => sig === sha256SyncHex(`${SHARED_TEST_KEY}:${signedPayload}`),
});

const sessionA = { tenantId: "co-1", userId: "user-a" };
const sessionB = { tenantId: "co-2", userId: "user-b" };

test("SP08.3B: rejects forged authenticated:true ACK, untrusted origin, wrong signature & replayed nonce", () => {
  const storage = makeMemoryStorage();
  const q = createDurableOfflineSyncQueue({ storage, ackVerifier: verifier });
  const env = createSyncEnvelope({
    tenantId: "co-1",
    eventId: "EV-1",
    platform: "mobile_pwa",
    entityType: "delivery_note",
    entityId: "DN-1",
    revision: 1,
    idempotencyKey: "idem-ev-1",
    payload: { qtyMilli: 1000 },
  });

  assert.equal(q.enqueue({ session: sessionB, envelope: env }).reason, "TENANT_SESSION_MISMATCH");
  assert.equal(q.enqueue({ session: sessionA, envelope: env }).ok, true);
  assert.equal(q.markSending({ session: sessionA, eventId: "EV-1" }).ok, true);

  // Forged caller-supplied authenticated:true with no valid signature fails closed!
  assert.equal(q.applyTrustedAck({
    session: sessionA,
    eventId: "EV-1",
    ack: {
      authenticated: true,
      serverOrigin: ORIGIN,
      ackKind: "stored_receipt",
      ackNonce: "nonce-00001",
      tenantId: "co-1",
      eventId: "EV-1",
      revision: 1,
      payloadSha256: env.payloadSha256,
    },
  }).reason, "ACK_SIGNATURE_MISSING");

  // Wrong origin rejected.
  assert.equal(q.applyTrustedAck({
    session: sessionA,
    eventId: "EV-1",
    ack: {
      serverOrigin: "https://evil.example",
      ackKind: "stored_receipt",
      ackNonce: "nonce-00002",
      tenantId: "co-1",
      eventId: "EV-1",
      revision: 1,
      payloadSha256: env.payloadSha256,
      signature: "bad",
    },
  }).reason, "UNTRUSTED_SERVER_ORIGIN");

  // Valid stored_receipt ACK succeeds (not yet terminal posted_journal!).
  const receiptAck = {
    serverOrigin: ORIGIN,
    ackKind: "stored_receipt",
    ackNonce: "nonce-receipt-1",
    tenantId: "co-1",
    eventId: "EV-1",
    revision: 1,
    payloadSha256: env.payloadSha256,
  };
  receiptAck.signature = signAck(receiptAck, sessionA.userId);
  const stored = q.applyTrustedAck({ session: sessionA, eventId: "EV-1", ack: receiptAck });
  assert.equal(stored.ok, true);
  assert.equal(stored.item.status, "stored_receipt");

  // Replaying same nonce for posted_journal fails!
  const replayAck = {
    serverOrigin: ORIGIN,
    ackKind: "posted_journal",
    ackNonce: "nonce-receipt-1",
    tenantId: "co-1",
    eventId: "EV-1",
    revision: 1,
    payloadSha256: env.payloadSha256,
    journalEntryId: "GL-901",
  };
  replayAck.signature = signAck(replayAck, sessionA.userId);
  assert.equal(q.applyTrustedAck({ session: sessionA, eventId: "EV-1", ack: replayAck }).reason, "ACK_NONCE_REPLAYED");

  // Fresh nonce upgrades stored_receipt -> acked (posted_journal).
  const finalAck = { ...replayAck, ackNonce: "nonce-final-1" };
  finalAck.signature = signAck(finalAck, sessionA.userId);
  const posted = q.applyTrustedAck({ session: sessionA, eventId: "EV-1", ack: finalAck });
  assert.equal(posted.ok, true);
  assert.equal(posted.item.status, "acked");
  assert.equal(posted.item.journalEntryId, "GL-901");

  // Terminal acked state is immutable.
  assert.equal(q.markSending({ session: sessionA, eventId: "EV-1" }).reason, "TERMINAL_STATE_IMMUTABLE:acked");
});

test("SP08.3B: crash recovery resets in-flight sending items & preserves replay locks across restart", () => {
  const storage = makeMemoryStorage();
  const q1 = createDurableOfflineSyncQueue({ storage, ackVerifier: verifier });
  const env = createSyncEnvelope({
    tenantId: "co-1",
    eventId: "EV-CRASH",
    platform: "windows",
    entityType: "invoice",
    entityId: "IR-77",
    revision: 1,
    idempotencyKey: "idem-crash-77",
    payload: { grossCents: 12200 },
  });
  q1.enqueue({ session: sessionA, envelope: env });
  q1.markSending({ session: sessionA, eventId: "EV-CRASH" });

  // Simulate restart with fresh queue instance backed by same durable storage.
  const q2 = createDurableOfflineSyncQueue({ storage, ackVerifier: verifier });
  assert.equal(q2.recoveryInfo.recoveredInFlight, 1);
  assert.equal(q2.listByTenant(sessionA)[0].status, "failed_retryable");
  assert.equal(q2.listByTenant(sessionA)[0].lastError, "CRASH_RECOVERY_RESUMED");
  // Replay lock survived restart!
  assert.equal(q2.enqueue({ session: sessionA, envelope: env }).reason, "DUPLICATE_EVENT_REJECTED");

  // Tampering with persisted store throws CORRUPTED_DURABLE_STORE.
  const corrupted = storage.getItem("finai:sp08:durable_sync:v1").replace("IR-77", "IR-99");
  storage.setItem("finai:sp08:durable_sync:v1", corrupted);
  assert.throws(() => createDurableOfflineSyncQueue({ storage, ackVerifier: verifier }), /CORRUPTED_DURABLE_STORE/);
});
