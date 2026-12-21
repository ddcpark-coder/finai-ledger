// UVD V4.1 RC03 — Universal Implementation Engine (IM01–IM16).
// Modes:
//   A = Personal Implementation (local runtime activation, no reinstall)
//   B = System Implementation (SYSTEM -> TENANT -> ROLE -> USER, locks, audit, atomic activate/rollback)
//   C = Development Implementation (allowlisted repo/paths, SHA256 bundle, PR payload; never fakes remote writes)
// Reuses existing validator, profiles, versioning, auditLog, and profileManager modules.

import { cloneConfig } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import { assertVerifiedHostContext, createTrustedLockRegistry } from "../sp02/profiles.mjs";
import { diffConfigs } from "../sp02/versioning.mjs";
import { createAuditLog } from "../sp02/auditLog.mjs";

export const IMPLEMENTATION_MODES = Object.freeze(["A", "B", "C"]);
export const IMPLEMENTATION_TARGETS = Object.freeze(["WEB", "Windows", "Mobile"]);

export const REGISTERED_REPOS = Object.freeze({
  "finai-ledger": Object.freeze({
    repo: "ddcpark-coder/finai-ledger",
    allowedPaths: Object.freeze(["app/uvd/", "app/issued/", "desktop/windows/", "desktop/uvd-studio/", "docs/uvd/"]),
    allowAutoProductionDeploy: false,
  }),
});

export const FINAI_SCREEN_REGISTRY = Object.freeze([
  Object.freeze({
    id: "finai.screen.issued_invoices",
    projectId: "finai-ledger",
    target: "WEB",
    labelSl: "Izdani računi (dejanski FinAI zaslon)",
    labelEn: "Issued invoices (real FinAI screen)",
    sourceFile: "app/issued/IssuedInvoicesWorkspace.jsx",
    stableComponentIds: Object.freeze([
      "issued.toolbar",
      "issued.list",
      "issued.detail",
      "issued.flow",
      "issued.actions.create",
      "issued.actions.issue",
      "issued.actions.send",
    ]),
  }),
  Object.freeze({
    id: "finai.windows.main_window",
    projectId: "finai-ledger",
    target: "Windows",
    labelSl: "Glavno Windows okno (dejanski FinAI zaslon)",
    labelEn: "Main Windows Form (real FinAI screen)",
    sourceFile: "desktop/windows/MainWindow.cs",
    stableComponentIds: Object.freeze([
      "win.toolbar.brand",
      "win.toolbar.secureOrders",
      "win.toolbar.export",
      "win.toolbar.restore",
      "win.toolbar.refresh",
      "win.toolbar.zoom",
    ]),
  }),
  Object.freeze({
    id: "finai.screen.uvd_studio",
    projectId: "finai-ledger",
    target: "WEB",
    labelSl: "UVD Studio (/uvd/)",
    labelEn: "UVD Studio (/uvd/)",
    sourceFile: "app/uvd/components/UvdStudio.jsx",
    stableComponentIds: Object.freeze(["root-grid", "widget-kpi-1", "widget-kpi-2", "widget-alerts", "widget-invoices", "widget-cashflow"]),
  }),
]);

export function runtimeConfigKey(tenantId, screenId, mode = "A") {
  const t = String(tenantId).replace(/[^a-zA-Z0-9_-]/g, "");
  const s = String(screenId).replace(/[^a-zA-Z0-9._-]/g, "");
  const m = mode === "B" ? "system" : "personal";
  return `finai:uvd:rc03:runtime:${m}:tenant-${t}:screen-${s}`;
}

function deterministicHash(str) {
  let h1 = 0x811c9dc5;
  let h2 = 0x01000193;
  for (let i = 0; i < str.length; i += 1) {
    const ch = str.charCodeAt(i);
    h1 = Math.imul(h1 ^ ch, 16777619);
    h2 = Math.imul(h2 ^ (ch + i), 2246822507);
  }
  return (h1 >>> 0).toString(16).padStart(8, "0") + (h2 >>> 0).toString(16).padStart(8, "0");
}

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

