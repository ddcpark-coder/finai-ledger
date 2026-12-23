// UVD V4.1 RC03.1 — Safe runtime configuration reader for real FinAI WEB screens.
// Strictly presentation-only: NEVER changes permissions, accounting math, validation, or events.
// Resolves hierarchy: SYSTEM (B) -> PERSONAL (A), preserves authoritative locked SYSTEM values
// (NOT merely generic defaults), and recovers any pending WAL journal before reading.

import { recoverPendingTransactions, runtimeConfigKey } from "./implementationEngine.mjs";
import { getFinaiTrustedLocks } from "./systemLocks.mjs";

export const DEFAULT_RUNTIME_PRESENTATION = Object.freeze({
  density: "comfortable",
  showFlowBar: true,
  showPreviewToggle: true,
  accent: "none",
  mode: "default",
  profileName: null,
  layout: null,
});

function readRecord(storage, scope) {
  recoverPendingTransactions({ storage, scope });
  let key;
  try {
    key = runtimeConfigKey(scope);
  } catch {
    return null;
  }
  const raw = storage.getItem(key);
  if (!raw) return null;
  try {
    const parsed = JSON.parse(raw);
    return parsed && typeof parsed.presentation === "object" ? parsed : null;
  } catch {
    return null;
  }
}

export function resolveRuntimeIdentity({ hostContext = null, tenantId = null, userId = null } = {}) {
  const resolvedTenant = hostContext?.tenantId || tenantId;
  const resolvedUser = hostContext?.userId || userId;
  if (!resolvedTenant || typeof resolvedTenant !== "string") return null;
  return {
    tenantId: resolvedTenant.trim(),
    userId: typeof resolvedUser === "string" && resolvedUser.trim().length > 0 ? resolvedUser.trim() : null,
  };
}

function collectSystemLockValues(trustedLocks) {
  if (trustedLocks && typeof trustedLocks.getAllLockedSystemValues === "function") {
    return trustedLocks.getAllLockedSystemValues();
  }
  return {};
}

function collectLockedProps(trustedLocks) {
  const locked = new Set();
  if (!trustedLocks || typeof trustedLocks.list !== "function") return locked;
  for (const lock of trustedLocks.list()) {
    if (lock.sourceLayer !== "system") continue;
    for (const prop of lock.lockedProperties || []) locked.add(prop);
  }
  return locked;
}

export function loadActiveScreenPresentation({
  storage,
  hostContext = null,
  projectId = "finai-ledger",
  target = "WEB",
  tenantId = null,
  userId = null,
  screenId,
  trustedLocks = null,
  verifySystemAuthority = null,
  safeMode = false,
}) {
  if (safeMode || !storage || !screenId) return DEFAULT_RUNTIME_PRESENTATION;

  const identity = resolveRuntimeIdentity({ hostContext, tenantId, userId });
  if (!identity) return DEFAULT_RUNTIME_PRESENTATION;

  const effectiveLocks = trustedLocks ?? getFinaiTrustedLocks(screenId);
  const lockedProps = collectLockedProps(effectiveLocks);
  const authoritativeLockValues = collectSystemLockValues(effectiveLocks);

  // SEC13: Read Mode B (system) record and verify mode, layer, tenant, screen, and approvedBy provenance.
  const rawSystemRec = readRecord(storage, {
    projectId,
    target,
    tenantId: identity.tenantId,
    userId: null,
    screenId,
    mode: "B",
  });
  const systemRec =
    rawSystemRec &&
    rawSystemRec.mode === "B" &&
    rawSystemRec.layer === "system" &&
    rawSystemRec.tenantId === identity.tenantId &&
    rawSystemRec.screenId === screenId &&
    typeof rawSystemRec.approvedBy === "string" &&
    rawSystemRec.approvedBy.trim().length > 0 &&
    (typeof verifySystemAuthority !== "function" || verifySystemAuthority(rawSystemRec) === true)
      ? rawSystemRec
      : null;
  const sysPres = systemRec?.presentation ?? null;

  // Read Mode A (personal) record only when a verified/explicit userId is present.
  const personalRec = identity.userId
    ? readRecord(storage, {
        projectId,
        target,
        tenantId: identity.tenantId,
        userId: identity.userId,
        screenId,
        mode: "A",
      })
    : null;
  const userPres = personalRec?.presentation ?? null;

  if (!systemRec && !personalRec) return DEFAULT_RUNTIME_PRESENTATION;

  const usePersonal = Boolean(userPres) && !lockedProps.has("*");
  const activeRec = usePersonal ? personalRec : systemRec;
  const activePres = usePersonal ? userPres : sysPres;

  const pick = (prop, fallback, validator) => {
    const isLocked = lockedProps.has("*") || lockedProps.has(prop);
    if (isLocked) {
      // Priority: actual Mode B system record value -> lock's authoritative value -> default.
      if (sysPres && sysPres[prop] !== undefined && validator(sysPres[prop])) return sysPres[prop];
      if (authoritativeLockValues[prop] !== undefined && validator(authoritativeLockValues[prop])) {
        return authoritativeLockValues[prop];
      }
      return fallback;
    }
    const val = activePres?.[prop];
    return val !== undefined && validator(val) ? val : fallback;
  };

  return {
    density: pick("density", DEFAULT_RUNTIME_PRESENTATION.density, (v) => v === "compact" || v === "comfortable"),
    showFlowBar: pick("showFlowBar", DEFAULT_RUNTIME_PRESENTATION.showFlowBar, (v) => typeof v === "boolean"),
    showPreviewToggle: pick("showPreviewToggle", DEFAULT_RUNTIME_PRESENTATION.showPreviewToggle, (v) => typeof v === "boolean"),
    accent: pick("accent", DEFAULT_RUNTIME_PRESENTATION.accent, (v) =>
      ["none", "teal", "blue", "violet", "warn", "danger", "ok"].includes(v)
    ),
    mode: activeRec?.mode ?? "default",
    profileName: typeof activeRec?.profileName === "string" ? activeRec.profileName : null,
    layout: activePres?.layout ?? null,
    lockedProps: [...lockedProps],
  };
}
