// UVD V4.1 RC03.1 — Trusted system lock registry for real FinAI screens.
// Locks carry authoritative system values so lower layers (tenant/role/user)
// preserve the ACTUAL system value rather than falling back to generic defaults.

import { createTrustedLockRegistry } from "../sp02/profiles.mjs";

export const FINAI_SYSTEM_LOCK_DEFINITIONS = Object.freeze({
  "finai.screen.issued_invoices": Object.freeze([
    Object.freeze({
      nodeId: "issued.flow",
      sourceLayer: "system",
      lockedProperties: Object.freeze(["showFlowBar"]),
      lockedValues: Object.freeze({ showFlowBar: true }),
      reason: "Obvezni prikaz statusnega toka računa (sistemsko določilo FinAI).",
    }),
  ]),
  "finai.windows.main_window": Object.freeze([
    Object.freeze({
      nodeId: "win.toolbar.secureOrders",
      sourceLayer: "system",
      lockedProperties: Object.freeze(["visible", "enabled"]),
      lockedValues: Object.freeze({ visible: true, enabled: true }),
      reason: "Varnostni gumb za šifrirane osnutke ne sme biti skrit ali onemogočen.",
    }),
  ]),
});

export function getFinaiTrustedLocks(screenId = null, extraLocks = []) {
  const base = screenId
    ? [...(FINAI_SYSTEM_LOCK_DEFINITIONS[screenId] ?? [])]
    : Object.values(FINAI_SYSTEM_LOCK_DEFINITIONS).flat();
  const merged = [...base, ...extraLocks];
  const registry = createTrustedLockRegistry(merged);

  // Attach authoritative lockedValues lookup keyed by nodeId
  const valueMap = new Map();
  for (const item of merged) {
    if (!item || typeof item.nodeId !== "string") continue;
    if (item.lockedValues && typeof item.lockedValues === "object") {
      valueMap.set(item.nodeId, Object.freeze({ ...item.lockedValues }));
    }
  }

  return Object.freeze({
    ...registry,
    getLockedValues(nodeId) {
      return valueMap.get(nodeId) ?? null;
    },
    getAllLockedSystemValues() {
      const out = {};
      for (const item of merged) {
        if (item.sourceLayer !== "system" || !item.lockedValues) continue;
        Object.assign(out, item.lockedValues);
      }
      return Object.freeze(out);
    },
  });
}
