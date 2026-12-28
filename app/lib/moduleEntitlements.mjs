// FinAI P17 — Tenant-Scoped Modular Activation & Entitlement Checker (deny-by-default).
// Pure presentation/gate contract using explicit dependency graph; zero billing/payment code.

export const MODULE_CATALOG = Object.freeze({
  core_ledger: Object.freeze({ id: "core_ledger", dependsOn: Object.freeze([]) }),
  crm_partners: Object.freeze({ id: "crm_partners", dependsOn: Object.freeze(["core_ledger"]) }),
  dms_archive: Object.freeze({ id: "dms_archive", dependsOn: Object.freeze(["core_ledger"]) }),
  banking: Object.freeze({ id: "banking", dependsOn: Object.freeze(["core_ledger"]) }),
  inventory_bom: Object.freeze({ id: "inventory_bom", dependsOn: Object.freeze(["core_ledger"]) }),
  production_wo: Object.freeze({ id: "production_wo", dependsOn: Object.freeze(["inventory_bom"]) }),
  mobile_field: Object.freeze({ id: "mobile_field", dependsOn: Object.freeze(["dms_archive", "inventory_bom"]) }),
  vat_ddv: Object.freeze({ id: "vat_ddv", dependsOn: Object.freeze(["core_ledger"]) }),
  uvd_studio: Object.freeze({ id: "uvd_studio", dependsOn: Object.freeze([]) }),
});

export function createEntitlementRegistry() {
  const tenantModules = new Map();

  return Object.freeze({
    activate({ tenantId, moduleId }) {
      if (typeof tenantId !== "string" || !tenantId.trim()) {
        return { ok: false, reason: "TENANT_ID_REQUIRED" };
      }
      const meta = MODULE_CATALOG[moduleId];
      if (!meta) return { ok: false, reason: "UNKNOWN_MODULE" };

      const active = tenantModules.get(tenantId.trim()) ?? new Set();
      const missingDeps = meta.dependsOn.filter((dep) => !active.has(dep));
      if (missingDeps.length > 0) {
        return { ok: false, reason: "MISSING_DEPENDENCIES", missingDeps };
      }

      active.add(moduleId);
      tenantModules.set(tenantId.trim(), active);
      return { ok: true, tenantId: tenantId.trim(), moduleId, activeModules: [...active].sort() };
    },

    deactivate({ tenantId, moduleId }) {
      if (typeof tenantId !== "string" || !tenantId.trim()) {
        return { ok: false, reason: "TENANT_ID_REQUIRED" };
      }
      const active = tenantModules.get(tenantId.trim()) ?? new Set();
      const dependents = Object.values(MODULE_CATALOG)
        .filter((m) => active.has(m.id) && m.dependsOn.includes(moduleId))
        .map((m) => m.id);
      if (dependents.length > 0) {
        return { ok: false, reason: "HAS_ACTIVE_DEPENDENTS", dependents };
      }
      active.delete(moduleId);
      tenantModules.set(tenantId.trim(), active);
      return { ok: true, tenantId: tenantId.trim(), moduleId, activeModules: [...active].sort() };
    },

    isEnabled({ tenantId, moduleId }) {
      // Deny-by-default.
      if (typeof tenantId !== "string" || !tenantId.trim()) return false;
      const active = tenantModules.get(tenantId.trim());
      return Boolean(active && active.has(moduleId));
    },

    listEnabled(tenantId) {
      if (typeof tenantId !== "string" || !tenantId.trim()) return [];
      return [...(tenantModules.get(tenantId.trim()) ?? [])].sort();
    },
  });
}
