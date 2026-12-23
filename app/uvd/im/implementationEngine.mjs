// UVD V4.1 RC03.1 — Universal Implementation Engine (IM01–IM16 + full SEC01–SEC08).
// Modes:
//   A = Personal Implementation (isolated per project+target+tenant+user+screen)
//   B = System Implementation (SYSTEM -> TENANT -> ROLE -> USER, authoritative locks, audit, WAL tx)
//   C = Development Implementation (registered repo & exact config files, real SHA-256 over UTF-8,
//       mandatory baseCommit verification when preparing real writes; never fakes remote writes)

import { cloneConfig } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import { assertVerifiedHostContext, createTrustedLockRegistry } from "../sp02/profiles.mjs";
import { diffConfigs } from "../sp02/versioning.mjs";
import { createAuditLog } from "../sp02/auditLog.mjs";

export const IMPLEMENTATION_MODES = Object.freeze(["A", "B", "C"]);
export const IMPLEMENTATION_TARGETS = Object.freeze(["WEB", "Windows", "Mobile"]);
export const SUPPORTED_CONTAINER_TYPES = Object.freeze([
  "grid",
  "stack",
  "flex",
  "split",
  "dock",
  "tabs",
  "absolute",
]);

const UTF8_ENCODER = new TextEncoder();
const LAYER_RANK = Object.freeze({ system: 0, tenant: 1, role: 2, user: 3 });

// SEC08: Restrict Mode C strictly to explicitly registered configuration files (no code files / globs).
export const REGISTERED_REPOS = Object.freeze({
  "finai-ledger": Object.freeze({
    repo: "ddcpark-coder/finai-ledger",
    allowedConfigFiles: Object.freeze([
      "app/uvd/releases/issued-invoices.uvdprofile",
      "app/uvd/releases/main-window.uvdprofile",
      "app/uvd/releases/uvd-studio.uvdprofile",
      "app/uvd/profiles/system-default.uvdprofile",
      "docs/uvd/exports/issued-invoices.uvd.json",
    ]),
    allowAutoProductionDeploy: false,
  }),
});

export const FINAI_SCREEN_REGISTRY = Object.freeze([
  Object.freeze({
    id: "finai.screen.issued_invoices",
    projectId: "finai-ledger",
    target: "WEB",
    supportedTargets: Object.freeze(["WEB", "Mobile"]),
    labelSl: "Izdani računi (dejanski FinAI zaslon)",
    labelEn: "Issued invoices (real FinAI screen)",
    sourceFile: "app/issued/IssuedInvoicesWorkspace.jsx",
    stableComponentIds: Object.freeze([
      "issued.business_chain",
      "issued.toolbar",
      "issued.flow",
      "issued.list",
      "issued.detail",
      "issued.actions.create",
      "issued.actions.issue",
      "issued.actions.send",
    ]),
  }),
  Object.freeze({
    id: "finai.windows.main_window",
    projectId: "finai-ledger",
    target: "Windows",
    supportedTargets: Object.freeze(["Windows"]),
    labelSl: "Glavno Windows okno (dejanski FinAI zaslon)",
    labelEn: "Main Windows Form (real FinAI screen)",
    sourceFile: "desktop/windows/MainWindow.cs",
    stableComponentIds: Object.freeze([
      "win.toolbar.brand",
      "win.toolbar.status",
      "win.toolbar.secureOrders",
      "win.toolbar.export",
      "win.toolbar.restore",
      "win.toolbar.refresh",
      "win.toolbar.zoomOut",
      "win.toolbar.zoomReset",
      "win.toolbar.zoomIn",
      "win.layout.top",
      "win.layout.root",
    ]),
  }),
  Object.freeze({
    id: "finai.screen.uvd_studio",
    projectId: "finai-ledger",
    target: "WEB",
    supportedTargets: Object.freeze(["WEB", "Mobile"]),
    labelSl: "UVD Studio (/uvd/)",
    labelEn: "UVD Studio (/uvd/)",
    sourceFile: "app/uvd/components/UvdStudio.jsx",
    stableComponentIds: Object.freeze([
      "root-grid",
      "widget-kpi-1",
      "widget-kpi-2",
      "widget-alerts",
      "widget-invoices",
      "widget-cashflow",
    ]),
  }),
]);

