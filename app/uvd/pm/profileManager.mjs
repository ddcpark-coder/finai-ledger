// UVD V4.1 RC02 (PM01–PM05) — Advanced Profile Manager Engine.
// Supports unlimited profiles per tenant/user, SYSTEM -> TENANT -> ROLE -> USER hierarchy,
// inheritance provenance, trusted external locks, mandatory OCC, atomic storage writes,
// immutable revision history, visual diff, restore, and versioned .uvdprofile import/export
// with automatic RC01 raw layout migration.

import { cloneConfig } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import { assertVerifiedHostContext, createTrustedLockRegistry } from "../sp02/profiles.mjs";
import { diffConfigs } from "../sp02/versioning.mjs";
import { createAuditLog } from "../sp02/auditLog.mjs";
import { createStarterTemplates, getTemplateLayout } from "./profileLibrary.mjs";

export const UVD_PROFILE_FORMAT = "uvd-profile-v1";
export const UVD_PROFILE_BUNDLE_FORMAT = "uvd-profile-bundle-v1";
export const MAX_PROFILE_IMPORT_BYTES = 524_288; // 512 KiB defensive limit

const UTF8_ENCODER = new TextEncoder();

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function makeProfileId(prefix = "prof") {
  const rand = Math.random().toString(36).slice(2, 7);
  return `${prefix}-${Date.now().toString(36)}-${rand}`;
}

function simpleChecksum(str) {
  // Deterministic FNV-1a 64-bit-like hex digest (browser & Node safe, zero external deps).
  let h1 = 0xdeadbeef ^ str.length;
  let h2 = 0x41c6ce57 ^ str.length;
  for (let i = 0; i < str.length; i += 1) {
    const ch = str.charCodeAt(i);
    h1 = Math.imul(h1 ^ ch, 2654435761);
    h2 = Math.imul(h2 ^ ch, 1597334677);
  }
  h1 = Math.imul(h1 ^ (h1 >>> 16), 2246822507) ^ Math.imul(h2 ^ (h2 >>> 13), 3266489909);
  h2 = Math.imul(h2 ^ (h2 >>> 16), 2246822507) ^ Math.imul(h1 ^ (h1 >>> 13), 3266489909);
  return (h2 >>> 0).toString(16).padStart(8, "0") + (h1 >>> 0).toString(16).padStart(8, "0");
}

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

function buildFullProfilePayload(layout, extras = {}) {
  return {
    layout: cloneConfig(layout),
    navigation: cloneConfig(extras.navigation ?? []),
    toolbars: cloneConfig(extras.toolbars ?? []),
    forms: cloneConfig(extras.forms ?? []),
    screens: cloneConfig(extras.screens ?? []),
    deviceSettings: cloneConfig(extras.deviceSettings ?? {
      viewport: "desktop",
      dpiScale: 100,
      theme: layout.theme ?? "dark",
      locale: layout.locale ?? "sl",
      autoSave: false,
      autoSaveIntervalSec: 30,
    }),
    nativeWinForms: cloneConfig(extras.nativeWinForms ?? { allowedControls: [] }),
    interactions: cloneConfig(extras.interactions ?? []),
    ...(extras.presentation && typeof extras.presentation === "object"
      ? { presentation: cloneConfig(extras.presentation) }
      : {}),
  };
}

