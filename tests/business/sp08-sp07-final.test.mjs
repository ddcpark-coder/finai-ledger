import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import { createBomMrpEngine } from "../../app/inventory/bomMrpEngine.mjs";
import { buildVatEvidenceSummary } from "../../app/accounting/vatEvidenceLedger.mjs";
import {
  SYNC_SCHEMA_VERSION,
  createSyncEnvelope,
  createOfflineSyncQueue,
} from "../../app/lib/sp08OfflineSyncContract.mjs";

const fixture = JSON.parse(
  fs.readFileSync(new URL("../fixtures/sp08-multiplatform-contract.json", import.meta.url), "utf8")
);

test("SP07 B03: multi-level BOM explosion, cycle detection & MRP net shortage proposals", () => {
  const mrp = createBomMrpEngine();
  assert.equal(mrp.registerBom({
    tenantId: fixture.tenantId,
    parentSku: "FRAME-SUB",
    components: [
      { componentSku: "BOLT-M6", qtyMilliPerUnit: 4000, unit: "kos", unitCostCents: 200 },
      { componentSku: "STEEL-BAR", qtyMilliPerUnit: 2000, unit: "m", unitCostCents: 500 },
    ],
  }).ok, true);
  assert.equal(mrp.registerBom({
    tenantId: fixture.tenantId,
    parentSku: "UNIT-PRO",
    components: [
      { componentSku: "FRAME-SUB", qtyMilliPerUnit: 1000, unit: "kos", unitCostCents: 0 },
      { componentSku: "MANUAL", qtyMilliPerUnit: 1000, unit: "kos", unitCostCents: 100 },
    ],
  }).ok, true);

  // Cycle must be rejected!
  const cycle = mrp.registerBom({
    tenantId: fixture.tenantId,
    parentSku: "STEEL-BAR",
    components: [{ componentSku: "UNIT-PRO", qtyMilliPerUnit: 1000 }],
  });
  assert.equal(cycle.ok, false);
  assert.equal(cycle.reason, "BOM_CYCLE_DETECTED");

  // Compute MRP for 3.000 units of UNIT-PRO.
  const plan = mrp.computeMrpRequirements({
    tenantId: fixture.tenantId,
    parentSku: "UNIT-PRO",
    demandQtyMilli: fixture.bomMrpCase.demandQtyMilli,
    inventory: {
      "BOLT-M6": { onHandMilli: 2000, onOrderMilli: 3000 }, // 12 - 2 - 3 = 7 shortage
      "STEEL-BAR": { onHandMilli: 6000, onOrderMilli: 0 }, // exact sufficient
      MANUAL: { onHandMilli: 3000, onOrderMilli: 0 },
    },
  });
  assert.equal(plan.ok, true);
  assert.equal(plan.autoOrdered, false);
  const bolt = plan.requirements.find((r) => r.sku === "BOLT-M6");
  assert.equal(bolt.grossQtyMilli, fixture.bomMrpCase.expectedGrossBoltMilli);
  assert.equal(bolt.netShortageMilli, fixture.bomMrpCase.expectedNetShortageBoltMilli);
  assert.equal(bolt.estimatedCostCents, fixture.bomMrpCase.expectedEstimatedPurchaseCents);
  assert.equal(plan.proposals.length, 1);

  // Tenant isolation.
  assert.equal(mrp.explodeBom({ tenantId: "other-co", parentSku: "UNIT-PRO", demandQtyMilli: 1000 }).reason, "BOM_NOT_FOUND");
});

test("SP07 B01: DDV-O VAT evidence summary matches golden fixture & skips unposted drafts", () => {
  const records = [
    ...fixture.vatCases.map((c) => ({
      tenantId: fixture.tenantId,
      period: fixture.period,
      status: "posted",
      direction: c.direction,
      netCents: c.netCents,
      vatRateKey: c.vatRateKey,
    })),
    // Draft must be skipped; other tenant & period must be excluded.
    { tenantId: fixture.tenantId, period: fixture.period, status: "draft", direction: "output", netCents: 99999, vatRateKey: "22" },
    { tenantId: "other-co", period: fixture.period, status: "posted", direction: "output", netCents: 99999, vatRateKey: "22" },
    { tenantId: fixture.tenantId, period: "2026-11", status: "posted", direction: "output", netCents: 99999, vatRateKey: "22" },
  ];

  const summary = buildVatEvidenceSummary(records, { tenantId: fixture.tenantId, period: fixture.period });
  assert.equal(summary.includedCount, 5);
  assert.equal(summary.skippedUnpostedCount, 1);
  assert.deepEqual(summary.totals, fixture.expectedVatSummary);
});

