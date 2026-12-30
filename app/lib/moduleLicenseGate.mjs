// FinAI Cycle VII-A (P17 + P18) — Integrated Module Entitlement & Offline License Gate.
// Enforces module activation AND valid signed license INSIDE business logic (not just UI menus).
// Fail-closed, tenant-isolated, append-only audit trail. Zero billing or payment code.

import { verifyOfflineLicense } from "./offlineLicenseVerifier.mjs";
import { createEntitlementRegistry } from "./moduleEntitlements.mjs";

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

export function createModuleLicenseGate({
  entitlements = createEntitlementRegistry(),
  verifySignature,
  revokedLicenseIds = new Set(),
} = {}) {
  const audit = [];

  function log(tenantId, action, moduleId, details = {}) {
    audit.push(deepFreeze({
      id: `gate-aud-${audit.length + 1}`,
      tenantId: String(tenantId || ""),
      action,
      moduleId: moduleId ?? null,
      ...details,
      at: new Date().toISOString(),
    }));
  }

  return Object.freeze({
    entitlements,

    checkAccess({ tenantId, moduleId, license, activeUserCount = 1, nowIso = new Date().toISOString() }) {
      const licResult = verifyOfflineLicense({
        license,
        expectedTenantId: tenantId,
        requiredModule: moduleId,
        activeUserCount,
        nowIso,
        revokedIds: revokedLicenseIds,
        verifySignature,
      });
      if (!licResult.valid) {
        log(tenantId, "access.denied", moduleId, { reason: licResult.reason });
        return deepFreeze({ allowed: false, reason: licResult.reason, source: "license" });
      }
      if (!entitlements.isEnabled({ tenantId, moduleId })) {
        log(tenantId, "access.denied", moduleId, { reason: "MODULE_NOT_ACTIVATED" });
        return deepFreeze({ allowed: false, reason: "MODULE_NOT_ACTIVATED", source: "entitlement" });
      }
      log(tenantId, "access.allowed", moduleId, { licenseId: licResult.licenseId });
      return deepFreeze({ allowed: true, tenantId, moduleId, licenseId: licResult.licenseId });
    },

    assertAccess(args) {
      const res = this.checkAccess(args);
      if (!res.allowed) {
        throw new Error(`MODULE_ACCESS_DENIED:${res.reason}`);
      }
      return res;
    },

    activateLicensedModule({ tenantId, moduleId, license, activeUserCount = 1, nowIso = new Date().toISOString() }) {
      const licResult = verifyOfflineLicense({
        license,
        expectedTenantId: tenantId,
        requiredModule: moduleId,
        activeUserCount,
        nowIso,
        revokedIds: revokedLicenseIds,
        verifySignature,
      });
      if (!licResult.valid) {
        log(tenantId, "module.activate_denied", moduleId, { reason: licResult.reason });
        return deepFreeze({ ok: false, reason: licResult.reason });
      }
      const activated = entitlements.activate({ tenantId, moduleId });
      log(tenantId, activated.ok ? "module.activated" : "module.activate_denied", moduleId, {
        reason: activated.reason ?? "OK",
      });
      return deepFreeze(activated);
    },

    deactivatePreservingData({ tenantId, moduleId }) {
      const res = entitlements.deactivate({ tenantId, moduleId });
      log(tenantId, res.ok ? "module.deactivated_data_preserved" : "module.deactivate_denied", moduleId, {
        reason: res.reason ?? "OK",
        dataPreserved: true,
      });
      return deepFreeze({ ...res, dataPreserved: true });
    },

    revokeLicense({ tenantId, licenseId }) {
      if (!licenseId || typeof licenseId !== "string") return { ok: false, reason: "LICENSE_ID_REQUIRED" };
      revokedLicenseIds.add(licenseId);
      log(tenantId, "license.revoked", null, { licenseId });
      return { ok: true, licenseId };
    },

    getAudit(tenantId) {
      if (!tenantId) return [];
      return deepFreeze(audit.filter((a) => a.tenantId === tenantId));
    },
  });
}
