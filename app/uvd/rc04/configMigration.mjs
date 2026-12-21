// UVD V4.2 RC04 — Versioned configuration migrations (4.0.0 -> 4.1.0 -> 4.2.0).
// Preserves LayoutNode, design tokens, and backward compatibility with RC01/RC02/RC03 profiles.

export const LATEST_CONFIG_VERSION = "4.2.0";

function normalizeVersion(v) {
  const s = String(v || "4.0.0").trim();
  if (s.startsWith("4.2")) return "4.2.0";
  if (s.startsWith("4.1")) return "4.1.0";
  if (s.startsWith("4.0")) return "4.0.0";
  return s;
}

export function migrateConfig(config, targetVersion = LATEST_CONFIG_VERSION) {
  if (!config || typeof config !== "object") {
    return { ok: false, reason: "INVALID_CONFIG" };
  }
  const copy = JSON.parse(JSON.stringify(config));
  const steps = [];
  let ver = normalizeVersion(copy.schemaVersion);

  if (ver === "4.0.0" && targetVersion !== "4.0.0") {
    copy.density = copy.density ?? "comfortable";
    copy.tokens = copy.tokens && typeof copy.tokens === "object" ? copy.tokens : {};
    copy.schemaVersion = "4.1.0";
    ver = "4.1.0";
    steps.push("4.0.0 -> 4.1.0: dodana density in tokens");
  }

  if (ver === "4.1.0" && targetVersion === "4.2.0") {
    copy.projectId = copy.projectId ?? "finai-ledger";
    copy.platform = copy.platform ?? "WEB";
    copy.compatibility = copy.compatibility ?? { minRuntime: "4.1.0", multiProjectSafe: true };
    copy.schemaVersion = "4.2.0";
    ver = "4.2.0";
    steps.push("4.1.0 -> 4.2.0: dodani metapodatki projectId, platform in compatibility");
  }

  if (ver !== targetVersion) {
    return { ok: false, reason: "UNSUPPORTED_MIGRATION_PATH", from: ver, to: targetVersion };
  }

  return {
    ok: true,
    migrated: steps.length > 0,
    version: ver,
    steps,
    config: copy,
  };
}
