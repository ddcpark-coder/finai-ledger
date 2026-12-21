// UVD V4.2 RC04 (SEC17–SEC18) — Standardized Adapter SDK Contract.
// Typed component contracts, allowed value constraints, strict SemVer checks,
// and hard prohibition of business-data/executable properties.

export const ADAPTER_SDK_VERSION = "1.1.0";

const SEMVER_RE = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z.-]+))?$/;

// SEC18: Business data and executable hooks may NEVER be altered via presentation contracts.
export const FORBIDDEN_BUSINESS_PROPS = Object.freeze([
  "value",
  "checked",
  "selectedValue",
  "selectedIndex",
  "dataSource",
  "records",
  "amount",
  "tax",
  "total",
  "balance",
  "onClick",
  "onChange",
  "command",
  "sql",
  "code",
  "script",
  "eval",
  "dangerouslySetInnerHTML",
]);

const FORBIDDEN_SET = new Set(FORBIDDEN_BUSINESS_PROPS.map((p) => p.toLowerCase()));

export function parseSemVer(version) {
  if (typeof version !== "string") return null;
  const m = version.trim().match(SEMVER_RE);
  if (!m) return null;
  return Object.freeze({
    major: Number(m[1]),
    minor: Number(m[2]),
    patch: Number(m[3]),
    prerelease: m[4] ?? null,
  });
}

export function compareSemVer(a, b) {
  const pa = typeof a === "string" ? parseSemVer(a) : a;
  const pb = typeof b === "string" ? parseSemVer(b) : b;
  if (!pa || !pb) return NaN;
  if (pa.major !== pb.major) return pa.major - pb.major;
  if (pa.minor !== pb.minor) return pa.minor - pb.minor;
  if (pa.patch !== pb.patch) return pa.patch - pb.patch;
  if (pa.prerelease === pb.prerelease) return 0;
  if (pa.prerelease === null) return 1;
  if (pb.prerelease === null) return -1;
  return pa.prerelease < pb.prerelease ? -1 : 1;
}

export function defineComponentContract({
  id,
  platform,
  controlType,
  allowedProps = [],
  propSpecs = {},
  lockedProps = [],
  eventsPreserved = true,
}) {
  if (typeof id !== "string" || !/^[a-z0-9._-]+$/i.test(id)) {
    throw new Error("INVALID_COMPONENT_ID");
  }
  if (!["WEB", "Windows", "Mobile"].includes(platform)) {
    throw new Error("INVALID_COMPONENT_PLATFORM");
  }
  if (eventsPreserved !== true) {
    throw new Error("BUSINESS_EVENTS_MUST_BE_PRESERVED");
  }

  const frozenSpecs = {};
  for (const [prop, spec] of Object.entries(propSpecs || {})) {
    if (FORBIDDEN_SET.has(prop.toLowerCase())) {
      throw new Error(`FORBIDDEN_BUSINESS_PROP: '${prop}' ne sme biti del predstavitvene pogodbe.`);
    }
    if (!spec || typeof spec !== "object" || !["string", "number", "boolean", "enum", "color", "array"].includes(spec.type)) {
      throw new Error(`INVALID_PROP_SPEC: '${prop}'`);
    }
    frozenSpecs[prop] = Object.freeze({
      ...spec,
      ...(Array.isArray(spec.enumValues) ? { enumValues: Object.freeze([...spec.enumValues]) } : {}),
    });
  }

  for (const prop of allowedProps) {
    if (FORBIDDEN_SET.has(String(prop).toLowerCase())) {
      throw new Error(`FORBIDDEN_BUSINESS_PROP: '${prop}' ne sme biti dovoljena predstavitvena lastnost.`);
    }
  }

  return Object.freeze({
    sdkVersion: ADAPTER_SDK_VERSION,
    id,
    platform,
    controlType: String(controlType || "unknown"),
    allowedProps: Object.freeze([...new Set([...allowedProps, ...Object.keys(frozenSpecs)])]),
    propSpecs: Object.freeze(frozenSpecs),
    lockedProps: Object.freeze([...new Set(lockedProps)]),
    eventsPreserved: true,
  });
}

const COLOR_RE = /^(#[0-9a-f]{3}|#[0-9a-f]{6})$/i;

function validateTypedValue(spec, value) {
  switch (spec.type) {
    case "boolean":
      return typeof value === "boolean";
    case "string":
      if (typeof value !== "string") return false;
      if (spec.maxLength !== undefined && value.length > spec.maxLength) return false;
      if (spec.pattern instanceof RegExp && !spec.pattern.test(value)) return false;
      return true;
    case "number":
      if (typeof value !== "number" || !Number.isFinite(value)) return false;
      if (spec.min !== undefined && value < spec.min) return false;
      if (spec.max !== undefined && value > spec.max) return false;
      return true;
    case "enum":
      return Array.isArray(spec.enumValues) && spec.enumValues.includes(value);
    case "color":
      return typeof value === "string" && COLOR_RE.test(value.trim());
    case "array":
      if (!Array.isArray(value)) return false;
      if (spec.maxLength !== undefined && value.length > spec.maxLength) return false;
      return true;
    default:
      return false;
  }
}

export function validateComponentPatch(contract, patch) {
  if (!contract || !patch || typeof patch !== "object" || Array.isArray(patch)) {
    return { valid: false, rejected: [{ prop: "*", reason: "INVALID_INPUT" }] };
  }
  const rejected = [];
  for (const [key, val] of Object.entries(patch)) {
    if (FORBIDDEN_SET.has(key.toLowerCase())) {
      rejected.push({ prop: key, reason: "FORBIDDEN_BUSINESS_PROP" });
    } else if (contract.lockedProps.includes(key)) {
      rejected.push({ prop: key, reason: "LOCKED_PROP" });
    } else if (!contract.allowedProps.includes(key)) {
      rejected.push({ prop: key, reason: "DISALLOWED_PROP" });
    } else if (contract.propSpecs && Object.prototype.hasOwnProperty.call(contract.propSpecs, key)) {
      if (!validateTypedValue(contract.propSpecs[key], val)) {
        rejected.push({ prop: key, reason: "INVALID_VALUE_OR_TYPE" });
      }
    }
  }
  return { valid: rejected.length === 0, rejected };
}

export function checkConfigVersionCompatibility(configVersion, minVersion = "4.1.0", maxVersion = "4.2.999") {
  const cfg = parseSemVer(configVersion);
  const min = parseSemVer(minVersion);
  const normalizedMax = String(maxVersion).endsWith(".x")
    ? String(maxVersion).replace(/\.x$/, ".999")
    : maxVersion;
  const max = parseSemVer(normalizedMax);
  if (!cfg || !min || !max) {
    return { compatible: false, reason: "INVALID_SEMVER" };
  }
  return {
    compatible: compareSemVer(cfg, min) >= 0 && compareSemVer(cfg, max) <= 0,
    configVersion,
    supportedRange: `${minVersion} .. ${maxVersion}`,
  };
}
