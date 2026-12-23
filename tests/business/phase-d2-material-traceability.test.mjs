import test from "node:test";
import assert from "node:assert/strict";
import crypto from "node:crypto";
import { createMaterialTraceabilityLedger } from "../../app/projects/materialTraceabilityLink.mjs";

const ctx = {
  tenantId: "demo-co-1",
  userId: "user-ops",
  permissions: ["inventory.write", "inventory.read", "production.write", "delivery.link", "invoice.link"],
};
const otherTenantCtx = {
  tenantId: "demo-co-2",
  userId: "user-other",
  permissions: ["inventory.write", "inventory.read", "production.write", "delivery.link", "invoice.link"],
};
const sampleSig = crypto.createHash("sha256").update("synthetic-signature-001").digest("hex");

test("Phase D.2: end-to-end LOT -> WorkOrder -> Signed Delivery Note -> Issued Invoice lineage", () => {
  const tr = createMaterialTraceabilityLedger();
  assert.equal(tr.registerMaterialLot({ ctx, lotId: "LOT-A1", sku: "ALU-SHEET", unit: "m2", qtyMilli: 10000, unitCostCents: 2500 }).ok, true);
  assert.equal(tr.createWorkOrder({ ctx, workOrderId: "WO-2026-01", outputSku: "PANEL-X", unit: "kos", producedQtyMilli: 5000 }).ok, true);

  const cons = tr.consumeLotIntoWorkOrder({ ctx, lotId: "LOT-A1", workOrderId: "WO-2026-01", qtyMilli: 4000 });
  assert.equal(cons.ok, true);
  assert.equal(cons.remainingQtyMilli, 6000);
  assert.equal(cons.consumption.costCents, 10000); // 4.000 m2 * 25.00 EUR = 100.00 EUR

  const dn = tr.linkSignedDeliveryNote({ ctx, deliveryNoteId: "DN-2026-01", workOrderId: "WO-2026-01", deliveredQtyMilli: 3000, signatureSha256: sampleSig });
  assert.equal(dn.ok, true);

  const inv = tr.linkIssuedInvoice({ ctx, invoiceId: "INV-2026-01", deliveryNoteId: "DN-2026-01", invoicedQtyMilli: 3000 });
  assert.equal(inv.ok, true);
  assert.match(inv.invoiceLink.sourceFingerprint, /^[a-f0-9]{64}$/);

  const chain = tr.buildTraceabilityChain({ ctx, invoiceId: "INV-2026-01" });
  assert.equal(chain.workOrder.workOrderId, "WO-2026-01");
  assert.equal(chain.deliveryNote.signatureSha256, sampleSig);
  assert.equal(chain.totalMaterialCostCents, 10000);
  assert.equal(chain.consumedLots.length, 1);
});

test("Phase D.2: blocks over-consumption, over-delivery, over-invoicing, duplicates & cross-tenant access", () => {
  const tr = createMaterialTraceabilityLedger();
  tr.registerMaterialLot({ ctx, lotId: "LOT-B1", sku: "BOLT", unit: "kos", qtyMilli: 2000, unitCostCents: 100 });
  tr.createWorkOrder({ ctx, workOrderId: "WO-2", outputSku: "KIT", unit: "kos", producedQtyMilli: 1000 });

  assert.equal(tr.consumeLotIntoWorkOrder({ ctx, lotId: "LOT-B1", workOrderId: "WO-2", qtyMilli: 2500 }).reason, "LOT_INSUFFICIENT_QUANTITY");
  assert.equal(tr.linkSignedDeliveryNote({ ctx, deliveryNoteId: "DN-2", workOrderId: "WO-2", deliveredQtyMilli: 1500, signatureSha256: sampleSig }).reason, "OVER_DELIVERY_REJECTED");
  assert.equal(tr.linkSignedDeliveryNote({ ctx, deliveryNoteId: "DN-2", workOrderId: "WO-2", deliveredQtyMilli: 1000, signatureSha256: sampleSig }).ok, true);
  assert.equal(tr.linkSignedDeliveryNote({ ctx, deliveryNoteId: "DN-2", workOrderId: "WO-2", deliveredQtyMilli: 100, signatureSha256: sampleSig }).reason, "DUPLICATE_DELIVERY_NOTE_LINK");
  assert.equal(tr.linkIssuedInvoice({ ctx, invoiceId: "INV-2", deliveryNoteId: "DN-2", invoicedQtyMilli: 1200 }).reason, "OVER_INVOICING_REJECTED");
  assert.equal(tr.linkIssuedInvoice({ ctx, invoiceId: "INV-2", deliveryNoteId: "DN-2", invoicedQtyMilli: 1000 }).ok, true);
  assert.equal(tr.linkIssuedInvoice({ ctx, invoiceId: "INV-2", deliveryNoteId: "DN-2", invoicedQtyMilli: 100 }).reason, "DUPLICATE_INVOICE_LINK");

  // Cross-tenant isolation.
  assert.equal(tr.buildTraceabilityChain({ ctx: otherTenantCtx, invoiceId: "INV-2" }), null);
  assert.equal(tr.getAudit({ ctx: otherTenantCtx }).length, 0);
});
