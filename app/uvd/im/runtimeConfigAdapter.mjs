// UVD V4.1 RC03 — Safe runtime configuration reader for real FinAI WEB screens.
// Strictly presentation-only: NEVER changes permissions, accounting math, validation, or events.

import { runtimeConfigKey } from "./implementationEngine.mjs";

export const DEFAULT_RUNTIME_PRESENTATION = Object.freeze({
  density: "comfortable",
  showFlowBar: true,
  showPreviewToggle: true,
  accent: "none",
  mode: "default",
  profileName: null,
});

export function loadActiveScreenPresentation({ storage, tenantId = "demo-company-1", screenId, safeMode = false }) {
  if (safeMode || !storage) return DEFAULT_RUNTIME_PRESENTATION;

  // Resolution order: Personal (A) overrides System (B) presentation-only fields.
  for (const mode of ["A", "B"]) {
    const raw = storage.getItem(runtimeConfigKey(tenantId, screenId, mode));
    if (!raw) continue;
    try {
      const parsed = JSON.parse(raw);
      const p = parsed?.presentation;
      if (p && typeof p === "object") {
        return {
          density: p.density === "compact" ? "compact" : "comfortable",
          showFlowBar: p.showFlowBar !== false,
          showPreviewToggle: p.showPreviewToggle !== false,
          accent: ["teal", "blue", "violet", "warn", "danger", "ok"].includes(p.accent) ? p.accent : "none",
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