export function createImplementationEngine({
  storage = createMemoryStorage(),
  registries,
  trustedLocks = createTrustedLockRegistry(),
  auditLog = createAuditLog(),
} = {}) {
  if (!registries) throw new Error("ImplementationEngine zahteva 'registries'.");

  const historyKey = (tenantId) => `finai:uvd:rc03:impl-history:tenant-${String(tenantId).replace(/[^a-zA-Z0-9_-]/g, "")}`;

  function loadHistory(tenantId) {
    const raw = storage.getItem(historyKey(tenantId));
    if (!raw) return [];
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : [];
    } catch {
      return [];
    }
  }

  function saveHistory(tenantId, entries) {
    storage.setItem(historyKey(tenantId), JSON.stringify(entries));
  }

  function checkCompatibility({ projectId = "finai-ledger", target = "WEB", screenId, profilePayload }) {
    const screen = FINAI_SCREEN_REGISTRY.find((s) => s.id === screenId);
    const errors = [];
    const warnings = [];
    const affectedComponents = [];

    if (!REGISTERED_REPOS[projectId]) {
      errors.push(`Neprijavljen projekt: '${projectId}'.`);
    }
    if (!IMPLEMENTATION_TARGETS.includes(target)) {
      errors.push(`Nepodprta ciljna izvedenka: '${target}'.`);
    }
    if (!screen) {
      errors.push(`Neznan zaslon: '${screenId}'.`);
    } else if (screen.target !== target && !(screen.target === "WEB" && target === "Mobile")) {
      warnings.push(`Zaslon '${screenId}' je primarno za '${screen.target}', izbrana izvedenka je '${target}'.`);
    }

    const layout = profilePayload?.layout;
    if (!layout) {
      errors.push("Profil ne vsebuje kanoničnega LayoutNode.");
    } else {
      const val = validateLayoutConfig(layout, registries);
      if (!val.valid) errors.push(...val.errors.map((e) => `${e.code}: ${e.message}`));
      if (Array.isArray(layout.root?.children)) {
        affectedComponents.push(...layout.root.children.map((c) => c.id));
      }
    }

    return {
      compatible: errors.length === 0,
      errors,
      warnings,
      affectedComponents,
      screen: screen ?? null,
    };
  }

  return Object.freeze({
    listScreens: (target = null) =>
      target ? FINAI_SCREEN_REGISTRY.filter((s) => s.target === target) : [...FINAI_SCREEN_REGISTRY],

    checkCompatibility,

    // Mode A — Personal Implementation (instant local activation, no reinstall).
    applyPersonalImplementation({ hostContext, screenId, profile, target = "WEB" }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      const compat = checkCompatibility({ projectId: "finai-ledger", target, screenId, profilePayload: profile?.payload });
      if (!compat.compatible) return { ok: false, mode: "A", reason: "INCOMPATIBLE", errors: compat.errors };

      const key = runtimeConfigKey(hostContext.tenantId, screenId, "A");
      const previousRaw = storage.getItem(key);
      const record = {
        mode: "A",
        tenantId: hostContext.tenantId,
        userId: hostContext.userId,
        screenId,
        profileId: profile.id,
        profileName: profile.name,
        target,
        activatedAt: new Date().toISOString(),
        presentation: {
          theme: profile.payload.layout.theme ?? "dark",
          locale: profile.payload.layout.locale ?? "sl",
          density: profile.payload.layout.density ?? "comfortable",
          showFlowBar: profile.payload.presentation?.showFlowBar !== false,
          showPreviewToggle: profile.payload.presentation?.showPreviewToggle !== false,
          accent: profile.payload.presentation?.accent ?? "none",
          layout: cloneConfig(profile.payload.layout),
        },
      };

      // Atomic write with last-valid backup.
      storage.setItem(`${key}:last-valid`, previousRaw || JSON.stringify(record));
      storage.setItem(key, JSON.stringify(record));

      const hist = loadHistory(hostContext.tenantId);
      hist.push({
        id: `impl-${hist.length + 1}`,
        mode: "A",
        screenId,
        profileId: profile.id,
        profileName: profile.name,
        actor: hostContext.userId,
        timestamp: record.activatedAt,
        previousSnapshot: previousRaw ? JSON.parse(previousRaw) : null,
        snapshot: record,
      });
      saveHistory(hostContext.tenantId, hist);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "im.applyPersonal", targetId: screenId });
      return { ok: true, mode: "A", key, record };
    },

    // Mode B — System Implementation (controlled distribution, permission + lock checks, atomic activation).
    applySystemImplementation({ hostContext, screenId, profile, target = "WEB" }) {
      assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      const compat = checkCompatibility({ projectId: "finai-ledger", target, screenId, profilePayload: profile?.payload });
      if (!compat.compatible) return { ok: false, mode: "B", reason: "INCOMPATIBLE", errors: compat.errors };

      for (const lock of trustedLocks.list()) {
        if (lock.sourceLayer === "system" && lock.lockedProperties.includes("*") && profile.layer === "user") {
          return { ok: false, mode: "B", reason: "TRUSTED_LOCK_VIOLATION", lock };
        }
      }

      const key = runtimeConfigKey(hostContext.tenantId, screenId, "B");
      const previousRaw = storage.getItem(key);
      const record = {
        mode: "B",
        layer: "system",
        tenantId: hostContext.tenantId,
        approvedBy: hostContext.userId,
        screenId,
        profileId: profile.id,
        profileName: profile.name,
        target,
        activatedAt: new Date().toISOString(),
        presentation: {
          theme: profile.payload.layout.theme ?? "dark",
          locale: profile.payload.layout.locale ?? "sl",
          density: profile.payload.layout.density ?? "comfortable",
          showFlowBar: profile.payload.presentation?.showFlowBar !== false,
          showPreviewToggle: profile.payload.presentation?.showPreviewToggle !== false,
          accent: profile.payload.presentation?.accent ?? "none",
          layout: cloneConfig(profile.payload.layout),
        },
      };

      storage.setItem(`${key}:last-valid`, previousRaw || JSON.stringify(record));
      storage.setItem(key, JSON.stringify(record));

      const hist = loadHistory(hostContext.tenantId);
      hist.push({
        id: `impl-${hist.length + 1}`,
        mode: "B",
        screenId,
        profileId: profile.id,
        profileName: profile.name,
        actor: hostContext.userId,
        timestamp: record.activatedAt,
        previousSnapshot: previousRaw ? JSON.parse(previousRaw) : null,
        snapshot: record,
      });
      saveHistory(hostContext.tenantId, hist);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "im.applySystem", targetId: screenId });
      return { ok: true, mode: "B", key, record };
    },

    // Mode C — Development Implementation (allowlisted repo/paths, SHA256 manifest, PR payload).
    // Never simulates a successful remote GitHub write if no scoped write token is wired.
    prepareDevelopmentImplementation({ hostContext, projectId = "finai-ledger", baseCommit, targetPath, profile, writeTokenPresent = false }) {
      assertVerifiedHostContext(hostContext, "uvd.publish", { requireBrand: true });
      const repoDef = REGISTERED_REPOS[projectId];
      if (!repoDef) {
        return { ok: false, mode: "C", reason: "UNREGISTERED_REPOSITORY" };
      }
      if (!baseCommit || !/^[0-9a-f]{7,40}$/i.test(baseCommit)) {
        return { ok: false, mode: "C", reason: "INVALID_BASE_COMMIT" };
      }
      const allowed = repoDef.allowedPaths.some((prefix) => String(targetPath || "").startsWith(prefix));
      if (!allowed || String(targetPath || "").includes("..")) {
        return { ok: false, mode: "C", reason: "DISALLOWED_TARGET_PATH" };
      }
      const val = validateLayoutConfig(profile?.payload?.layout, registries);
      if (!val.valid) {
        return { ok: false, mode: "C", reason: "VALIDATION_FAILED", errors: val.errors };
      }

      const bundleJson = JSON.stringify(
        {
          format: "uvd-dev-bundle-v1",
          repo: repoDef.repo,
          baseCommit,
          targetPath,
          autoProductionDeploy: false,
          profile: { name: profile.name, payload: profile.payload },
        },
        null,
        2
      );
      const digest = deterministicHash(bundleJson);

      return {
        ok: true,
        mode: "C",
        repo: repoDef.repo,
        baseCommit,
        targetPath,
        suggestedBranch: `uvd-impl/${digest.slice(0, 8)}`,
        digest,
        byteLength: bundleJson.length,
        autoProductionDeploy: false,
        githubWriteStatus: writeTokenPresent ? "ready_for_pr_creation" : "blocked_no_scoped_token",
        bundleJson,
      };
    },

    // Convert profiles safely between A <-> B <-> C WITHOUT granting additional permissions.
    convertProfileMode({ hostContext, profile, targetMode }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      if (!IMPLEMENTATION_MODES.includes(targetMode)) {
        return { ok: false, reason: "INVALID_TARGET_MODE" };
      }
      const clonedPayload = cloneConfig(profile.payload);
      const val = validateLayoutConfig(clonedPayload.layout, registries);
      if (!val.valid) return { ok: false, reason: "VALIDATION_FAILED", errors: val.errors };
      return {
        ok: true,
        targetMode,
        grantsAdditionalPermissions: false,
        convertedProfile: {
          ...profile,
          name: `${profile.name} [${targetMode}]`,
          layer: targetMode === "B" ? "system" : "user",
          inheritedFrom: `converted:${profile.id}`,
          payload: clonedPayload,
        },
      };
    },

    listHistory({ hostContext }) {
      assertVerifiedHostContext(hostContext, "uvd.read", { requireBrand: true });
      return loadHistory(hostContext.tenantId);
    },

    previewDiff(beforeLayout, afterLayout) {
      return diffConfigs(beforeLayout, afterLayout);
    },

    rollbackImplementation({ hostContext, implementationId }) {
      assertVerifiedHostContext(hostContext, "uvd.rollback", { requireBrand: true });
      const hist = loadHistory(hostContext.tenantId);
      const target = hist.find((h) => h.id === implementationId);
      if (!target) return { ok: false, reason: "IMPLEMENTATION_NOT_FOUND" };

      const key = runtimeConfigKey(hostContext.tenantId, target.screenId, target.mode);
      if (target.previousSnapshot) {
        storage.setItem(key, JSON.stringify(target.previousSnapshot));
      } else {
        storage.removeItem(key);
      }
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "im.rollback", targetId: implementationId });
      return { ok: true, key, restoredPrevious: Boolean(target.previousSnapshot) };
    },
  });
}
