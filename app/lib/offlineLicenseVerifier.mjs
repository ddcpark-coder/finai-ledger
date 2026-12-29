// FinAI SP09 (P18) — Offline Tenant-Scoped License Verifier (fail-closed).
// Pure verification contract; zero billing, payment, or live key material.

function canonicalString(value) {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map(canonicalString).join(",")}]`;
  const keys = Object.keys(value).sort();
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonicalString(value[k])}`).join(",")}}`;
}

export function verifyOfflineLicense({
  license,
  expectedTenantId,
  requiredModule = null,
  activeUserCount = 1,
  nowIso = new Date().toISOString(),
  revokedIds = new Set(),
  verifySignature,
}) {
  if (typeof verifySignature !== "function") {
    return { valid: false, reason: "TRUSTED_VERIFIER_REQUIRED" };
  }
  if (!license || typeof license !== "object" || !license.payload || typeof license.signature !== "string") {
    return { valid: false, reason: "INVALID_LICENSE_FORMAT" };
  }
  const p = license.payload;
  if (!p.licenseId || typeof p.licenseId !== "string") {
    return { valid: false, reason: "LICENSE_ID_REQUIRED" };
  }
  if (revokedIds.has(p.licenseId)) {
    return { valid: false, reason: "LICENSE_REVOKED" };
  }
  if (!expectedTenantId || p.tenantId !== expectedTenantId) {
    return { valid: false, reason: "LICENSE_TENANT_MISMATCH" };
  }

  const nowMs = Date.parse(nowIso);
  const startMs = Date.parse(p.notBefore);
  const endMs = Date.parse(p.expiresAt);
  if (!Number.isFinite(nowMs) || !Number.isFinite(startMs) || !Number.isFinite(endMs)) {
    return { valid: false, reason: "INVALID_VALIDITY_WINDOW" };
  }
  if (nowMs < startMs) return { valid: false, reason: "LICENSE_NOT_YET_VALID" };
  if (nowMs > endMs) return { valid: false, reason: "LICENSE_EXPIRED" };

  if (!Number.isSafeInteger(p.maxUsers) || p.maxUsers < 1 || activeUserCount > p.maxUsers) {
    return { valid: false, reason: "USER_SEAT_LIMIT_EXCEEDED" };
  }
  const modules = Array.isArray(p.modules) ? p.modules : [];
  if (requiredModule && !modules.includes(requiredModule)) {
    return { valid: false, reason: "MODULE_NOT_LICENSED" };
  }

  let sigOk = false;
  try {
    sigOk = verifySignature(canonicalString(p), license.signature, p.issuerKeyId ?? null) === true;
  } catch {
    sigOk = false;
  }
  if (!sigOk) {
    return { valid: false, reason: "LICENSE_SIGNATURE_INVALID" };
  }

  return Object.freeze({
    valid: true,
    licenseId: p.licenseId,
    tenantId: p.tenantId,
    modules: Object.freeze([...modules]),
    maxUsers: p.maxUsers,
    expiresAt: p.expiresAt,
  });
}