// SEC03: Injective collision-free encoding for storage key segments.
// encodeURIComponent always escapes ':', so joining segments with ':' cannot collide.
function encodeKeySegment(value, label) {
  if (typeof value !== "string" || value.trim().length === 0) {
    throw new Error(`INVALID_SCOPE_IDENTIFIER: '${label}' mora biti neprazen niz.`);
  }
  return encodeURIComponent(value.trim());
}

export function runtimeConfigKey({
  projectId = "finai-ledger",
  target = "WEB",
  tenantId,
  userId = null,
  screenId,
  mode = "A",
}) {
  const modeSeg = mode === "B" ? "system" : "personal";
  const userSeg = mode === "B" ? "__system__" : encodeKeySegment(userId, "userId");
  return [
    "finai",
    "uvd",
    "rc03",
    "runtime",
    "v2",
    modeSeg,
    `p-${encodeKeySegment(projectId, "projectId")}`,
    `t-${encodeKeySegment(target, "target")}`,
    `c-${encodeKeySegment(tenantId, "tenantId")}`,
    `u-${userSeg}`,
    `s-${encodeKeySegment(screenId, "screenId")}`,
  ].join(":");
}

export function historyStorageKey({
  projectId = "finai-ledger",
  target = "WEB",
  tenantId,
  userId = null,
  screenId,
  mode = "A",
}) {
  const modeSeg = mode === "B" ? "system" : "personal";
  const userSeg = mode === "B" ? "__system__" : encodeKeySegment(userId, "userId");
  return [
    "finai",
    "uvd",
    "rc03",
    "history",
    "v2",
    modeSeg,
    `p-${encodeKeySegment(projectId, "projectId")}`,
    `t-${encodeKeySegment(target, "target")}`,
    `c-${encodeKeySegment(tenantId, "tenantId")}`,
    `u-${userSeg}`,
    `s-${encodeKeySegment(screenId, "screenId")}`,
  ].join(":");
}

export function walStorageKey(scope) {
  return `${runtimeConfigKey(scope)}:wal`;
}

// SEC01: Real cryptographic SHA-256 over UTF-8 bytes (no non-crypto fallback).
export async function sha256Hex(input) {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle || typeof subtle.digest !== "function") {
    throw new Error("SHA256_UNAVAILABLE: Web Crypto API (crypto.subtle) ni na voljo.");
  }
  const bytes = UTF8_ENCODER.encode(String(input));
  const digestBuf = await subtle.digest("SHA-256", bytes);
  return Array.from(new Uint8Array(digestBuf))
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
}

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

// SEC04: Verify profile ownership on every operation.
export function assertProfileOwnership(profile, hostContext) {
  if (!profile || typeof profile !== "object") {
    return { ok: false, reason: "PROFILE_MISSING" };
  }
  if (typeof profile.tenantId !== "string" || profile.tenantId !== hostContext.tenantId) {
    return { ok: false, reason: "TENANT_ISOLATION_VIOLATION" };
  }
  if (profile.layer === "user") {
    if (typeof profile.ownerUserId !== "string" || profile.ownerUserId !== hostContext.userId) {
      return { ok: false, reason: "USER_ISOLATION_VIOLATION" };
    }
  }
  return { ok: true };
}

function collectNodes(node, out = []) {
  if (!node || typeof node !== "object") return out;
  out.push(node);
  if (Array.isArray(node.children)) {
    for (const child of node.children) collectNodes(child, out);
  }
  return out;
}

function collectNodeIds(node, out = []) {
  for (const n of collectNodes(node)) {
    if (typeof n.id === "string") out.push(n.id);
  }
  return out;
}

