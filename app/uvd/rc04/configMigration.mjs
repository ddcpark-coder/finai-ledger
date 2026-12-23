// UVD V4.3 RC05.1 (SEC18) — Strict SemVer configuration migrations (4.0.0 -> 4.1.0 -> 4.2.0 -> 4.3.0).
// Rejects invalid SemVer strings, downgrades, and unsupported major/minor jumps.
// Preserves LayoutNode, design tokens, and backward compatibility with RC01–RC05 profiles.

import { compareSemVer, FORBIDDEN_BUSINESS_PROPS, parseSemVer } from "./adapterSdk.mjs";

export const LATEST_CONFIG_VERSION = "4.3.0";
const FORBIDDEN_KEY_SET = new Set(FORBIDDEN_BUSINESS_PROPS.map((p) => p.toLowerCase()));

function stripForbiddenKeys(value, stripped, path = "$") {
  if (value === null || typeof value !== "object") return value;
  if (Array.isArray(value)) {
    return value.map((item, idx) => stripForbiddenKeys(item, stripped, `${path}[${idx}]`));
  }
  const clean = {};
  for (const [k, v] of Object.entries(value)) {
    if (FORBIDDEN_KEY_SET.has(k.toLowerCase())) {
      stripped.push(`${path}.${k}`);
      continue;
    }
    clean[k] = stripForbiddenKeys(v, stripped, `${path}.${k}`);
  }
  return clean;
}

export function migrateConfig(config, targetVersion = LATEST_CONFIG_VERSION) {
  if (!config || typeof config !== "object" || Array.isArray(config)) {
    return { ok: false, reason: "INVALID_CONFIG" };
  }
  const sourceStr = String(config.schemaVersion ?? "4.0.0").trim();
  const parsedSource = parseSemVer(sourceStr);
  const parsedTarget = parseSemVer(targetVersion);
  if (!parsedSource || !parsedTarget) {
    return { ok: false, reason: "INVALID_SEMVER" };
  }
  if (compareSemVer(parsedSource, parsedTarget) > 0) {
    return { ok: false, reason: "DOWNGRADE_NOT_ALLOWED", from: sourceStr, to: targetVersion };
  }

  const strippedKeys = [];
  const copy = stripForbiddenKeys(JSON.parse(JSON.stringify(config)), strippedKeys);
  const steps = strippedKeys.length > 0 ? [`sanitized: odstranjeni prepovedani ključi (${strippedKeys.join(", ")})`] : [];
  let ver = `${parsedSource.major}.${parsedSource.minor}.${parsedSource.patch}`;

  if (parsedSource.major !== 4 || parsedTarget.major !== 4) {
    return { ok: false, reason: "UNSUPPORTED_MAJOR_VERSION", from: ver, to: targetVersion };
  }
  if (parsedTarget.minor > 3) {
    return { ok: false, reason: "UNSUPPORTED_TARGET_VERSION", from: ver, to: targetVersion };
  }

  if (parsedSource.minor === 0 && parsedTarget.minor >= 1) {
    copy.density = copy.density ?? "comfortable";
    copy.tokens = copy.tokens && typeof copy.tokens === "object" ? copy.tokens : {};
    copy.schemaVersion = "4.1.0";
    ver = "4.1.0";
    steps.push("4.0.0 -> 4.1.0: dodana density in tokens");
  }

  if (ver.startsWith("4.1.") && parsedTarget.minor >= 2) {
    copy.projectId = copy.projectId ?? "finai-ledger";
    copy.platform = copy.platform ?? "WEB";
    copy.compatibility = copy.compatibility ?? { minRuntime: "4.1.0", multiProjectSafe: true };
    copy.schemaVersion = "4.2.0";
    ver = "4.2.0";
    steps.push("4.1.x -> 4.2.0: dodani metapodatki projectId, platform in compatibility");
  }

  if (ver.startsWith("4.2.") && parsedTarget.minor >= 3) {
    copy.integrityPolicy = copy.integrityPolicy ?? { sha256SidecarRequired: true, strictContractTyping: true };
    copy.sessionPolicy = copy.sessionPolicy ?? { requireAuthenticatedSession: true };
    copy.schemaVersion = targetVersion;
    ver = targetVersion;
    steps.push(`4.2.x -> ${targetVersion}: dodani integrityPolicy in sessionPolicy (RC05.1)`);
  }

  if (parsedSource.minor === parsedTarget.minor && ver !== targetVersion) {
    copy.schemaVersion = targetVersion;
    ver = targetVersion;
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
