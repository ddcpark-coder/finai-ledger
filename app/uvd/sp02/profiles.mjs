// VD-SP02 hardened hierarchical configuration profiles (system -> tenant -> role -> user),
// trusted external locks, strict deny-by-default permissions, verified identity,
// tenant isolation, and final merged config validation.

import { cloneConfig, findNodeById } from "../core/defaults.mjs";
import { createDefaultRegistries } from "../core/registries.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";

export const PROFILE_LAYERS = Object.freeze(["system", "tenant", "role", "user"]);
const LAYER_RANK = Object.freeze({ system: 0, tenant: 1, role: 2, user: 3 });

// Unforgeable module-private brand: plain JSON objects cannot spoof a verified hostContext.
const VERIFIED_HOST_BRAND = Symbol("uvd.verifiedHostContext");

export function createVerifiedHostContext({ tenantId, userId, role, permissions = [] }) {
  for (const [k, v] of [["tenantId", tenantId], ["userId", userId], ["role", role]]) {
    if (typeof v !== "string" || v.trim().length === 0) {
      throw new Error(`UNVERIFIED_HOST_CONTEXT: '${k}' mora biti neprazen niz.`);
    }
  }
  const safePerms = Object.freeze(
    Array.isArray(permissions) ? [...new Set(permissions.filter((p) => typeof p === "string" && p.length > 0))] : []
  );
  return Object.freeze({
    [VERIFIED_HOST_BRAND]: true,
    verified: true,
    tenantId: tenantId.trim(),
    userId: userId.trim(),
    role: role.trim(),
    permissions: safePerms,
  });
}

export function isVerifiedHostContext(hostContext) {
  return Boolean(hostContext && typeof hostContext === "object" && hostContext[VERIFIED_HOST_BRAND] === true);
}

export function assertVerifiedHostContext(hostContext, requiredPermission = null, options = {}) {
  if (!hostContext || typeof hostContext !== "object") {
    throw new Error("UNVERIFIED_HOST_CONTEXT: Manjka hostContext.");
  }
  if (hostContext.verified !== true) {
    throw new Error("UNVERIFIED_HOST_CONTEXT: Identiteta ni preverjena (verified !== true).");
  }
  if (options.requireBrand === true && !isVerifiedHostContext(hostContext)) {
    throw new Error("UNVERIFIED_HOST_CONTEXT: Nepreverjen ali ponarejen hostContext (manjka zaupanja vreden žig).");
  }
  for (const field of ["tenantId", "userId", "role"]) {
    if (typeof hostContext[field] !== "string" || hostContext[field].trim().length === 0) {
      throw new Error(`UNVERIFIED_HOST_CONTEXT: Manjka preverjeno polje '${field}'.`);
    }
  }
  const perms = new Set(Array.isArray(hostContext.permissions) ? hostContext.permissions : []);
  if (requiredPermission && !perms.has(requiredPermission)) {
    throw new Error(`PERMISSION_DENIED: Manjka dovoljenje '${requiredPermission}'.`);
  }
  return perms;
}

export function createTrustedLockRegistry(initialLocks = []) {
  const locks = new Map();
  for (const item of initialLocks) {
    if (!item || typeof item.nodeId !== "string") continue;
    locks.set(item.nodeId, Object.freeze({
      nodeId: item.nodeId,
      lockedProperties: Object.freeze(Array.isArray(item.lockedProperties) ? [...item.lockedProperties] : ["*"]),
      reason: String(item.reason || "Zaupanja vredni sistemski zaklep"),
      sourceLayer: PROFILE_LAYERS.includes(item.sourceLayer) ? item.sourceLayer : "system",
    }));
  }
  return Object.freeze({
    isLockedForLayer(nodeId, property = "*", actingLayer = "user") {
      const entry = locks.get(nodeId);
      if (!entry) return false;
      const propLocked = entry.lockedProperties.includes("*") || entry.lockedProperties.includes(property);
      if (!propLocked) return false;
      // Higher-authority locks (lower rank number) cannot be overridden by lower layers.
      return LAYER_RANK[actingLayer] > LAYER_RANK[entry.sourceLayer];
    },
    isLocked(nodeId, property = "*") {
      return this.isLockedForLayer(nodeId, property, "user");
    },
    get(nodeId) {
      return locks.get(nodeId) ?? null;
    },
    list() {
      return [...locks.values()];
    },
  });
}

function isPlainObject(v) {
  return v !== null && typeof v === "object" && !Array.isArray(v);
}