// SEC05: Enforce ALL trusted system locks across activation, conversion, and loading.
export function checkTrustedLocks(trustedLocks, profile, targetLayer = null) {
  if (!trustedLocks || typeof trustedLocks.list !== "function") return { ok: true };
  const effectiveLayer = targetLayer || profile?.layer || "user";
  const nodeIds = new Set(collectNodeIds(profile?.payload?.layout?.root));
  const presentation = profile?.payload?.presentation || {};

  for (const lock of trustedLocks.list()) {
    const lockRank = LAYER_RANK[lock.sourceLayer] ?? 0;
    const actingRank = LAYER_RANK[effectiveLayer] ?? 3;
    if (actingRank <= lockRank && effectiveLayer !== "user" && profile?.layer !== "user") {
      continue;
    }

    const appliesToNode =
      lock.nodeId === "*" ||
      nodeIds.has(lock.nodeId) ||
      (lock.lockedProperties || []).some((p) => Object.prototype.hasOwnProperty.call(presentation, p));
    if (!appliesToNode) continue;

    if (profile?.layer === "user") {
      if (lock.lockedProperties.includes("*")) {
        return { ok: false, reason: "TRUSTED_LOCK_VIOLATION", lock };
      }
      const lockedValues =
        typeof trustedLocks.getLockedValues === "function" ? trustedLocks.getLockedValues(lock.nodeId) : null;
      for (const prop of lock.lockedProperties) {
        if (Object.prototype.hasOwnProperty.call(presentation, prop)) {
          // If authoritative locked value is specified and differs, reject.
          if (!lockedValues || presentation[prop] !== lockedValues[prop]) {
            return { ok: false, reason: "TRUSTED_LOCK_VIOLATION", lock, property: prop };
          }
        }
        if (profile?.payload?.layout && Object.prototype.hasOwnProperty.call(profile.payload.layout, prop)) {
          if (!lockedValues || profile.payload.layout[prop] !== lockedValues[prop]) {
            return { ok: false, reason: "TRUSTED_LOCK_VIOLATION", lock, property: prop };
          }
        }
      }
    }
  }
  return { ok: true };
}

function readRevision(storage, key) {
  const raw = storage.getItem(`${key}:rev`);
  const parsed = Number.parseInt(raw || "0", 10);
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : 0;
}

// Crash-safe Write-Ahead Journal (WAL) recovery.
// If the app terminated abruptly while committing multi-key updates, any pending WAL entry
// restores all keys to their exact pre-transaction snapshots before the next read/write.
export function recoverPendingTransactions({ storage, scope }) {
  if (!storage || !scope) return { recovered: false };
  const walKey = walStorageKey(scope);
  const rawWal = storage.getItem(walKey);
  if (!rawWal) return { recovered: false };

  try {
    const wal = JSON.parse(rawWal);
    if (wal && wal.backups && typeof wal.backups === "object") {
      for (const [k, prev] of Object.entries(wal.backups)) {
        if (prev === null || prev === undefined) storage.removeItem(k);
        else storage.setItem(k, String(prev));
      }
    }
    storage.removeItem(walKey);
    return { recovered: true, walId: wal?.id ?? null };
  } catch {
    storage.removeItem(walKey);
    return { recovered: false, corruptedWalCleared: true };
  }
}

// SEC07 (crash-safe transactional consistency): write WAL -> apply -> clear WAL.
// On any thrown exception OR simulated abrupt crash, backups are restored atomically.
function runStorageTransaction(storage, scope, keys, fn) {
  // Always recover any interrupted previous transaction first.
  recoverPendingTransactions({ storage, scope });

  const walKey = walStorageKey(scope);
  const backups = {};
  for (const k of keys) {
    backups[k] = storage.getItem(k);
  }
  const walPayload = {
    id: `wal-${Date.now().toString(36)}`,
    startedAt: new Date().toISOString(),
    backups,
  };
  storage.setItem(walKey, JSON.stringify(walPayload));
  try {
    const result = fn();
    storage.removeItem(walKey);
    return result;
  } catch (err) {
    for (const [k, prev] of Object.entries(backups)) {
      if (prev === null || prev === undefined) storage.removeItem(k);
      else storage.setItem(k, prev);
    }
    storage.removeItem(walKey);
    throw err;
  }
}

