// VD-SP02 hierarchical configuration profiles (system -> tenant -> role -> user),
// trusted external locks, tenant isolation, and host-enforced permission checks.
// SECURITY: never trust locks or permissions embedded inside user-editable config.

import { cloneConfig, findNodeById } from "../core/defaults.mjs";

export const PROFILE_LAYERS = Object.freeze(["system", "tenant", "role", "user"]);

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
    isLocked(nodeId, property = "*") {
      const entry = locks.get(nodeId);
      if (!entry) return false;
      return entry.lockedProperties.includes("*") || entry.lockedProperties.includes(property);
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

  const isLowerTrustLayer = layerName === "role" || layerName === "user";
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

    if (isLowerTrustLayer && trustedLocks.isLocked(override.nodeId, key)) {
      violations.push({
        code: "TRUSTED_LOCK_VIOLATION",
        layer: layerName,
        nodeId: override.nodeId,
        field: key,
        message: `Vozlišče '${override.nodeId}' (${key}) je zaklenjeno z zaupanja vrednim zaklepom.`,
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
}) {
  if (!hostContext || typeof hostContext.tenantId !== "string" || !hostContext.tenantId) {
    throw new Error("Manjka zaupanja vreden hostContext.tenantId.");
  }

  const allowedPermissions = new Set(Array.isArray(hostContext.permissions) ? hostContext.permissions : []);
  const canCustomize = allowedPermissions.size === 0 || allowedPermissions.has("uvd.customize");

  const resolved = cloneConfig(systemConfig);
  resolved.scope = {
    ...(resolved.scope ?? {}),
    companyId: hostContext.tenantId,
  };
  const violations = [];
  const appliedLayers = ["system"];

  if (tenantProfile) {
    if (tenantProfile.tenantId !== hostContext.tenantId) {
      throw new Error(`Kršitev izolacije podjetij: profil pripada '${tenantProfile.tenantId}', aktivno podjetje je '${hostContext.tenantId}'.`);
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
    if (roleProfile.tenantId && roleProfile.tenantId !== hostContext.tenantId) {
      throw new Error("Kršitev izolacije podjetij v vlogovnem profilu.");
    }
    if (roleProfile.role && hostContext.role && roleProfile.role !== hostContext.role) {
      throw new Error(`Vlogovni profil '${roleProfile.role}' ne ustreza vlogi uporabnika '${hostContext.role}'.`);
    }
    if (roleProfile.density) resolved.density = roleProfile.density;
    for (const ov of roleProfile.overrides ?? []) {
      applyNodeOverride(resolved, ov, trustedLocks, violations, "role");
    }
    appliedLayers.push("role");
  }

  if (userProfile) {
    if (userProfile.tenantId && userProfile.tenantId !== hostContext.tenantId) {
      throw new Error("Kršitev izolacije podjetij v uporabniškem profilu.");
    }
    if (hostContext.userId && userProfile.userId && userProfile.userId !== hostContext.userId) {
      throw new Error("Uporabniški profil ne pripada aktivnemu uporabniku.");
    }
    if (!canCustomize) {
      violations.push({
        code: "PERMISSION_DENIED",
        layer: "user",
        message: "Uporabnik nima pravice 'uvd.customize' za uporabniške prilagoditve.",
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

  return {
    config: resolved,
    appliedLayers,
    violations,
    trustedLocks: trustedLocks.list(),
  };
}
