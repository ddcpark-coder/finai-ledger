// FinAI Phase D.2 — Work-Order Material Traceability & Delivery-Note-to-Invoice Linking.
// Synthetic/offline domain helper for Cycle III.2 (MASTER_PLAN_V4).
// Links: Material LOT -> Work Order -> Finished Goods LOT -> Signed Delivery Note -> Issued Invoice.
// Guarantees:
//   - Strict tenant isolation (companyId enforced on every operation).
//   - Exact integer minor units (cents) and integer milli-units (qtyMilli, 1000 = 1.000) to avoid float drift.
//   - No over-consumption of material LOTs, no over-delivery, no over-invoicing.
//   - Mandatory signed delivery proof digest (SHA-256 hex) when linking delivery notes.
//   - Deep-frozen immutable records and append-only audit trail.

import crypto from "node:crypto";

const SUPPORTED_UNITS = new Set(["kos", "m2", "kg", "l", "ura"]);

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function assertCtx(ctx, perm) {
  if (!ctx || typeof ctx.tenantId !== "string" || !ctx.tenantId.trim()) throw new Error("UNVERIFIED_TENANT");
  if (!ctx || typeof ctx.userId !== "string" || !ctx.userId.trim()) throw new Error("UNVERIFIED_USER");
  const perms = new Set(Array.isArray(ctx.permissions) ? ctx.permissions : []);
  if (perm && !perms.has(perm)) {
    throw new Error(`PERMISSION_DENIED: manjka dovoljenje '${perm}'.`);
  }
}

function assertPositiveInt(value, label) {
  if (!Number.isSafeInteger(value) || value <= 0) {
    throw new Error(`INVALID_${label}: mora biti pozitivno celo število.`);
  }
}

function assertSha256(hex, label) {
  if (typeof hex !== "string" || !/^[a-f0-9]{64}$/i.test(hex.trim())) {
    throw new Error(`INVALID_${label}_SHA256`);
  }
  return hex.trim().toLowerCase();
}