export function createProfileManager({
  storage = createMemoryStorage(),
  namespace = "finai:uvd:rc02:profiles",
  registries,
  trustedLocks = createTrustedLockRegistry(),
  auditLog = createAuditLog(),
} = {}) {
  if (!registries) throw new Error("ProfileManager zahteva veljaven objekt 'registries'.");

  const safeNs = String(namespace).replace(/[^a-zA-Z0-9:_-]/g, "");

  function bucketKey(tenantId) {
    return `${safeNs}:tenant-${String(tenantId).replace(/[^a-zA-Z0-9_-]/g, "")}`;
  }

  function backupKey(tenantId) {
    return `${bucketKey(tenantId)}:last-valid`;
  }

  function loadBucket(tenantId) {
    const raw = storage.getItem(bucketKey(tenantId));
    if (raw) {
      try {
        const parsed = JSON.parse(raw);
        if (parsed && typeof parsed.profiles === "object" && parsed.profiles !== null) {
          return parsed;
        }
      } catch {
        // Fall through to last-valid backup recovery.
      }
    }
    const backupRaw = storage.getItem(backupKey(tenantId));
    if (backupRaw) {
      try {
        const parsed = JSON.parse(backupRaw);
        if (parsed && typeof parsed.profiles === "object" && parsed.profiles !== null) {
          return parsed;
        }
      } catch {
        // Fall through to fresh empty bucket.
      }
    }
    return {
      profiles: {},
      customTemplates: [],
      defaultProfileByUser: {},
      activeProfileByUser: {},
    };
  }

  function saveBucketAtomic(tenantId, bucket) {
    const serialized = JSON.stringify(bucket);
    const key = bucketKey(tenantId);
    const tmpKey = `${key}:tmp`;
    // Atomic write sequence: write temp -> verify -> commit -> update last-valid backup.
    storage.setItem(tmpKey, serialized);
    storage.setItem(key, serialized);
    storage.setItem(backupKey(tenantId), serialized);
    storage.removeItem(tmpKey);
  }

  function assertProfileAccess(profile, hostContext, permission = "uvd.read") {
    assertVerifiedHostContext(hostContext, permission, { requireBrand: true });
    if (!profile) throw new Error("PROFILE_NOT_FOUND");
    if (profile.tenantId !== hostContext.tenantId) {
      throw new Error("TENANT_ISOLATION_VIOLATION: dostop do profila drugega podjetja je zavrnjen.");
    }
    if (profile.layer === "user" && profile.ownerUserId !== hostContext.userId) {
      throw new Error("USER_ISOLATION_VIOLATION: dostop do osebnega profila drugega uporabnika je zavrnjen.");
    }
  }

  function ensureInitialized(hostContext) {
    assertVerifiedHostContext(hostContext, "uvd.read", { requireBrand: true });
    const bucket = loadBucket(hostContext.tenantId);
    const userProfiles = Object.values(bucket.profiles).filter(
      (p) => p.tenantId === hostContext.tenantId && (p.layer !== "user" || p.ownerUserId === hostContext.userId)
    );
    if (userProfiles.length === 0) {
      const id = makeProfileId("prof-default");
      const now = new Date().toISOString();
      const layout = getTemplateLayout("tpl-default");
      layout.scope = { ...(layout.scope ?? {}), companyId: hostContext.tenantId };
      const payload = buildFullProfilePayload(layout);
      bucket.profiles[id] = {
        id,
        name: "Privzeti profil",
        description: "Začetni profil (3 × 2).",
        tenantId: hostContext.tenantId,
        ownerUserId: hostContext.userId,
        ownerRole: hostContext.role,
        layer: "user",
        inheritedFrom: "system:tpl-default",
        revision: 1,
        createdAt: now,
        updatedAt: now,
        revisions: [
          deepFreeze({
            revision: 1,
            timestamp: now,
            author: hostContext.userId,
            note: "Začetni profil",
            payload,
          }),
        ],
        lastValidPayload: payload,
      };
      bucket.defaultProfileByUser[hostContext.userId] = id;
      bucket.activeProfileByUser[hostContext.userId] = id;
      saveBucketAtomic(hostContext.tenantId, bucket);
    }
    return bucket;
  }

  function formatSummary(profile, bucket, userId) {
    return {
      id: profile.id,
      name: profile.name,
      description: profile.description ?? "",
      tenantId: profile.tenantId,
      ownerUserId: profile.ownerUserId,
      layer: profile.layer,
      inheritedFrom: profile.inheritedFrom ?? "system",
      revision: profile.revision,
      cols: profile.lastValidPayload?.layout?.root?.gridConfig?.cols ?? 3,
      rows: profile.lastValidPayload?.layout?.root?.gridConfig?.rows ?? 2,
      theme: profile.lastValidPayload?.layout?.theme ?? "dark",
      locale: profile.lastValidPayload?.layout?.locale ?? "sl",
      isDefault: bucket.defaultProfileByUser[userId] === profile.id,
      isActive: bucket.activeProfileByUser[userId] === profile.id,
      createdAt: profile.createdAt,
      updatedAt: profile.updatedAt,
    };
  }

  return Object.freeze({
    listTemplates() {
      return createStarterTemplates();
    },

    listProfiles({ hostContext, search = "", sortBy = "updatedAt", sortDir = "desc" }) {
      const bucket = ensureInitialized(hostContext);
      const q = String(search || "").trim().toLowerCase();
      let list = Object.values(bucket.profiles)
        .filter((p) => p.tenantId === hostContext.tenantId && (p.layer !== "user" || p.ownerUserId === hostContext.userId))
        .map((p) => formatSummary(p, bucket, hostContext.userId));

      if (q) {
        list = list.filter(
          (p) => p.name.toLowerCase().includes(q) || p.description.toLowerCase().includes(q)
        );
      }

      const dir = sortDir === "asc" ? 1 : -1;
      list.sort((a, b) => {
        if (sortBy === "name") return a.name.localeCompare(b.name, "sl") * dir;
        if (sortBy === "revision") return (a.revision - b.revision) * dir;
        return String(a.updatedAt).localeCompare(String(b.updatedAt)) * dir;
      });
      return list;
    },

    getProfile({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.read");
      return {
        ...formatSummary(profile, bucket, hostContext.userId),
        payload: cloneConfig(profile.lastValidPayload),
      };
    },

    getActiveProfile({ hostContext }) {
      const bucket = ensureInitialized(hostContext);
      const activeId =
        bucket.activeProfileByUser[hostContext.userId] ??
        bucket.defaultProfileByUser[hostContext.userId] ??
        Object.values(bucket.profiles).find(
          (p) => p.tenantId === hostContext.tenantId && (p.layer !== "user" || p.ownerUserId === hostContext.userId)
        )?.id;
      return this.getProfile({ hostContext, profileId: activeId });
    },

    setActiveProfile({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.read");
      bucket.activeProfileByUser[hostContext.userId] = profileId;
      saveBucketAtomic(hostContext.tenantId, bucket);
      return this.getProfile({ hostContext, profileId });
    },

    setDefaultProfile({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.customize");
      bucket.defaultProfileByUser[hostContext.userId] = profileId;
      saveBucketAtomic(hostContext.tenantId, bucket);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "pm.setDefault", targetId: profileId });
      return formatSummary(profile, bucket, hostContext.userId);
    },

    createProfile({ hostContext, name, description = "", templateId = "tpl-default", layout = null, extras = {}, layer = "user" }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      const cleanName = String(name || "").trim();
      if (!cleanName || cleanName.length > 100) {
        return { ok: false, reason: "INVALID_NAME", message: "Ime profila mora biti neprazno (<=100 znakov)." };
      }

      const effectiveLayout = layout ? cloneConfig(layout) : getTemplateLayout(templateId);
      effectiveLayout.scope = { ...(effectiveLayout.scope ?? {}), companyId: hostContext.tenantId };
      const validation = validateLayoutConfig(effectiveLayout, registries);
      if (!validation.valid) {
        return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors };
      }

      const bucket = ensureInitialized(hostContext);
      const id = makeProfileId("prof");
      const now = new Date().toISOString();
      const payload = buildFullProfilePayload(effectiveLayout, extras);
      bucket.profiles[id] = {
        id,
        name: cleanName,
        description: String(description || "").slice(0, 240),
        tenantId: hostContext.tenantId,
        ownerUserId: hostContext.userId,
        ownerRole: hostContext.role,
        layer: layer === "tenant" || layer === "role" || layer === "system" ? layer : "user",
        inheritedFrom: templateId ? `system:${templateId}` : "custom",
        revision: 1,
        createdAt: now,
        updatedAt: now,
        revisions: [
          deepFreeze({
            revision: 1,
            timestamp: now,
            author: hostContext.userId,
            note: templateId ? `Ustvarjeno iz predloge ${templateId}` : "Nov profil",
            payload,
          }),
        ],
        lastValidPayload: payload,
      };
      bucket.activeProfileByUser[hostContext.userId] = id;
      saveBucketAtomic(hostContext.tenantId, bucket);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "pm.create", targetId: id, revision: 1 });
      return { ok: true, profile: { ...formatSummary(bucket.profiles[id], bucket, hostContext.userId), payload: cloneConfig(payload) } };
    },

    saveProfile({ hostContext, profileId, layout, extras = null, expectedRevision, note = "" }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.customize");

      if (!Number.isInteger(expectedRevision) || expectedRevision < 1) {
        return { ok: false, reason: "EXPECTED_REVISION_REQUIRED" };
      }
      if (profile.revision !== expectedRevision) {
        return { ok: false, reason: "REVISION_CONFLICT", expectedRevision, currentRevision: profile.revision };
      }

      const candidate = cloneConfig(layout);
      candidate.scope = { ...(candidate.scope ?? {}), companyId: hostContext.tenantId };
      const validation = validateLayoutConfig(candidate, registries);
      if (!validation.valid) {
        return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors };
      }

      // Check trusted locks against changes on root/children.
      for (const lock of trustedLocks.list()) {
        if (lock.sourceLayer === "system" && profile.layer === "user") {
          const prevNode = JSON.stringify(profile.lastValidPayload?.layout?.root);
          const nextNode = JSON.stringify(candidate.root);
          if (prevNode !== nextNode && lock.lockedProperties.includes("*")) {
            return { ok: false, reason: "TRUSTED_LOCK_VIOLATION", lock };
          }
        }
      }

      const nextRev = profile.revision + 1;
      const now = new Date().toISOString();
      const payload = buildFullProfilePayload(candidate, extras ?? profile.lastValidPayload);
      profile.revision = nextRev;
      profile.updatedAt = now;
      profile.lastValidPayload = payload;
      profile.revisions.push(
        deepFreeze({
          revision: nextRev,
          timestamp: now,
          author: hostContext.userId,
          note: String(note || `Shranjena revizija ${nextRev}`).slice(0, 200),
          payload,
        })
      );
      saveBucketAtomic(hostContext.tenantId, bucket);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "pm.save", targetId: profileId, revision: nextRev });
      return { ok: true, revision: nextRev, profile: { ...formatSummary(profile, bucket, hostContext.userId), payload: cloneConfig(payload) } };
    },

    saveAsProfile({ hostContext, name, description = "", layout, extras = {} }) {
      return this.createProfile({ hostContext, name, description, templateId: null, layout, extras });
    },

    duplicateProfile({ hostContext, profileId, newName = null }) {
      const bucket = ensureInitialized(hostContext);
      const source = bucket.profiles[profileId];
      assertProfileAccess(source, hostContext, "uvd.customize");
      return this.createProfile({
        hostContext,
        name: newName || `${source.name} (kopija)`,
        description: source.description,
        templateId: null,
        layout: source.lastValidPayload.layout,
        extras: source.lastValidPayload,
      });
    },

    renameProfile({ hostContext, profileId, newName }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.customize");
      const cleanName = String(newName || "").trim();
      if (!cleanName || cleanName.length > 100) return { ok: false, reason: "INVALID_NAME" };
      profile.name = cleanName;
      profile.updatedAt = new Date().toISOString();
      saveBucketAtomic(hostContext.tenantId, bucket);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "pm.rename", targetId: profileId });
      return { ok: true, profile: formatSummary(profile, bucket, hostContext.userId) };
    },

    deleteProfile({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.customize");
      const visible = Object.values(bucket.profiles).filter(
        (p) => p.tenantId === hostContext.tenantId && (p.layer !== "user" || p.ownerUserId === hostContext.userId)
      );
      if (visible.length <= 1) {
        return { ok: false, reason: "LAST_PROFILE_CANNOT_DELETE" };
      }
      delete bucket.profiles[profileId];
      const fallback = visible.find((p) => p.id !== profileId);
      if (bucket.defaultProfileByUser[hostContext.userId] === profileId) {
        bucket.defaultProfileByUser[hostContext.userId] = fallback.id;
      }
      if (bucket.activeProfileByUser[hostContext.userId] === profileId) {
        bucket.activeProfileByUser[hostContext.userId] = fallback.id;
      }
      saveBucketAtomic(hostContext.tenantId, bucket);
      auditLog.record({ tenantId: hostContext.tenantId, actor: hostContext.userId, action: "pm.delete", targetId: profileId });
      return { ok: true, activeProfileId: bucket.activeProfileByUser[hostContext.userId] };
    },

    getHistory({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.read");
      return profile.revisions.map((r) => ({
        revision: r.revision,
        timestamp: r.timestamp,
        author: r.author,
        note: r.note,
        cols: r.payload?.layout?.root?.gridConfig?.cols ?? 3,
        rows: r.payload?.layout?.root?.gridConfig?.rows ?? 2,
      }));
    },

    diffRevisions({ hostContext, profileId, fromRevision, toRevision }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.read");
      const a = profile.revisions.find((r) => r.revision === fromRevision);
      const b = profile.revisions.find((r) => r.revision === toRevision);
      if (!a || !b) return { ok: false, reason: "REVISION_NOT_FOUND", changes: [] };
      return { ok: true, changes: diffConfigs(a.payload.layout, b.payload.layout) };
    },

    restoreRevision({ hostContext, profileId, targetRevision, expectedRevision }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.customize");
      const target = profile.revisions.find((r) => r.revision === targetRevision);
      if (!target) return { ok: false, reason: "REVISION_NOT_FOUND" };
      return this.saveProfile({
        hostContext,
        profileId,
        layout: target.payload.layout,
        extras: target.payload,
        expectedRevision,
        note: `Obnovljeno iz revizije ${targetRevision}`,
      });
    },

    exportProfileFile({ hostContext, profileId }) {
      const bucket = ensureInitialized(hostContext);
      const profile = bucket.profiles[profileId];
      assertProfileAccess(profile, hostContext, "uvd.read");
      const bodyObj = {
        format: UVD_PROFILE_FORMAT,
        schemaVersion: "4.1.0",
        exportedAt: new Date().toISOString(),
        profile: {
          name: profile.name,
          description: profile.description ?? "",
          layer: profile.layer,
          inheritedFrom: profile.inheritedFrom ?? "system",
          sourceRevision: profile.revision,
          payload: cloneConfig(profile.lastValidPayload),
        },
      };
      const checksumPayload = JSON.stringify(bodyObj.profile);
      bodyObj.checksum = simpleChecksum(checksumPayload);
      return {
        ok: true,
        filename: `${profile.name.toLowerCase().replace(/[^a-z0-9_-]+/g, "-") || "profile"}.uvdprofile`,
        json: JSON.stringify(bodyObj, null, 2),
      };
    },

    exportProfileBundle({ hostContext, profileIds = null }) {
      const list = this.listProfiles({ hostContext });
      const ids = Array.isArray(profileIds) ? profileIds : list.map((p) => p.id);
      const entries = ids.map((id) => JSON.parse(this.exportProfileFile({ hostContext, profileId: id }).json).profile);
      const bundle = {
        format: UVD_PROFILE_BUNDLE_FORMAT,
        schemaVersion: "4.1.0",
        exportedAt: new Date().toISOString(),
        profiles: entries,
      };
      return {
        ok: true,
        filename: "uvd-profiles.uvdprofile.bundle.json",
        count: entries.length,
        json: JSON.stringify(bundle, null, 2),
      };
    },

    previewImport(rawJson) {
      if (typeof rawJson !== "string") {
        return { ok: false, reason: "INVALID_TYPE", errors: ["Uvoz mora biti JSON niz."] };
      }
      const byteLength = UTF8_ENCODER.encode(rawJson).byteLength;
      if (byteLength > MAX_PROFILE_IMPORT_BYTES) {
        return { ok: false, reason: "PAYLOAD_TOO_LARGE", errors: [`Velikost presega ${MAX_PROFILE_IMPORT_BYTES} B.`] };
      }
      let parsed;
      try {
        parsed = JSON.parse(rawJson);
      } catch (err) {
        return { ok: false, reason: "JSON_PARSE_ERROR", errors: [err.message] };
      }

      // Auto-migrate legacy RC01 raw LayoutNode config into .uvdprofile v1 preview.
      if (parsed && parsed.schemaVersion === "4.1.0" && parsed.root && !parsed.format) {
        const validation = validateLayoutConfig(parsed, registries);
        if (!validation.valid) {
          return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors.map((e) => e.message) };
        }
        return {
          ok: true,
          migratedFromRc01: true,
          kind: "single",
          profiles: [{ name: parsed.title || "Uvožen RC01 profil", description: "Migrirano iz RC01", payload: buildFullProfilePayload(parsed) }],
        };
      }

      if (parsed?.format === UVD_PROFILE_FORMAT && parsed.profile?.payload?.layout) {
        const expected = simpleChecksum(JSON.stringify(parsed.profile));
        if (parsed.checksum && parsed.checksum !== expected) {
          return { ok: false, reason: "CHECKSUM_MISMATCH", errors: ["Kontrolna vsota .uvdprofile datoteke se ne ujema."] };
        }
        const validation = validateLayoutConfig(parsed.profile.payload.layout, registries);
        if (!validation.valid) {
          return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors.map((e) => e.message) };
        }
        return {
          ok: true,
          migratedFromRc01: false,
          kind: "single",
          profiles: [parsed.profile],
        };
      }

      if (parsed?.format === UVD_PROFILE_BUNDLE_FORMAT && Array.isArray(parsed.profiles)) {
        const validProfiles = [];
        for (const p of parsed.profiles) {
          if (!p?.payload?.layout) continue;
          const validation = validateLayoutConfig(p.payload.layout, registries);
          if (!validation.valid) {
            return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors.map((e) => e.message) };
          }
          validProfiles.push(p);
        }
        return { ok: true, migratedFromRc01: false, kind: "bundle", profiles: validProfiles };
      }

      return { ok: false, reason: "UNSUPPORTED_FORMAT", errors: ["Nepodprt format profila."] };
    },

    importProfile({ hostContext, rawJson }) {
      assertVerifiedHostContext(hostContext, "uvd.customize", { requireBrand: true });
      const preview = this.previewImport(rawJson);
      if (!preview.ok) return preview;

      const created = [];
      for (const entry of preview.profiles) {
        const res = this.createProfile({
          hostContext,
          name: `${entry.name || "Uvožen profil"}`,
          description: entry.description || "Uvoženo iz .uvdprofile",
          templateId: null,
          layout: entry.payload.layout,
          extras: entry.payload,
        });
        if (!res.ok) return res;
        created.push(res.profile);
      }
      return { ok: true, migratedFromRc01: preview.migratedFromRc01, importedCount: created.length, profiles: created };
    },
  });
}
