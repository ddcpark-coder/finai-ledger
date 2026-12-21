// Undo/Redo history and scoped local persistence with last-valid recovery.
// Local browser storage is only a development/demo fallback; no server sync implied.

import { cloneConfig } from "./defaults.mjs";
import { validateLayoutConfig } from "./validator.mjs";

export function storageKeyForScope(scope = {}) {
  const companyId = String(scope.companyId ?? "demo-company-1").replace(/[^a-zA-Z0-9_-]/g, "");
  const moduleKey = String(scope.moduleKey ?? "uvd_studio").replace(/[^a-zA-Z0-9_-]/g, "");
  const subviewKey = String(scope.subviewKey ?? "default").replace(/[^a-zA-Z0-9_-]/g, "");
  return `finai:uvd:v41:company-${companyId}:module-${moduleKey}:view-${subviewKey}`;
}

export function lastValidKey(baseKey) {
  return `${baseKey}:last-valid`;
}

export function createHistory(initialConfig, maxSize = 50) {
  return {
    past: [],
    present: cloneConfig(initialConfig),
    future: [],
    maxSize,
  };
}

export function pushHistory(history, nextConfig) {
  const nextPast = [...history.past, cloneConfig(history.present)];
  const trimmedPast = nextPast.length > history.maxSize ? nextPast.slice(nextPast.length - history.maxSize) : nextPast;
  return {
    ...history,
    past: trimmedPast,
    present: cloneConfig(nextConfig),
    future: [],
  };
}

export function undoHistory(history) {
  if (history.past.length === 0) return history;
  const previous = history.past[history.past.length - 1];
  return {
    ...history,
    past: history.past.slice(0, -1),
    present: cloneConfig(previous),
    future: [cloneConfig(history.present), ...history.future],
  };
}

export function redoHistory(history) {
  if (history.future.length === 0) return history;
  const [next, ...rest] = history.future;
  return {
    ...history,
    past: [...history.past, cloneConfig(history.present)],
    present: cloneConfig(next),
    future: rest,
  };
}

export function saveWorkspace(storage, key, config, registries) {
  const validation = validateLayoutConfig(config, registries);
  if (!validation.valid) {
    return { saved: false, validation };
  }
  const serialized = JSON.stringify(config);
  storage.setItem(key, serialized);
  storage.setItem(lastValidKey(key), serialized);
  return { saved: true, validation };
}

export function loadWorkspace(storage, key, registries, fallbackConfig) {
  const primaryRaw = storage.getItem(key);
  if (primaryRaw) {
    try {
      const parsed = JSON.parse(primaryRaw);
      const validation = validateLayoutConfig(parsed, registries);
      if (validation.valid) {
        return { config: parsed, status: "loaded", recovered: false, validation };
      }
    } catch {
      // Fall through to last-valid recovery.
    }
  }

  const backupRaw = storage.getItem(lastValidKey(key));
  if (backupRaw) {
    try {
      const parsedBackup = JSON.parse(backupRaw);
      const validation = validateLayoutConfig(parsedBackup, registries);
      if (validation.valid) {
        return { config: parsedBackup, status: "recovered_last_valid", recovered: true, validation };
      }
    } catch {
      // Fall through to safe default.
    }
  }

  const safeDefault = cloneConfig(fallbackConfig);
  return {
    config: safeDefault,
    status: primaryRaw ? "recovered_default" : "default",
    recovered: Boolean(primaryRaw),
    validation: validateLayoutConfig(safeDefault, registries),
  };
}

export function resetWorkspace(storage, key, fallbackConfig) {
  storage.removeItem(key);
  storage.removeItem(lastValidKey(key));
  return cloneConfig(fallbackConfig);
}