export function createMaterialTraceabilityLedger() {
  const materialLots = new Map();
  const workOrders = new Map();
  const consumptions = [];
  const deliveryLinks = new Map();
  const invoiceLinks = new Map();
  const audit = [];

  const k = (tenantId, id) => `${tenantId}:${String(id).trim()}`;
  const log = (ctx, action, details) => {
    audit.push(deepFreeze({
      id: `trc-aud-${audit.length + 1}`,
      tenantId: ctx.tenantId,
      actor: ctx.userId,
      action,
      ...details,
      timestamp: new Date().toISOString(),
    }));
  };

  return Object.freeze({
    registerMaterialLot({ ctx, lotId, sku, unit = "kos", qtyMilli, unitCostCents }) {
      assertCtx(ctx, "inventory.write");
      if (!lotId || !sku) return { ok: false, reason: "LOT_AND_SKU_REQUIRED" };
      if (!SUPPORTED_UNITS.has(unit)) return { ok: false, reason: "UNSUPPORTED_UNIT" };
      assertPositiveInt(qtyMilli, "QTY_MILLI");
      if (!Number.isSafeInteger(unitCostCents) || unitCostCents < 0) return { ok: false, reason: "INVALID_UNIT_COST" };

      const key = k(ctx.tenantId, lotId);
      if (materialLots.has(key)) return { ok: false, reason: "DUPLICATE_LOT_ID" };

      const lot = deepFreeze({
        lotId: String(lotId).trim(),
        tenantId: ctx.tenantId,
        sku: String(sku).trim(),
        unit,
        initialQtyMilli: qtyMilli,
        remainingQtyMilli: qtyMilli,
        unitCostCents,
        synthetic: true,
      });
      materialLots.set(key, lot);
      log(ctx, "lot.registered", { lotId: lot.lotId, sku: lot.sku, qtyMilli });
      return { ok: true, lot };
    },

    createWorkOrder({ ctx, workOrderId, outputSku, unit = "kos", producedQtyMilli }) {
      assertCtx(ctx, "production.write");
      if (!workOrderId || !outputSku) return { ok: false, reason: "WORK_ORDER_AND_SKU_REQUIRED" };
      if (!SUPPORTED_UNITS.has(unit)) return { ok: false, reason: "UNSUPPORTED_UNIT" };
      assertPositiveInt(producedQtyMilli, "PRODUCED_QTY_MILLI");

      const key = k(ctx.tenantId, workOrderId);
      if (workOrders.has(key)) return { ok: false, reason: "DUPLICATE_WORK_ORDER_ID" };

      const wo = deepFreeze({
        workOrderId: String(workOrderId).trim(),
        tenantId: ctx.tenantId,
        outputSku: String(outputSku).trim(),
        unit,
        producedQtyMilli,
        deliveredQtyMilli: 0,
        status: "open",
        synthetic: true,
      });
      workOrders.set(key, wo);
      log(ctx, "work_order.created", { workOrderId: wo.workOrderId, outputSku: wo.outputSku, producedQtyMilli });
      return { ok: true, workOrder: wo };
    },

    consumeLotIntoWorkOrder({ ctx, lotId, workOrderId, qtyMilli }) {
      assertCtx(ctx, "production.write");
      assertPositiveInt(qtyMilli, "QTY_MILLI");

      const lotKey = k(ctx.tenantId, lotId);
      const woKey = k(ctx.tenantId, workOrderId);
      const lot = materialLots.get(lotKey);
      const wo = workOrders.get(woKey);
      if (!lot) return { ok: false, reason: "LOT_NOT_FOUND" };
      if (!wo) return { ok: false, reason: "WORK_ORDER_NOT_FOUND" };
      if (qtyMilli > lot.remainingQtyMilli) {
        return { ok: false, reason: "LOT_INSUFFICIENT_QUANTITY", remainingQtyMilli: lot.remainingQtyMilli };
      }

      const costCents = Math.floor((lot.unitCostCents * qtyMilli + 500) / 1000);
      const updatedLot = deepFreeze({ ...lot, remainingQtyMilli: lot.remainingQtyMilli - qtyMilli });
      materialLots.set(lotKey, updatedLot);

      const rec = deepFreeze({
        id: `cons-${consumptions.length + 1}`,
        tenantId: ctx.tenantId,
        lotId: lot.lotId,
        workOrderId: wo.workOrderId,
        qtyMilli,
        unit: lot.unit,
        costCents,
      });
      consumptions.push(rec);
      log(ctx, "lot.consumed", { lotId: lot.lotId, workOrderId: wo.workOrderId, qtyMilli, costCents });
      return { ok: true, consumption: rec, remainingQtyMilli: updatedLot.remainingQtyMilli };
    },

    linkSignedDeliveryNote({ ctx, deliveryNoteId, workOrderId, deliveredQtyMilli, signatureSha256 }) {
      assertCtx(ctx, "delivery.link");
      assertPositiveInt(deliveredQtyMilli, "DELIVERED_QTY_MILLI");
      const digest = assertSha256(signatureSha256, "SIGNATURE");

      const dnKey = k(ctx.tenantId, deliveryNoteId);
      if (deliveryLinks.has(dnKey)) return { ok: false, reason: "DUPLICATE_DELIVERY_NOTE_LINK" };
      const woKey = k(ctx.tenantId, workOrderId);
      const wo = workOrders.get(woKey);
      if (!wo) return { ok: false, reason: "WORK_ORDER_NOT_FOUND" };
      if (wo.deliveredQtyMilli + deliveredQtyMilli > wo.producedQtyMilli) {
        return { ok: false, reason: "OVER_DELIVERY_REJECTED", remainingQtyMilli: wo.producedQtyMilli - wo.deliveredQtyMilli };
      }

      const updatedWo = deepFreeze({ ...wo, deliveredQtyMilli: wo.deliveredQtyMilli + deliveredQtyMilli });
      workOrders.set(woKey, updatedWo);

      const link = deepFreeze({
        deliveryNoteId: String(deliveryNoteId).trim(),
        tenantId: ctx.tenantId,
        workOrderId: wo.workOrderId,
        deliveredQtyMilli,
        invoicedQtyMilli: 0,
        unit: wo.unit,
        signatureSha256: digest,
        linkedBy: ctx.userId,
        synthetic: true,
      });
      deliveryLinks.set(dnKey, link);
      log(ctx, "delivery.linked", { deliveryNoteId: link.deliveryNoteId, workOrderId: wo.workOrderId, deliveredQtyMilli, signatureSha256: digest });
      return { ok: true, deliveryLink: link };
    },

    linkIssuedInvoice({ ctx, invoiceId, deliveryNoteId, invoicedQtyMilli }) {
      assertCtx(ctx, "invoice.link");
      assertPositiveInt(invoicedQtyMilli, "INVOICED_QTY_MILLI");

      const invKey = k(ctx.tenantId, invoiceId);
      if (invoiceLinks.has(invKey)) return { ok: false, reason: "DUPLICATE_INVOICE_LINK" };
      const dnKey = k(ctx.tenantId, deliveryNoteId);
      const dn = deliveryLinks.get(dnKey);
      if (!dn) return { ok: false, reason: "DELIVERY_NOTE_NOT_FOUND" };
      if (dn.invoicedQtyMilli + invoicedQtyMilli > dn.deliveredQtyMilli) {
        return { ok: false, reason: "OVER_INVOICING_REJECTED", remainingQtyMilli: dn.deliveredQtyMilli - dn.invoicedQtyMilli };
      }

      const updatedDn = deepFreeze({ ...dn, invoicedQtyMilli: dn.invoicedQtyMilli + invoicedQtyMilli });
      deliveryLinks.set(dnKey, updatedDn);

      const linkHash = crypto.createHash("sha256")
        .update(`${ctx.tenantId}:${invoiceId}:${dn.deliveryNoteId}:${dn.workOrderId}:${dn.signatureSha256}:${invoicedQtyMilli}`)
        .digest("hex");

      const link = deepFreeze({
        invoiceId: String(invoiceId).trim(),
        tenantId: ctx.tenantId,
        deliveryNoteId: dn.deliveryNoteId,
        workOrderId: dn.workOrderId,
        invoicedQtyMilli,
        unit: dn.unit,
        sourceFingerprint: linkHash,
        linkedBy: ctx.userId,
        synthetic: true,
      });
      invoiceLinks.set(invKey, link);
      log(ctx, "invoice.linked", { invoiceId: link.invoiceId, deliveryNoteId: dn.deliveryNoteId, invoicedQtyMilli, sourceFingerprint: linkHash });
      return { ok: true, invoiceLink: link };
    },

    buildTraceabilityChain({ ctx, invoiceId }) {
      assertCtx(ctx, "inventory.read");
      const inv = invoiceLinks.get(k(ctx.tenantId, invoiceId));
      if (!inv) return null;
      const dn = deliveryLinks.get(k(ctx.tenantId, inv.deliveryNoteId));
      const wo = workOrders.get(k(ctx.tenantId, inv.workOrderId));
      const usedLots = consumptions.filter((c) => c.tenantId === ctx.tenantId && c.workOrderId === inv.workOrderId);
      const totalMaterialCostCents = usedLots.reduce((acc, c) => acc + c.costCents, 0);
      return deepFreeze({
        tenantId: ctx.tenantId,
        invoice: inv,
        deliveryNote: dn,
        workOrder: wo,
        consumedLots: usedLots,
        totalMaterialCostCents,
      });
    },

    getAudit({ ctx }) {
      assertCtx(ctx, "inventory.read");
      return deepFreeze(audit.filter((a) => a.tenantId === ctx.tenantId));
    },
  });
}
