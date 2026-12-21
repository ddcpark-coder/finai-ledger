// VD-SP02 hardened version history with:
// - Mandatory optimistic concurrency control (expectedRevision integer required)
// - Deep-frozen immutable historical snapshots
// - Explicit separation of lastValidDraft vs lastPublishedConfig
// - Optional persistent local storage adapter (offline-first)
// - Host-enforced publish/rollback authorization

import { cloneConfig } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import { assertVerifiedHostContext } from "./profiles.mjs";

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) {
    deepFreeze(value[key], seen);
  }
  return Object.freeze(value);
}

function createMemoryHistoryAdapter() {
  const store = new Map();
  return {
    getItem: (k) => (store.has(k) ? store.get(k) : null),
    setItem: (k, v) => store.set(k, String(v)),
    removeItem: (k) => store.delete(k),
  };
}

export function createVersionStore(options = {}) {
  const storage = options.storage ?? createMemoryHistoryAdapter();
  const namespace = String(options.namespace || "finai:uvd:sp02:history").replace(/[^a-zA-Z0-9:_-]/g, "");
  const cache = new Map();

  function storageKey(tenantId) {
    const safeTenant = String(tenantId).replace(/[^a-zA-Z0-9_-]/g, "");
    return `${namespace}:tenant-${safeTenant}`;
  }

  function loadBucket(tenantId) {
    if (cache.has(tenantId)) return cache.get(tenantId);
    let bucket = {
      revisions: [],
      lastValidDraftRevision: null,
      lastValidDraft: null,
      publishedRevision: null,
      lastPublishedConfig: null,
    };
    const raw = storage.getItem(storageKey(tenantId));
    if (raw) {
      try {
        const parsed = JSON.parse(raw);
        if (parsed && Array.isArray(parsed.revisions)) {
          bucket = {
            revisions: parsed.revisions.map((r) => deepFreeze(r)),
            lastValidDraftRevision: parsed.lastValidDraftRevision ?? null,
            lastValidDraft: parsed.lastValidDraft ? deepFreeze(parsed.lastValidDraft) : null,
            publishedRevision: parsed.publishedRevision ?? null,
            lastPublishedConfig: parsed.lastPublishedConfig ? deepFreeze(parsed.lastPublishedConfig) : null,
          };
        }
      } catch {
        // Ignore corrupted history blob; start clean without crashing.
      }
    }
    cache.set(tenantId, bucket);
    return bucket;
  }

  function persistBucket(tenantId, bucket) {
    storage.setItem(storageKey(tenantId), JSON.stringify(bucket));
  }

  return Object.freeze({
    saveRevision({ tenantId, config, registries, expectedRevision, author = "demo-user", note = "", hostContext = null }) {
      if (!tenantId) throw new Error("tenantId je obvezen.");
      if (hostContext) {
        assertVerifiedHostContext(hostContext, "uvd.customize");
        if (hostContext.tenantId !== tenantId) {
          throw new Error("TENANT_ISOLATION_VIOLATION: neujemanje podjetja pri shranjevanju revizije.");
        }
      }

      if (!Number.isInteger(expectedRevision) || expectedRevision < 0) {
        return {
          ok: false,
          reason: "EXPECTED_REVISION_REQUIRED",
          message: "Obvezna optimistična kontrola revizij: expectedRevision mora biti nenegativno celo število.",
        };
      }

      const validation = validateLayoutConfig(config, registries);
      if (!validation.valid) {
        return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors };
      }

      const bucket = loadBucket(tenantId);
      const currentRevision = bucket.revisions.length > 0
        ? bucket.revisions[bucket.revisions.length - 1].revision
        : 0;

      if (expectedRevision !== currentRevision) {
        return {
          ok: false,
          reason: "REVISION_CONFLICT",
          expectedRevision,
          currentRevision,
        };
      }

      const nextRev = currentRevision + 1;
      const frozenSnapshot = deepFreeze({
        revision: nextRev,
        tenantId,
        author: hostContext?.userId ?? author,
        note: String(note || "").slice(0, 200),
        timestamp: new Date().toISOString(),
        config: cloneConfig(config),
      });

      bucket.revisions.push(frozenSnapshot);
      // Saving a draft NEVER mutates publishedRevision / lastPublishedConfig!
      bucket.lastValidDraftRevision = nextRev;
      bucket.lastValidDraft = deepFreeze(cloneConfig(config));
      persistBucket(tenantId, bucket);

      return { ok: true, revision: nextRev, snapshot: frozenSnapshot };
    },

    publish({ tenantId, revision, hostContext }) {
      assertVerifiedHostContext(hostContext, "uvd.publish");
      if (hostContext.tenantId !== tenantId) {
        throw new Error("TENANT_ISOLATION_VIOLATION: neujemanje podjetja pri objavi.");
      }

      const bucket = loadBucket(tenantId);
      const target = bucket.revisions.find((r) => r.revision === revision);
      if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };

      bucket.publishedRevision = revision;
      bucket.lastPublishedConfig = deepFreeze(cloneConfig(target.config));
      persistBucket(tenantId, bucket);
      return { ok: true, publishedRevision: revision, config: cloneConfig(target.config) };
    },

    rollback({ tenantId, targetRevision = null, mode = "published", hostContext }) {
      assertVerifiedHostContext(hostContext, "uvd.rollback");
      if (hostContext.tenantId !== tenantId) {
        throw new Error("TENANT_ISOLATION_VIOLATION: neujemanje podjetja pri obnovitvi.");
      }

      const bucket = loadBucket(tenantId);
      if (targetRevision !== null) {
        const target = bucket.revisions.find((r) => r.revision === targetRevision);
        if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };
        bucket.publishedRevision = targetRevision;
        bucket.lastPublishedConfig = deepFreeze(cloneConfig(target.config));
        persistBucket(tenantId, bucket);
        return { ok: true, mode: "revision", revision: targetRevision, config: cloneConfig(target.config) };
      }

      if (mode === "draft") {
        if (!bucket.lastValidDraft) return { ok: false, reason: "NO_LAST_VALID_DRAFT" };
        return { ok: true, mode: "draft", revision: bucket.lastValidDraftRevision, config: cloneConfig(bucket.lastValidDraft) };
      }

      if (!bucket.lastPublishedConfig) return { ok: false, reason: "NO_PUBLISHED_CONFIG" };
      return { ok: true, mode: "published", revision: bucket.publishedRevision, config: cloneConfig(bucket.lastPublishedConfig) };
    },

    getState(tenantId) {
      const bucket = loadBucket(tenantId);
      return {
        lastValidDraftRevision: bucket.lastValidDraftRevision,
        publishedRevision: bucket.publishedRevision,
        hasDraft: Boolean(bucket.lastValidDraft),
        hasPublished: Boolean(bucket.lastPublishedConfig),
        revisionCount: bucket.revisions.length,
      };
    },

    listRevisions(tenantId) {
      return loadBucket(tenantId).revisions.map((r) => ({
        revision: r.revision,
        author: r.author,
        note: r.note,
        timestamp: r.timestamp,
      }));
    },

    getSnapshot(tenantId, revision) {
      return loadBucket(tenantId).revisions.find((r) => r.revision === revision) ?? null;
    },

    getRevision(tenantId, revision) {
      const found = loadBucket(tenantId).revisions.find((r) => r.revision === revision);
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
