// VD-SP05 Universal Integration Engine (SYNTHETIC project profiles ONLY).
// Never accesses external repositories, live databases, or infrastructure.

import crypto from "node:crypto";
import { cloneConfig, createDefaultWorkspace } from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import { discoverWebComponents } from "../sp03/interactions.mjs";

// 1. Universal synthetic project profiles & isolated adapters.
export function createSyntheticProjectProfiles() {
  return Object.freeze([
    Object.freeze({ id: "synth-finai-web", platform: "web", label: "FinAI Web (sintetični profil)", tenantScope: "demo-company-1", syntheticOnly: true }),
    Object.freeze({ id: "synth-finai-desktop", platform: "winforms", label: "FinAI Windows (sintetični profil)", tenantScope: "demo-company-1", syntheticOnly: true }),
    Object.freeze({ id: "synth-generic-erp", platform: "hybrid", label: "Univerzalni ERP (sintetični profil)", tenantScope: "demo-erp-1", syntheticOnly: true }),
  ]);
}

export function createIsolatedProjectAdapter(profile) {
  if (!profile?.id || profile.syntheticOnly !== true) {
    throw new Error("VD-SP05 dovoljuje izključno sintetične izolirane projektne profile.");
  }
  const boundConfig = cloneConfig(createDefaultWorkspace());
  boundConfig.scope = {
    companyId: profile.tenantScope,
    moduleKey: profile.id.replace(/[^a-zA-Z0-9_-]/g, "_"),
    subviewKey: "default",
  };
  return Object.freeze({
    profileId: profile.id,
    platform: profile.platform,
    syntheticOnly: true,
    getConfig: () => cloneConfig(boundConfig),
  });
}

// 2. Unified Web + Windows Discovery Engine (explicit approval gate).
export function runUniversalDiscovery({ webManifests = [], winFormsControls = [] }) {
  const web = discoverWebComponents(webManifests);
  const windowsProposals = [];
  const windowsRejected = [];

  for (const ctrl of Array.isArray(winFormsControls) ? winFormsControls : []) {
    const allowedTypes = new Set(["Label", "TextBox", "Button", "DataGridView", "ComboBox", "CheckBox", "Panel", "TabControl"]);
    if (!ctrl?.name || !allowedTypes.has(ctrl.controlType)) {
      windowsRejected.push({ name: ctrl?.name ?? null, reason: "DISALLOWED_WINFORMS_CONTROL" });
      continue;
    }
    windowsProposals.push({
      id: `win.${ctrl.controlType.toLowerCase()}.${ctrl.name}`,
      platform: "winforms",
      controlType: ctrl.controlType,
      name: ctrl.name,
      status: "pending_approval",
      syntheticOnly: true,
    });
  }

  return {
    webProposals: web.proposals,
    webRejected: web.rejected,
    windowsProposals,
    windowsRejected,
  };
}

// 3. Version migrations (4.0.0 -> 4.1.0 -> 4.2.0-preview) with validation & rollback.
export function migrateConfigVersion(config, targetVersion = "4.1.0", registries) {
  const original = cloneConfig(config);
  const migrated = cloneConfig(config);
  const steps = [];

  if (migrated.schemaVersion === "4.0.0" && (targetVersion === "4.1.0" || targetVersion === "4.2.0")) {
    migrated.schemaVersion = "4.1.0";
    migrated.density = migrated.density || "comfortable";
    migrated.tokens = migrated.tokens || {};
    steps.push("4.0.0->4.1.0");
  }

  if (migrated.schemaVersion === "4.1.0" && targetVersion === "4.2.0") {
    migrated.schemaVersion = "4.2.0";
    steps.push("4.1.0->4.2.0");
  }

  // Validate against 4.1.0 schema when targeting 4.1.0.
  const validation = targetVersion === "4.1.0" && registries
    ? validateLayoutConfig(migrated, registries)
    : { valid: true, errors: [] };

  if (!validation.valid) {
    return { ok: false, config: original, steps, rolledBack: true, validation };
  }
  return { ok: true, config: migrated, steps, rolledBack: false, validation };
}

// 4. Safe GitHub publication manifest builder (dry-run bundle + SHA256 digest, zero direct push).
export function buildGitHubPublicationManifest({ projectId, config, registries, author = "uvd-studio" }) {
  const validation = validateLayoutConfig(config, registries);
  if (!validation.valid) {
    return { ok: false, reason: "VALIDATION_FAILED", errors: validation.errors };
  }
  const serialized = JSON.stringify(config, null, 2);
  const sha256 = crypto.createHash("sha256").update(serialized, "utf8").digest("hex");
  return {
    ok: true,
    dryRun: true,
    projectId,
    author,
    schemaVersion: config.schemaVersion,
    sha256,
    byteLength: Buffer.byteLength(serialized, "utf8"),
    suggestedBranch: `uvd-config/${String(projectId).replace(/[^a-zA-Z0-9_-]/g, "-")}-${sha256.slice(0, 8)}`,
    payloadJson: serialized,
  };
}

// 5. AI Draft Assistant (strictly deterministic DRAFT-ONLY; never auto-applied!).
export function generateAiLayoutDraft(promptText, registries) {
  const text = String(promptText || "").toLowerCase();
  const base = createDefaultWorkspace();
  const cols = text.includes("4") ? 4 : 3;
  const rows = text.includes("3") ? 3 : 2;
  base.root.gridConfig = { cols, rows, gap: 14 };
  base.root.label = `AI osnutek mreže ${cols} × ${rows}`;
  if (text.includes("svetl") || text.includes("light")) base.theme = "light";
  if (text.includes("en") || text.includes("english") || text.includes("angle")) base.locale = "en";
  if (text.includes("line") || text.includes("črt")) {
    const chart = base.root.children.find((n) => n.id === "widget-cashflow");
    if (chart) chart.props = { ...(chart.props ?? {}), chartType: "line" };
  }
  const validation = validateLayoutConfig(base, registries);
  return {
    draftOnly: true,
    mode: "deterministic_template",
    liveAiConnected: false,
    modelProvider: null,
    synthetic: true,
    autoApplied: false,
    requiresHumanApproval: true,
    promptEcho: String(promptText || "").slice(0, 200),
    config: base,
    validation,
  };
}

// 6. Advanced multi-dimension pivot aggregation over synthetic rows.
export function computeMultiDimensionPivot(rows, primaryKey, secondaryKey, metricKey) {
  const map = new Map();
  for (const row of Array.isArray(rows) ? rows : []) {
    const k1 = String(row?.[primaryKey] ?? "ostalo");
    const k2 = String(row?.[secondaryKey] ?? "vse");
    const key = `${k1}::${k2}`;
    const cur = map.get(key) ?? { primary: k1, secondary: k2, count: 0, total: 0 };
    const val = Number(row?.[metricKey] ?? 0);
    cur.count += 1;
    cur.total += Number.isFinite(val) ? val : 0;
    map.set(key, cur);
  }
  return [...map.values()]
    .map((r) => ({ ...r, total: Math.round(r.total * 100) / 100 }))
    .sort((a, b) => b.total - a.total);
}
