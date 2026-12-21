// UVD V4.1 RC03.1 — Safe runtime configuration reader for real FinAI WEB screens.
// Strictly presentation-only: NEVER changes permissions, accounting math, validation, or events.
// Enforces scoped keys (project + target + tenant + user + screen) and trusted system locks on load.

import { runtimeConfigKey } from "./implementationEngine.mjs";

export const DEFAULT_RUNTIME_PRESENTATION = Object.freeze({
  density: "comfortable",
  showFlowBar: true,
  showPreviewToggle: true,
  accent: "none",
  mode: "default",
  profileName: null,
});

function getLockedPresentationProps(trustedLocks) {
  const locked = new Set();
  if (!trustedLocks || typeof trustedLocks.list !== "function") return locked;
  for (const lock of trustedLocks.list()) {
    if (lock.sourceLayer !== "system") continue;
    for (const prop of lock.lockedProperties || []) {
      locked.add(prop);
    }
  }
  return locked;
}

export function loadActiveScreenPresentation({
  storage,
  projectId = "finai-ledger",
  target = "WEB",
  tenantId = "demo-company-1",
  userId = "demo-user",
  screenId,
  trustedLocks = null,
  safeMode = false,
}) {
  if (safeMode || !storage || !screenId) return DEFAULT_RUNTIME_PRESENTATION;

  const lockedProps = getLockedPresentationProps(trustedLocks);

  // Resolution order: Personal (A) overrides System (B) presentation-only fields,
  // unless a system trusted lock forbids overriding that property (or "*").
  for (const mode of ["A", "B"]) {
    let key;
    try {
      key = runtimeConfigKey({
        projectId,
        target,
        tenantId,
        userId: mode === "B" ? null : userId,
        screenId,
        mode,
      });
    } catch {
      continue;
    }
    const raw = storage.getItem(key);
    if (!raw) continue;
    try {
      const parsed = JSON.parse(raw);
      const p = parsed?.presentation;
      if (p && typeof p === "object") {
        // If wildcard system lock applies and loaded config is personal (Mode A), enforce safe default.
        if (mode === "A" && lockedProps.has("*")) {
          continue;
        }
        return {
          density: lockedProps.has("density")
            ? DEFAULT_RUNTIME_PRESENTATION.density
            : p.density === "compact"
              ? "compact"
              : "comfortable",
          showFlowBar: lockedProps.has("showFlowBar")
            ? DEFAULT_RUNTIME_PRESENTATION.showFlowBar
            : p.showFlowBar !== false,
          showPreviewToggle: lockedProps.has("showPreviewToggle")
            ? DEFAULT_RUNTIME_PRESENTATION.showPreviewToggle
            : p.showPreviewToggle !== false,
          accent: lockedProps.has("accent")
            ? DEFAULT_RUNTIME_PRESENTATION.accent
            : ["teal", "blue", "violet", "warn", "danger", "ok"].includes(p.accent)
              ? p.accent
              : "none",
          mode,
          profileName: typeof parsed.profileName === "string" ? parsed.profileName : null,
        };
      }
    } catch {
      // Safe fallback to next layer or default.
    }
  }
  return DEFAULT_RUNTIME_PRESENTATION;
}