// Validate complete profile payload (not only LayoutNode) before conversion or activation.
function validateFullProfilePayload(payload, registries) {
  const errors = [];
  if (!payload || typeof payload !== "object") {
    return { valid: false, errors: [{ code: "MISSING_PAYLOAD", message: "Profil nima veljavnega objekta payload." }] };
  }
  const layoutVal = validateLayoutConfig(payload.layout, registries);
  if (!layoutVal.valid) errors.push(...layoutVal.errors);

  for (const listField of ["navigation", "toolbars", "forms", "screens", "interactions"]) {
    if (payload[listField] !== undefined && !Array.isArray(payload[listField])) {
      errors.push({ code: "INVALID_FIELD_TYPE", message: `Polje '${listField}' mora biti seznam.` });
    }
  }
  if (payload.deviceSettings !== undefined && (typeof payload.deviceSettings !== "object" || payload.deviceSettings === null)) {
    errors.push({ code: "INVALID_FIELD_TYPE", message: "Polje 'deviceSettings' mora biti objekt." });
  }
  if (payload.nativeWinForms !== undefined && (typeof payload.nativeWinForms !== "object" || payload.nativeWinForms === null)) {
    errors.push({ code: "INVALID_FIELD_TYPE", message: "Polje 'nativeWinForms' mora biti objekt." });
  }
  return { valid: errors.length === 0, errors };
}