test("SP08 C01/C04: cross-platform offline sync enforces replay dedup, authenticated ACK verification, conflict & backoff", () => {
  const queue = createOfflineSyncQueue({ maxRetries: 3, baseBackoffMs: 1000 });
  const env = createSyncEnvelope({
    tenantId: fixture.tenantId,
    eventId: "EVT-1001",
    platform: "mobile_pwa",
    entityType: "delivery_note",
    entityId: "DN-2026-0048",
    revision: 2,
    idempotencyKey: "idem:dn:0048:r2",
    payload: { qtyMilli: 3000, unit: "kos", b: 1, a: 2 },
  });
  assert.equal(env.schemaVersion, SYNC_SCHEMA_VERSION);

  // Same payload with different key order yields identical SHA-256!
  const envReordered = createSyncEnvelope({
    tenantId: fixture.tenantId,
    eventId: "EVT-1002",
    platform: "windows",
    entityType: "delivery_note",
    entityId: "DN-2026-0048",
    revision: 2,
    idempotencyKey: "idem:dn:0048:r2-win",
    payload: { a: 2, b: 1, unit: "kos", qtyMilli: 3000 },
  });
  assert.equal(env.payloadSha256, envReordered.payloadSha256);

  assert.equal(queue.enqueue(env).ok, true);
  assert.equal(queue.enqueue(env).reason, "DUPLICATE_EVENT_REJECTED");

  // Sending + unauthenticated or tampered ACK must be rejected!
  assert.equal(queue.markSending({ tenantId: fixture.tenantId, eventId: "EVT-1001" }).ok, true);
  assert.equal(queue.verifyAndAcceptAck({
    tenantId: fixture.tenantId,
    eventId: "EVT-1001",
    ack: { authenticated: false, tenantId: fixture.tenantId, eventId: "EVT-1001", revision: 2, payloadSha256: env.payloadSha256 },
  }).reason, "ACK_NOT_AUTHENTICATED");
  assert.equal(queue.verifyAndAcceptAck({
    tenantId: fixture.tenantId,
    eventId: "EVT-1001",
    ack: { authenticated: true, tenantId: fixture.tenantId, eventId: "EVT-1001", revision: 2, payloadSha256: "0".repeat(64) },
  }).reason, "ACK_INTEGRITY_MISMATCH");

  // Valid authenticated ACK succeeds.
  assert.equal(queue.verifyAndAcceptAck({
    tenantId: fixture.tenantId,
    eventId: "EVT-1001",
    ack: { authenticated: true, tenantId: fixture.tenantId, eventId: "EVT-1001", revision: 2, payloadSha256: env.payloadSha256 },
  }).ok, true);

  // Backoff retry & conflict states.
  queue.enqueue(envReordered);
  queue.markSending({ tenantId: fixture.tenantId, eventId: "EVT-1002" });
  const fail1 = queue.recordTransientFailure({ tenantId: fixture.tenantId, eventId: "EVT-1002", error: "TIMEOUT" });
  assert.equal(fail1.item.status, "failed_retryable");
  assert.equal(fail1.item.nextRetryDelayMs, 1000);
  const conflict = queue.recordConflict({ tenantId: fixture.tenantId, eventId: "EVT-1002", serverRevision: 3 });
  assert.equal(conflict.item.status, "conflict");
  assert.equal(conflict.item.conflictServerRevision, 3);

  // Tenant isolation.
  assert.equal(queue.listByTenant("other-co").length, 0);
});


test("SP08 hardened queue rejects malformed envelopes and preserves terminal state", () => {
  const make = (tenantId, eventId, idempotencyKey) => createSyncEnvelope({
    tenantId, eventId, idempotencyKey, platform: "web", entityType: "invoice",
    entityId: "I1", revision: 1, payload: { cents: 100 }
  });
  const q = createOfflineSyncQueue({maxRetries: 1});
  const a = make("a:b", "c", "d");
  const b = make("a", "b:c", "b:d");
  assert.equal(q.enqueue({...a, payload: { cents: 999 }}).reason, "INVALID_ENVELOPE_INTEGRITY");
  assert.equal(q.enqueue({...a, revision: 0}).reason, "INVALID_ENVELOPE_INTEGRITY");
  assert.equal(q.enqueue(a).ok, true);
  assert.equal(q.enqueue(b).ok, true);
  q.markSending(a);
  assert.equal(q.verifyAndAcceptAck({...a, ack: {...a, authenticated: true}}).ok, true);
  assert.equal(q.recordConflict({...a, serverRevision: 2}).ok, false);
  assert.equal(q.recordTransientFailure(a).ok, false);
  assert.equal(q.listByTenant(a.tenantId)[0].status, "acked");
  q.markSending(b);
  assert.equal(q.recordTransientFailure(b).item.status, "failed_terminal");
  assert.equal(q.recordConflict({...b, serverRevision: 2}).ok, false);
  assert.equal(q.markSending(b).ok, false);
  assert.throws(() => createOfflineSyncQueue({maxRetries: Infinity}), /INVALID_RETRY_POLICY/);
  assert.throws(() => createSyncEnvelope({...a, payload: { cents: NaN }}), /INVALID_JSON_PAYLOAD/);
  assert.throws(() => createSyncEnvelope({...a, payload: new Array(2)}), /INVALID_JSON_PAYLOAD/);
});