function applyNodeOverride(targetConfig, override, trustedLocks, violations, layerName) {
  if (!override || typeof override.nodeId !== "string") return;
  const node = findNodeById(targetConfig.root, override.nodeId);
  if (!node) return;

  const fields = isPlainObject(override.set) ? override.set : {};

  for (const [key, value] of Object.entries(fields)) {
    if (key === "id" || key === "type" || key === "children" || key === "locked" || key === "lockReason") {
      violations.push({
        code: "DISALLOWED_OVERRIDE_FIELD",
        layer: layerName,
        nodeId: override.nodeId,
        field: key,
        message: `Polje '${key}' ni dovoljeno prepisovati prek profila.`,
      });
      continue;
    }

    if (trustedLocks.isLockedForLayer(override.nodeId, key, layerName)) {
      violations.push({
        code: "TRUSTED_LOCK_VIOLATION",
        layer: layerName,
        nodeId: override.nodeId,
        field: key,
        message: `Vozlišče '${override.nodeId}' (${key}) je zaklenjeno z zaupanja vrednim zaklepom višjega sloja.`,
      });
      continue;
    }

    if ((key === "props" || key === "style" || key === "geometry") && isPlainObject(value)) {
      node[key] = { ...(isPlainObject(node[key]) ? node[key] : {}), ...cloneConfig(value) };
    } else {
      node[key] = cloneConfig(value);
    }
  }
}

export function resolveProfileHierarchy({
  systemConfig,
  tenantProfile = null,
  roleProfile = null,
  userProfile = null,
  trustedLocks = createTrustedLockRegistry(),
  hostContext = null,
  registries = null,
}) {
  // Strictly require verified, unforgeable hostContext. Deny-by-default permissions.
  const allowedPermissions = assertVerifiedHostContext(hostContext, null, { requireBrand: true });
  const canCustomize = allowedPermissions.has("uvd.customize");
  const effectiveRegistries = registries ?? createDefaultRegistries();

  const resolved = cloneConfig(systemConfig);
  resolved.scope = {
    ...(resolved.scope ?? {}),
    companyId: hostContext.tenantId,
  };
  const violations = [];
  const appliedLayers = ["system"];

  if (tenantProfile) {
    if (typeof tenantProfile.tenantId !== "string" || tenantProfile.tenantId !== hostContext.tenantId) {
      throw new Error(`TENANT_ISOLATION_VIOLATION: profil pripada '${tenantProfile.tenantId}', aktivno podjetje je '${hostContext.tenantId}'.`);
    }
    if (tenantProfile.theme) resolved.theme = tenantProfile.theme;
    if (tenantProfile.locale) resolved.locale = tenantProfile.locale;
    if (isPlainObject(tenantProfile.tokens)) {
      resolved.tokens = { ...(resolved.tokens ?? {}), ...tenantProfile.tokens };
    }
    for (const ov of tenantProfile.overrides ?? []) {
      applyNodeOverride(resolved, ov, trustedLocks, violations, "tenant");
    }
    appliedLayers.push("tenant");
  }

  if (roleProfile) {
    if (typeof roleProfile.tenantId !== "string" || roleProfile.tenantId !== hostContext.tenantId) {
      throw new Error("TENANT_ISOLATION_VIOLATION: vlogovni profil mora vsebovati ujemajoč tenantId.");
    }
    if (typeof roleProfile.role !== "string" || roleProfile.role !== hostContext.role) {
      throw new Error(`ROLE_MISMATCH: vlogovni profil '${roleProfile.role}' ne ustreza vlogi '${hostContext.role}'.`);
    }
    if (roleProfile.density) resolved.density = roleProfile.density;
    for (const ov of roleProfile.overrides ?? []) {
      applyNodeOverride(resolved, ov, trustedLocks, violations, "role");
    }
    appliedLayers.push("role");
  }

  if (userProfile) {
    if (typeof userProfile.tenantId !== "string" || userProfile.tenantId !== hostContext.tenantId) {
      throw new Error("TENANT_ISOLATION_VIOLATION: uporabniški profil mora vsebovati ujemajoč tenantId.");
    }
    if (typeof userProfile.userId !== "string" || userProfile.userId !== hostContext.userId) {
      throw new Error("USER_MISMATCH: uporabniški profil mora vsebovati ujemajoč userId.");
    }
    if (!canCustomize) {
      violations.push({
        code: "PERMISSION_DENIED",
        layer: "user",
        message: "Deny-by-default: uporabnik nima pravice 'uvd.customize'.",
      });
    } else {
      if (userProfile.theme) resolved.theme = userProfile.theme;
      if (userProfile.locale) resolved.locale = userProfile.locale;
      if (userProfile.density) resolved.density = userProfile.density;
      for (const ov of userProfile.overrides ?? []) {
        applyNodeOverride(resolved, ov, trustedLocks, violations, "user");
      }
      appliedLayers.push("user");
    }
  }

  // Validate final merged configuration (fail closed if invalid).
  const validation = validateLayoutConfig(resolved, effectiveRegistries);

  return {
    config: validation.valid ? resolved : cloneConfig(systemConfig),
    valid: validation.valid,
    validation,
    appliedLayers,
    violations,
    trustedLocks: trustedLocks.list(),
  };
}
