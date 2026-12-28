// FinAI SP07 (B03) — Multi-Level BOM & MRP Net-Requirements Engine (isomorphic, synthetic/offline).
// Uses strict integer milli-units (qtyMilli, 1000 = 1.000) and integer minor units (cents).
// Zero floating-point drift, cycle detection, tenant isolation, deep-frozen immutable outputs.

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function assertTenant(tenantId) {
  if (typeof tenantId !== "string" || !tenantId.trim()) {
    throw new Error("TENANT_ID_REQUIRED");
  }
  return tenantId.trim();
}

function assertPositiveInt(value, label) {
  if (!Number.isSafeInteger(value) || value <= 0) {
    throw new Error(`INVALID_${label}: must be a positive safe integer.`);
  }
}

export function createBomMrpEngine() {
  const boms = new Map();

  const keyOf = (tenantId, sku) => `${tenantId}:${String(sku).trim().toUpperCase()}`;

  function detectCycle(tenantId, rootSku, components, visiting = new Set([keyOf(tenantId, rootSku)])) {
    for (const c of components) {
      const childKey = keyOf(tenantId, c.componentSku);
      if (visiting.has(childKey)) return c.componentSku;
      const childBom = boms.get(childKey);
      if (childBom) {
        const nextVisiting = new Set(visiting);
        nextVisiting.add(childKey);
        const nested = detectCycle(tenantId, childBom.parentSku, childBom.components, nextVisiting);
        if (nested) return nested;
      }
    }
    return null;
  }

  return Object.freeze({
    registerBom({ tenantId, parentSku, revision = "1", components }) {
      const tid = assertTenant(tenantId);
      const sku = String(parentSku || "").trim().toUpperCase();
      if (!sku) return { ok: false, reason: "PARENT_SKU_REQUIRED" };
      if (!Array.isArray(components) || components.length === 0) {
        return { ok: false, reason: "COMPONENTS_REQUIRED" };
      }

      const normalized = [];
      for (const item of components) {
        const compSku = String(item?.componentSku || "").trim().toUpperCase();
        if (!compSku) return { ok: false, reason: "COMPONENT_SKU_REQUIRED" };
        assertPositiveInt(item.qtyMilliPerUnit, "QTY_MILLI_PER_UNIT");
        if (item.unitCostCents !== undefined && (!Number.isSafeInteger(item.unitCostCents) || item.unitCostCents < 0)) {
          return { ok: false, reason: "INVALID_UNIT_COST_CENTS" };
        }
        normalized.push(deepFreeze({
          componentSku: compSku,
          qtyMilliPerUnit: item.qtyMilliPerUnit,
          unit: String(item.unit || "kos"),
          unitCostCents: item.unitCostCents ?? 0,
        }));
      }

      const cycleSku = detectCycle(tid, sku, normalized);
      if (cycleSku) {
        return { ok: false, reason: "BOM_CYCLE_DETECTED", cycleSku };
      }

      const bom = deepFreeze({
        tenantId: tid,
        parentSku: sku,
        revision: String(revision),
        components: normalized,
        synthetic: true,
      });
      boms.set(keyOf(tid, sku), bom);
      return { ok: true, bom };
    },

    explodeBom({ tenantId, parentSku, demandQtyMilli, maxDepth = 10 }) {
      const tid = assertTenant(tenantId);
      assertPositiveInt(demandQtyMilli, "DEMAND_QTY_MILLI");
      const rootSku = String(parentSku || "").trim().toUpperCase();
      const rootBom = boms.get(keyOf(tid, rootSku));
      if (!rootBom) return { ok: false, reason: "BOM_NOT_FOUND" };

      const leafTotals = new Map();
      const walk = (bom, parentDemandMilli, depth) => {
        if (depth > maxDepth) {
          throw new Error("BOM_MAX_DEPTH_EXCEEDED");
        }
        for (const comp of bom.components) {
          // Exact integer scaling: ceil(parentDemandMilli * qtyMilliPerUnit / 1000)
          const reqMilli = Math.floor((parentDemandMilli * comp.qtyMilliPerUnit + 999) / 1000);
          const childBom = boms.get(keyOf(tid, comp.componentSku));
          if (childBom) {
            walk(childBom, reqMilli, depth + 1);
          } else {
            const prev = leafTotals.get(comp.componentSku) ?? {
              sku: comp.componentSku,
              unit: comp.unit,
              grossQtyMilli: 0,
              unitCostCents: comp.unitCostCents,
            };
            prev.grossQtyMilli += reqMilli;
            if (comp.unitCostCents > 0) prev.unitCostCents = comp.unitCostCents;
            leafTotals.set(comp.componentSku, prev);
          }
        }
      };

      walk(rootBom, demandQtyMilli, 1);
      const leaves = [...leafTotals.values()]
        .sort((a, b) => a.sku.localeCompare(b.sku))
        .map((r) => deepFreeze(r));
      return deepFreeze({ ok: true, tenantId: tid, parentSku: rootSku, demandQtyMilli, leaves });
    },

    /**
     * Computes net MRP shortages: gross - onHand - onOrder.
     * Returns deterministic purchase-order PROPOSALS (never auto-orders!).
     */
    computeMrpRequirements({ tenantId, parentSku, demandQtyMilli, inventory = {} }) {
      const exploded = this.explodeBom({ tenantId, parentSku, demandQtyMilli });
      if (!exploded.ok) return exploded;

      let totalEstimatedPurchaseCents = 0;
      const requirements = exploded.leaves.map((leaf) => {
        const stock = inventory[leaf.sku] ?? {};
        const onHandMilli = Number.isSafeInteger(stock.onHandMilli) && stock.onHandMilli >= 0 ? stock.onHandMilli : 0;
        const onOrderMilli = Number.isSafeInteger(stock.onOrderMilli) && stock.onOrderMilli >= 0 ? stock.onOrderMilli : 0;
        const netShortageMilli = Math.max(0, leaf.grossQtyMilli - onHandMilli - onOrderMilli);
        const estimatedCostCents = Math.floor((netShortageMilli * leaf.unitCostCents + 500) / 1000);
        totalEstimatedPurchaseCents += estimatedCostCents;
        return deepFreeze({
          sku: leaf.sku,
          unit: leaf.unit,
          grossQtyMilli: leaf.grossQtyMilli,
          onHandMilli,
          onOrderMilli,
          netShortageMilli,
          unitCostCents: leaf.unitCostCents,
          estimatedCostCents,
          action: netShortageMilli > 0 ? "purchase_proposal_required" : "sufficient",
        });
      });

      const proposals = requirements.filter((r) => r.netShortageMilli > 0);
      return deepFreeze({
        ok: true,
        tenantId: exploded.tenantId,
        parentSku: exploded.parentSku,
        demandQtyMilli,
        requirements,
        proposals,
        totalEstimatedPurchaseCents,
        autoOrdered: false,
      });
    },
  });
}
