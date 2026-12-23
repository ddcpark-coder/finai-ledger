// UVD V4.3 RC05 — Standardized Adapter SDK Contract.
// Requires full typing (propSpecs) for ALL allowed properties, deep immutability,
// full SemVer 2.0.0 prerelease precedence comparison, and hard prohibition of business props.

export const ADAPTER_SDK_VERSION = "2.0.0-rc05";

const SEMVER_RE = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/;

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
const NUMERIC_IDENT_RE = /^\d+$/;

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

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

// Full SemVer 2.0.0 §11 precedence comparison for prerelease identifiers.
function comparePrerelease(a, b) {
  if (a === b) return 0;
  if (a === null) return 1;
  if (b === null) return -1;
  const pa = a.split(".");
  const pb = b.split(".");
  const len = Math.max(pa.length, pb.length);
  for (let i = 0; i < len; i += 1) {
    if (i >= pa.length) return -1;
    if (i >= pb.length) return 1;
    const ia = pa[i];
    const ib = pb[i];
    if (ia === ib) continue;
    const aNum = NUMERIC_IDENT_RE.test(ia);
    const bNum = NUMERIC_IDENT_RE.test(ib);
    if (aNum && bNum) return Number(ia) - Number(ib);
    if (aNum) return -1;
    if (bNum) return 1;
    return ia < ib ? -1 : 1;
  }
  return 0;
}

export function compareSemVer(a, b) {
  const pa = typeof a === "string" ? parseSemVer(a) : a;
  const pb = typeof b === "string" ? parseSemVer(b) : b;
  if (!pa || !pb) return NaN;
  if (pa.major !== pb.major) return pa.major - pb.major;
  if (pa.minor !== pb.minor) return pa.minor - pb.minor;
  if (pa.patch !== pb.patch) return pa.patch - pb.patch;
  return comparePrerelease(pa.prerelease, pb.prerelease);
}

export function defineComponentContract({
  id,
  platform,
  controlType,
  allowedProps = [],
  propSpecs = {},
  lockedProps = [],
  eventsPreserved = true,
  requireStrictTyping = false,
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
    frozenSpecs[prop] = deepFreeze({ ...spec });
  }

  for (const prop of allowedProps) {
    if (FORBIDDEN_SET.has(String(prop).toLowerCase())) {
      throw new Error(`FORBIDDEN_BUSINESS_PROP: '${prop}' ne sme biti dovoljena predstavitvena lastnost.`);
    }
    if (requireStrictTyping && !Object.prototype.hasOwnProperty.call(frozenSpecs, prop)) {
      throw new Error(`UNTYPED_ALLOWED_PROP: '${prop}' mora imeti definiran tip v propSpecs.`);
    }
  }

  return deepFreeze({
    sdkVersion: ADAPTER_SDK_VERSION,
    id,
    platform,
    controlType: String(controlType || "unknown"),
    allowedProps: [...new Set([...allowedProps, ...Object.keys(frozenSpecs)])],
    propSpecs: frozenSpecs,
    lockedProps: [...new Set(lockedProps)],
    strictTyping: Boolean(requireStrictTyping),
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

export function checkConfigVersionCompatibility(configVersion, minVersion = "4.1.0", maxVersion = "4.3.999") {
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
