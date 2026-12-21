// VD-SP02 hardened tenant-scoped append-only audit log with secret redaction
// and host authorization checks for querying.

import { assertVerifiedHostContext } from "./profiles.mjs";

const REDACT_KEYS = new Set(["password", "secret", "token", "apiKey", "privateKey", "authorization"]);

function sanitizeDetails(details) {
  if (!details || typeof details !== "object" || Array.isArray(details)) return {};
  const clean = {};
  for (const [k, v] of Object.entries(details)) {
    if (REDACT_KEYS.has(k) || /secret|token|password|key/i.test(k)) {
      clean[k] = "[REDACTED]";
    } else if (typeof v === "string" || typeof v === "number" || typeof v === "boolean" || v === null) {
      clean[k] = v;
    } else {
      clean[k] = "[OBJECT]";
    }
  }
  return clean;
}

export function createAuditLog() {
  const records = [];

  return Object.freeze({
    record({ tenantId, actor = "demo-user", action, targetId = null, revision = null, details = {} }) {
      if (!tenantId) throw new Error("tenantId je obvezen za revizijsko sled.");
      if (!action) throw new Error("action je obvezen za revizijsko sled.");
      const entry = Object.freeze({
        id: `aud-${records.length + 1}`,
        tenantId,
        actor,
        action,
        targetId,
        revision,
        details: Object.freeze(sanitizeDetails(details)),
        timestamp: new Date().toISOString(),
      });
      records.push(entry);
      return entry;
    },

    query({ tenantId, action = null, hostContext = null }) {
      if (!tenantId) throw new Error("tenantId je obvezen za branje revizijske sledi.");
      if (hostContext) {
        assertVerifiedHostContext(hostContext, "uvd.audit.read");
        if (hostContext.tenantId !== tenantId) {
          throw new Error("TENANT_ISOLATION_VIOLATION: neujemanje podjetja pri branju revizijske sledi.");
        }
      }
      return records
        .filter((r) => r.tenantId === tenantId && (!action || r.action === action))
        .map((r) => Object.freeze({ ...r }));
    },

    count(tenantId) {
      return records.filter((r) => r.tenantId === tenantId).length;
    },
  });
}
