// VD-SP02 version history, optimistic concurrency control, diff, and safe publish/rollback.

import { cloneConfig } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";

export function createVersionStore() {
  const entries = new Map(); // tenantId -> { revisions: [...], publishedRevision: number|null, lastValid: config|null }

  function ensureBucket(tenantId) {
    if (!entries.has(tenantId)) {
      entries.set(tenantId, { revisions: [], publishedRevision: null, lastValid: null });
    }
    return entries.get(tenantId);
  }

  return Object.freeze({
    saveRevision({ tenantId, config, registries, expectedRevision = null, author = "demo-user", note = "" }) {
      if (!tenantId) throw new Error("tenantId je obvezen.");
      const validation = validateLayoutConfig(config, registries);
      if (!validation.valid) {
        return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors };
      }

      const bucket = ensureBucket(tenantId);
      const currentRevision = bucket.revisions.length > 0
        ? bucket.revisions[bucket.revisions.length - 1].revision
        : 0;

      if (expectedRevision !== null && expectedRevision !== currentRevision) {
        return {
          ok: false,
          reason: "REVISION_CONFLICT",
          expectedRevision,
          currentRevision,
        };
      }

      const nextRev = currentRevision + 1;
      const snapshot = {
        revision: nextRev,
        tenantId,
        author,
        note,
        timestamp: new Date().toISOString(),
        config: cloneConfig(config),
      };
      bucket.revisions.push(snapshot);
      bucket.lastValid = cloneConfig(config);
      return { ok: true, revision: nextRev, snapshot };
    },

    publish({ tenantId, revision }) {
      const bucket = ensureBucket(tenantId);
      const target = bucket.revisions.find((r) => r.revision === revision);
      if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };
      bucket.publishedRevision = revision;
      bucket.lastValid = cloneConfig(target.config);
      return { ok: true, publishedRevision: revision, config: cloneConfig(target.config) };
    },

    rollback({ tenantId, targetRevision = null }) {
      const bucket = ensureBucket(tenantId);
      if (targetRevision !== null) {
        const target = bucket.revisions.find((r) => r.revision === targetRevision);
        if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };
        bucket.publishedRevision = targetRevision;
        bucket.lastValid = cloneConfig(target.config);
        return { ok: true, revision: targetRevision, config: cloneConfig(target.config) };
      }
      if (!bucket.lastValid) return { ok: false, reason: "NO_LAST_VALID" };
      return { ok: true, revision: bucket.publishedRevision, config: cloneConfig(bucket.lastValid) };
    },

    listRevisions(tenantId) {
      return ensureBucket(tenantId).revisions.map((r) => ({
        revision: r.revision,
        author: r.author,
        note: r.note,
        timestamp: r.timestamp,
      }));
    },

    getRevision(tenantId, revision) {
      const found = ensureBucket(tenantId).revisions.find((r) => r.revision === revision);
      return found ? cloneConfig(found.config) : null;
    },
  });
}

export function diffConfigs(before, after) {
  const changes = [];
  function walk(a, b, path) {
    if (a === b) return;
    const aObj = a !== null && typeof a === "object" && !Array.isArray(a);
    const bObj = b !== null && typeof b === "object" && !Array.isArray(b);
    if (aObj && bObj) {
      const keys = new Set([...Object.keys(a), ...Object.keys(b)]);
      for (const key of keys) {
        if (!(key in a)) changes.push({ type: "added", path: `${path}.${key}`, after: b[key] });
        else if (!(key in b)) changes.push({ type: "removed", path: `${path}.${key}`, before: a[key] });
        else walk(a[key], b[key], `${path}.${key}`);
      }
      return;
    }
    if (JSON.stringify(a) !== JSON.stringify(b)) {
      changes.push({ type: "changed", path, before: a, after: b });
    }
  }
  walk(before, after, "$");
  return changes;
}
