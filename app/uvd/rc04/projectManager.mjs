// UVD V4.2 RC04 (SEC14–SEC18) — Universal Multi-Project Manager.
// Supports registering synthetic projects, isolated project profiles, bundle export/import,
// and independent per-project revision history + rollback.
// NEVER overwrites reserved/existing IDs (especially finai-ledger).

import {
  assertValidPlatforms,
  assertValidProjectId,
  createUniversalProjectRegistry,
  RC04_SCHEMA_VERSION,
  RESERVED_PROJECT_IDS,
} from "./projectRegistry.mjs";
import { migrateConfig } from "./configMigration.mjs";

const PROJECTS_KEY = "finai:uvd:rc04:projects:v1";
const histKey = (projectId) => `finai:uvd:rc04:history:${encodeURIComponent(assertValidProjectId(projectId))}`;

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

export function createUniversalProjectManager({ storage = createMemoryStorage() } = {}) {
  function loadCustom() {
    const raw = storage.getItem(PROJECTS_KEY);
    if (!raw) return [];
    try {
      const parsed = JSON.parse(raw);
      if (!Array.isArray(parsed)) return [];
      const seen = new Set(RESERVED_PROJECT_IDS);
      const safe = [];
      for (const p of parsed) {
        if (!p || p.synthetic !== true || typeof p.id !== "string") continue;
        const cleanId = p.id.trim().toLowerCase();
        if (seen.has(cleanId)) continue;
        seen.add(cleanId);
        safe.push(p);
      }
      return safe;
    } catch {
      return [];
    }
  }

  function saveCustom(list) {
    storage.setItem(PROJECTS_KEY, JSON.stringify(list));
  }

  function loadHistory(projectId) {
    let key;
    try {
      key = histKey(projectId);
    } catch {
      return [];
    }
    const raw = storage.getItem(key);
    if (!raw) return [];
    try {
      const parsed = JSON.parse(raw);
      return Array.isArray(parsed) ? parsed : [];
    } catch {
      return [];
    }
  }

  function saveHistory(projectId, entries) {
    storage.setItem(histKey(projectId), JSON.stringify(entries));
  }

  function getRegistry() {
    return createUniversalProjectRegistry(loadCustom());
  }

  return Object.freeze({
    listProjects: () => getRegistry().list(),

    getProject: (id) => getRegistry().get(id),

    registerSyntheticProject({ id, name, platforms = ["WEB"], adapterId = "adapter.synthetic.web.v1", configSchemaVersion = "4.2.0" }) {
      let cleanId;
      try {
        cleanId = assertValidProjectId(id);
      } catch (err) {
        return { ok: false, reason: "INVALID_PROJECT_ID", error: err.message };
      }
      if (RESERVED_PROJECT_IDS.includes(cleanId)) {
        return { ok: false, reason: "RESERVED_PROJECT_ID" };
      }
      if (getRegistry().get(cleanId)) {
        return { ok: false, reason: "PROJECT_ALREADY_EXISTS" };
      }
      let validPlatforms;
      try {
        validPlatforms = assertValidPlatforms(platforms);
      } catch (err) {
        return { ok: false, reason: "INVALID_PLATFORM", error: err.message };
      }

      const project = Object.freeze({
        id: cleanId,
        name: String(name || cleanId).trim().slice(0, 64),
        kind: "synthetic-sandbox",
        synthetic: true,
        platforms: Object.freeze([...validPlatforms]),
        configSchemaVersion,
        adapterId,
        allowAutoDeploy: false,
        createdAt: new Date().toISOString(),
      });
      const custom = loadCustom();
      custom.push(project);
      saveCustom(custom);

      const hist = loadHistory(cleanId);
      hist.push({ revision: 1, action: "register", snapshot: project, timestamp: project.createdAt });
      saveHistory(cleanId, hist);
      return { ok: true, project };
    },

    updateProjectConfig({ projectId, config }) {
      const proj = getRegistry().get(projectId);
      if (!proj) return { ok: false, reason: "PROJECT_NOT_FOUND" };
      const mig = migrateConfig(config, "4.2.0");
      if (!mig.ok) return { ok: false, reason: mig.reason };
      const hist = loadHistory(projectId);
      const nextRev = hist.length + 1;
      hist.push({
        revision: nextRev,
        action: "config-update",
        snapshot: mig.config,
        migrationSteps: mig.steps,
        timestamp: new Date().toISOString(),
      });
      saveHistory(projectId, hist);
      return { ok: true, revision: nextRev, config: mig.config, migrationSteps: mig.steps };
    },

    listHistory: (projectId) => loadHistory(projectId),

    rollbackProject(projectId, targetRevision) {
      const hist = loadHistory(projectId);
      const target = hist.find((h) => h.revision === targetRevision);
      if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };
      const nextRev = hist.length + 1;
      hist.push({
        revision: nextRev,
        action: "rollback",
        rollbackTo: targetRevision,
        snapshot: target.snapshot,
        timestamp: new Date().toISOString(),
      });
      saveHistory(projectId, hist);
      return { ok: true, revision: nextRev, restoredSnapshot: target.snapshot };
    },

    exportProjectBundle(projectId) {
      const proj = getRegistry().get(projectId);
      if (!proj) return { ok: false, reason: "PROJECT_NOT_FOUND" };
      return {
        ok: true,
        bundleJson: JSON.stringify(
          {
            format: "uvd-project-bundle-v1",
            schemaVersion: RC04_SCHEMA_VERSION,
            exportedAt: new Date().toISOString(),
            project: proj,
            history: loadHistory(projectId),
          },
          null,
          2
        ),
      };
    },

    importProjectBundle(bundleJson) {
      let parsed;
      try {
        parsed = JSON.parse(String(bundleJson || ""));
      } catch {
        return { ok: false, reason: "INVALID_JSON" };
      }
      if (parsed?.format !== "uvd-project-bundle-v1" || !parsed?.project) {
        return { ok: false, reason: "INVALID_BUNDLE_FORMAT" };
      }
      if (parsed.project.synthetic !== true) {
        return { ok: false, reason: "SANDBOX_ONLY_IMPORT" };
      }
      return this.registerSyntheticProject({
        id: parsed.project.id,
        name: parsed.project.name,
        platforms: parsed.project.platforms,
        adapterId: parsed.project.adapterId,
        configSchemaVersion: parsed.project.configSchemaVersion,
      });
    },
  });
}