export function createImplementationEngine({
  storage = createMemoryStorage(),
  registries,
  trustedLocks = createTrustedLockRegistry(),
  auditLog = createAuditLog(),
  verifyBaseCommit = null,
} = {}) {
  if (!registries) throw new Error("ImplementationEngine zahteva 'registries'.");

  function loadHistory(scope, { skipRecovery = false } = {}) {
    if (!skipRecovery) recoverPendingTransactions({ storage, scope });
    const raw = storage.getItem(historyStorageKey(scope));
    if (!raw) return [];
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : [];
    } catch {
      return [];
    }
  }

  function saveHistory(scope, entries) {
    storage.setItem(historyStorageKey(scope), JSON.stringify(entries));
  }

  // Compatibility check verifying LayoutNode <-> real screen component mapping.
  function checkCompatibility({ projectId = "finai-ledger", target = "WEB", screenId, profilePayload }) {
    const screen = FINAI_SCREEN_REGISTRY.find((s) => s.id === screenId);
    const errors = [];
    const warnings = [];
    const affectedComponents = [];
    const mappedComponents = [];
    const unmappedComponents = [];

    if (!REGISTERED_REPOS[projectId]) {
      errors.push(`Neprijavljen projekt: '${projectId}'.`);
    }
    if (!IMPLEMENTATION_TARGETS.includes(target)) {
      errors.push(`Nepodprta ciljna izvedenka: '${target}'.`);
    }
    if (!screen) {
      errors.push(`Neznan zaslon: '${screenId}'.`);
    } else {
      if (screen.projectId !== projectId) {
        errors.push(`Zaslon '${screenId}' ne pripada projektu '${projectId}'.`);
      }
      const allowedTargets = screen.supportedTargets ?? [screen.target];
      if (!allowedTargets.includes(target)) {
        errors.push(`INCOMPATIBLE_TARGET_PLATFORM: Zaslon '${screenId}' (${screen.target}) ni združljiv s platformo '${target}'.`);
      }
    }

    const layout = profilePayload?.layout;
    if (!layout) {
      errors.push("Profil ne vsebuje kanoničnega LayoutNode.");
    } else {
      const val = validateLayoutConfig(layout, registries);
      if (!val.valid) errors.push(...val.errors.map((e) => `${e.code}: ${e.message}`));

      const allNodes = collectNodes(layout.root);
      const stableSet = new Set(screen?.stableComponentIds ?? []);
      for (const node of allNodes) {
        if (node.id) affectedComponents.push(node.id);
        const mappedId = node.slotId || node.targetComponentId || node.props?.slotId || (stableSet.has(node.id) ? node.id : null);
        if (mappedId && screen) {
          if (stableSet.has(mappedId)) mappedComponents.push(mappedId);
          else {
            unmappedComponents.push(mappedId);
            errors.push(`UNMAPPED_COMPONENT: Komponenta '${mappedId}' ne obstaja na zaslonu '${screenId}'.`);
          }
        }
      }
    }

    const coverageRatio =
      screen && screen.stableComponentIds.length > 0
        ? Number((mappedComponents.length / screen.stableComponentIds.length).toFixed(2))
        : 0;

    return {
      compatible: errors.length === 0,
      errors,
      warnings,
      affectedComponents,
      mappedComponents,
      unmappedComponents,
      coverageRatio,
      screen: screen ?? null,
    };
  }

  function buildPresentation(profile) {
    return {
      theme: profile.payload.layout.theme ?? "dark",
      locale: profile.payload.layout.locale ?? "sl",
      density: profile.payload.presentation?.density ?? profile.payload.layout.density ?? "comfortable",
      showFlowBar: profile.payload.presentation?.showFlowBar !== false,
      showPreviewToggle: profile.payload.presentation?.showPreviewToggle !== false,
      accent: profile.payload.presentation?.accent ?? "none",
      layout: cloneConfig(profile.payload.layout),
    };
  }

  return Object.freeze({
    listScreens: (target = null) =>
      target
        ? FINAI_SCREEN_REGISTRY.filter((s) => (s.supportedTargets ?? [s.target]).includes(target))
        : [...FINAI_SCREEN_REGISTRY],

    checkCompatibility,
    recoverPendingTransactions: (scope) => recoverPendingTransactions({ storage, scope }),

    // Mode A — Personal Implementation (strict isolation + ownership + locks + WAL tx).
    applyPersonalImplementation({ hostContext, projectId = "finai-ledger", screenId, profile, target = "WEB" }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      const own = assertProfileOwnership(profile, hostContext);
      if (!own.ok) return { ok: false, mode: "A", reason: own.reason };

      const lockCheck = checkTrustedLocks(trustedLocks, profile, "user");
      if (!lockCheck.ok) return { ok: false, mode: "A", reason: lockCheck.reason, lock: lockCheck.lock };

      const compat = checkCompatibility({ projectId, target, screenId, profilePayload: profile?.payload });
      if (!compat.compatible) return { ok: false, mode: "A", reason: "INCOMPATIBLE", errors: compat.errors };

      const scope = { projectId, target, tenantId: hostContext.tenantId, userId: hostContext.userId, screenId, mode: "A" };
      const key = runtimeConfigKey(scope);
      const revKey = `${key}:rev`;
      const lastValidKey = `${key}:last-valid`;
      const histKey = historyStorageKey(scope);

      return runStorageTransaction(storage, scope, [key, revKey, lastValidKey, histKey], () => {
        const previousRaw = storage.getItem(key);
        const nextRevision = readRevision(storage, key) + 1;
        const record = {
          mode: "A",
          projectId,
          target,
          tenantId: hostContext.tenantId,
          userId: hostContext.userId,
          screenId,
          profileId: profile.id,
          profileName: profile.name,
          revision: nextRevision,
          activatedAt: new Date().toISOString(),
          presentation: buildPresentation(profile),
        };

        storage.setItem(lastValidKey, previousRaw || JSON.stringify(record));
        storage.setItem(key, JSON.stringify(record));
        storage.setItem(revKey, String(nextRevision));

        const hist = loadHistory(scope, { skipRecovery: true });
        hist.push({
          id: `impl-${hist.length + 1}`,
          mode: "A",
          projectId,
          target,
          tenantId: hostContext.tenantId,
          userId: hostContext.userId,
          screenId,
          revision: nextRevision,
          profileId: profile.id,
          profileName: profile.name,
          actor: hostContext.userId,
          timestamp: record.activatedAt,
          previousSnapshot: previousRaw ? JSON.parse(previousRaw) : null,
          snapshot: record,
        });
        saveHistory(scope, hist);

        auditLog.record({
          tenantId: hostContext.tenantId,
          actor: hostContext.userId,
          action: "im.applyPersonal",
          targetId: screenId,
          revision: nextRevision,
          details: { projectId, target, mode: "A" },
        });
        return { ok: true, mode: "A", key, revision: nextRevision, record };
      });
    },

    // Mode B — System Implementation (uvd.publish + ownership + locks + WAL tx).
    applySystemImplementation({ hostContext, projectId = "finai-ledger", screenId, profile, target = "WEB" }) {
      assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      const own = assertProfileOwnership(profile, hostContext);
      if (!own.ok) return { ok: false, mode: "B", reason: own.reason };

      const lockCheck = checkTrustedLocks(trustedLocks, profile, "system");
      if (!lockCheck.ok) return { ok: false, mode: "B", reason: lockCheck.reason, lock: lockCheck.lock };

      const compat = checkCompatibility({ projectId, target, screenId, profilePayload: profile?.payload });
      if (!compat.compatible) return { ok: false, mode: "B", reason: "INCOMPATIBLE", errors: compat.errors };

      const scope = { projectId, target, tenantId: hostContext.tenantId, userId: null, screenId, mode: "B" };
      const key = runtimeConfigKey(scope);
      const revKey = `${key}:rev`;
      const lastValidKey = `${key}:last-valid`;
      const histKey = historyStorageKey(scope);

      return runStorageTransaction(storage, scope, [key, revKey, lastValidKey, histKey], () => {
        const previousRaw = storage.getItem(key);
        const nextRevision = readRevision(storage, key) + 1;
        const record = {
          mode: "B",
          layer: "system",
          projectId,
          target,
          tenantId: hostContext.tenantId,
          approvedBy: hostContext.userId,
          screenId,
          profileId: profile.id,
          profileName: profile.name,
          revision: nextRevision,
          activatedAt: new Date().toISOString(),
          presentation: buildPresentation(profile),
        };

        storage.setItem(lastValidKey, previousRaw || JSON.stringify(record));
        storage.setItem(key, JSON.stringify(record));
        storage.setItem(revKey, String(nextRevision));

        const hist = loadHistory(scope, { skipRecovery: true });
        hist.push({
          id: `impl-${hist.length + 1}`,
          mode: "B",
          projectId,
          target,
          tenantId: hostContext.tenantId,
          userId: null,
          screenId,
          revision: nextRevision,
          profileId: profile.id,
          profileName: profile.name,
          actor: hostContext.userId,
          timestamp: record.activatedAt,
          previousSnapshot: previousRaw ? JSON.parse(previousRaw) : null,
          snapshot: record,
        });
        saveHistory(scope, hist);

        auditLog.record({
          tenantId: hostContext.tenantId,
          actor: hostContext.userId,
          action: "im.applySystem",
          targetId: screenId,
          revision: nextRevision,
          details: { projectId, target, mode: "B" },
        });
        return { ok: true, mode: "B", key, revision: nextRevision, record };
      });
    },

    // Mode C — Development Implementation (registered repo, exact config file allowlist,
    // real SHA-256 over UTF-8 bytes, mandatory baseCommit verification when writeTokenPresent === true).
    async prepareDevelopmentImplementation({
      hostContext,
      projectId = "finai-ledger",
      baseCommit,
      targetPath,
      profile,
      writeTokenPresent = false,
      requireVerifiedBaseCommit = writeTokenPresent,
    }) {
      assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      const own = assertProfileOwnership(profile, hostContext);
      if (!own.ok) return { ok: false, mode: "C", reason: own.reason };

      const lockCheck = checkTrustedLocks(trustedLocks, profile, "system");
      if (!lockCheck.ok) return { ok: false, mode: "C", reason: lockCheck.reason, lock: lockCheck.lock };

      const repoDef = REGISTERED_REPOS[projectId];
      if (!repoDef) {
        return { ok: false, mode: "C", reason: "UNREGISTERED_REPOSITORY" };
      }
      if (!baseCommit || !/^[0-9a-f]{7,40}$/i.test(baseCommit)) {
        return { ok: false, mode: "C", reason: "INVALID_BASE_COMMIT" };
      }

      const normalizedPath = String(targetPath || "");
      if (
        normalizedPath.includes("..") ||
        normalizedPath.includes("\\") ||
        normalizedPath.includes("\0") ||
        normalizedPath.startsWith("/") ||
        !repoDef.allowedConfigFiles.includes(normalizedPath)
      ) {
        return { ok: false, mode: "C", reason: "DISALLOWED_TARGET_PATH" };
      }

      let baseCommitVerification = "unverified_offline";
      if (typeof verifyBaseCommit === "function") {
        const check = await verifyBaseCommit({ repo: repoDef.repo, baseCommit });
        if (!check || check.exists !== true || check.belongsToRepo !== true) {
          return { ok: false, mode: "C", reason: "BASE_COMMIT_NOT_VERIFIED" };
        }
        baseCommitVerification = "verified";
      } else if (requireVerifiedBaseCommit) {
        return { ok: false, mode: "C", reason: "BASE_COMMIT_VERIFIER_UNAVAILABLE" };
      }

      const val = validateFullProfilePayload(profile?.payload, registries);
      if (!val.valid) {
        return { ok: false, mode: "C", reason: "VALIDATION_FAILED", errors: val.errors };
      }

      const bundleJson = JSON.stringify(
        {
          format: "uvd-dev-bundle-v1",
          repo: repoDef.repo,
          baseCommit,
          baseCommitVerification,
          targetPath: normalizedPath,
          autoProductionDeploy: false,
          profile: { name: profile.name, payload: profile.payload },
        },
        null,
        2
      );
      const digest = await sha256Hex(bundleJson);

      return {
        ok: true,
        mode: "C",
        repo: repoDef.repo,
        baseCommit,
        baseCommitVerification,
        targetPath: normalizedPath,
        suggestedBranch: `uvd-impl/${digest.slice(0, 12)}`,
        digest,
        digestAlgorithm: "SHA-256",
        byteLength: UTF8_ENCODER.encode(bundleJson).byteLength,
        autoProductionDeploy: false,
        githubWriteStatus: writeTokenPresent ? "ready_for_pr_creation" : "blocked_no_scoped_token",
        bundleJson,
      };
    },

    // Convert profiles safely between A <-> B <-> C WITHOUT granting additional permissions.
    // Converting INTO system mode (B) strictly requires uvd.publish permission and full payload validation.
    convertProfileMode({ hostContext, profile, targetMode }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      if (targetMode === "B") {
        assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      }
      const own = assertProfileOwnership(profile, hostContext);
      if (!own.ok) return { ok: false, reason: own.reason };

      if (!IMPLEMENTATION_MODES.includes(targetMode)) {
        return { ok: false, reason: "INVALID_TARGET_MODE" };
      }

      const lockCheck = checkTrustedLocks(trustedLocks, profile, targetMode === "B" ? "system" : "user");
      if (!lockCheck.ok) return { ok: false, reason: lockCheck.reason, lock: lockCheck.lock };

      const clonedPayload = cloneConfig(profile.payload);
      const val = validateFullProfilePayload(clonedPayload, registries);
      if (!val.valid) return { ok: false, reason: "VALIDATION_FAILED", errors: val.errors };

      return {
        ok: true,
        targetMode,
        grantsAdditionalPermissions: false,
        provenance: {
          sourceProfileId: profile.id,
          sourceLayer: profile.layer ?? "user",
          sourceOwnerUserId: profile.ownerUserId ?? null,
          convertedBy: hostContext.userId,
          convertedAt: new Date().toISOString(),
        },
        convertedProfile: {
          ...profile,
          name: `${profile.name} [${targetMode}]`,
          layer: targetMode === "B" ? "system" : "user",
          inheritedFrom: `converted:${profile.id}`,
          convertedFromLayer: profile.layer ?? "user",
          convertedBy: hostContext.userId,
          payload: clonedPayload,
        },
      };
    },

    listHistory({ hostContext, projectId = "finai-ledger", target = "WEB", screenId, mode = "A" }) {
      assertVerifiedHostContext(hostContext, "uvd.read", { requireBrand: true });
      const scope = {
        projectId,
        target,
        tenantId: hostContext.tenantId,
        userId: mode === "B" ? null : hostContext.userId,
        screenId,
        mode,
      };
      return loadHistory(scope);
    },

    previewDiff(beforeLayout, afterLayout) {
      return diffConfigs(beforeLayout, afterLayout);
    },

    // SEC06: Permission check + Mode B publish check + optimistic revision control + snapshot validation + WAL tx.
    rollbackImplementation({
      hostContext,
      projectId = "finai-ledger",
      target = "WEB",
      screenId,
      mode = "A",
      implementationId,
      expectedRevision,
    }) {
      assertVerifiedHostContext(hostContext, "uvd.rollback", { requireBrand: true });
      if (mode === "B") {
        assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      }
      if (!Number.isInteger(expectedRevision) || expectedRevision < 0) {
        return { ok: false, reason: "EXPECTED_REVISION_REQUIRED" };
      }

      const scope = {
        projectId,
        target,
        tenantId: hostContext.tenantId,
        userId: mode === "B" ? null : hostContext.userId,
        screenId,
        mode,
      };
      const key = runtimeConfigKey(scope);
      const revKey = `${key}:rev`;
      const histKey = historyStorageKey(scope);

      recoverPendingTransactions({ storage, scope });

      const currentRevision = readRevision(storage, key);
      if (currentRevision !== expectedRevision) {
        return { ok: false, reason: "REVISION_CONFLICT", currentRevision, expectedRevision };
      }

      const hist = loadHistory(scope);
      const entry = hist.find((h) => h.id === implementationId);
      if (!entry) return { ok: false, reason: "IMPLEMENTATION_NOT_FOUND" };

      if (entry.previousSnapshot) {
        const prevLayout = entry.previousSnapshot?.presentation?.layout;
        const val = validateLayoutConfig(prevLayout, registries);
        if (!val.valid) {
          return { ok: false, reason: "VALIDATION_FAILED", errors: val.errors };
        }
      }

      return runStorageTransaction(storage, scope, [key, revKey, histKey], () => {
        const nextRevision = currentRevision + 1;
        if (entry.previousSnapshot) {
          const restoredRecord = {
            ...entry.previousSnapshot,
            revision: nextRevision,
            restoredFrom: entry.id,
            restoredAt: new Date().toISOString(),
          };
          storage.setItem(key, JSON.stringify(restoredRecord));
        } else {
          storage.removeItem(key);
        }
        storage.setItem(revKey, String(nextRevision));

        hist.push({
          id: `impl-${hist.length + 1}`,
          mode,
          projectId,
          target,
          tenantId: hostContext.tenantId,
          userId: mode === "B" ? null : hostContext.userId,
          screenId,
          revision: nextRevision,
          profileId: entry.previousSnapshot?.profileId ?? null,
          profileName: entry.previousSnapshot?.profileName ?? "(default)",
          actor: hostContext.userId,
          rollbackOf: entry.id,
          timestamp: new Date().toISOString(),
          previousSnapshot: entry.snapshot,
          snapshot: entry.previousSnapshot ?? null,
        });
        saveHistory(scope, hist);

        auditLog.record({
          tenantId: hostContext.tenantId,
          actor: hostContext.userId,
          action: "im.rollback",
          targetId: implementationId,
          revision: nextRevision,
          details: { projectId, target, screenId, mode },
        });
        return { ok: true, key, revision: nextRevision, restoredPrevious: Boolean(entry.previousSnapshot) };
      });
    },
  });
}
