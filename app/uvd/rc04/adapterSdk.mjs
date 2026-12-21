// UVD V4.1 RC04 (Preparation) — Standardized Adapter SDK Contract.
// Validates component registration contracts, config version compatibility,
// and platform capability matrices without executing arbitrary code.

export const ADAPTER_SDK_VERSION = "1.0.0-prep";

export function defineComponentContract({
  id,
  platform,
  controlType,
  allowedProps = [],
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
  return Object.freeze({
    sdkVersion: ADAPTER_SDK_VERSION,
    id,
    platform,
    controlType: String(controlType || "unknown"),
    allowedProps: Object.freeze([...new Set(allowedProps)]),
    lockedProps: Object.freeze([...new Set(lockedProps)]),
    eventsPreserved: true,
  });
}

export function validateComponentPatch(contract, patch) {
  if (!contract || !patch || typeof patch !== "object") {
    return { valid: false, reason: "INVALID_INPUT" };
  }
  const rejected = [];
  for (const key of Object.keys(patch)) {
    if (contract.lockedProps.includes(key)) {
      rejected.push({ prop: key, reason: "LOCKED_PROP" });
    } else if (!contract.allowedProps.includes(key)) {
      rejected.push({ prop: key, reason: "DISALLOWED_PROP" });
    }
  }
  return { valid: rejected.length === 0, rejected };
}

export function checkConfigVersionCompatibility(configVersion, minVersion = "4.1.0", maxVersion = "4.2.x") {
  const majorMinor = (v) => {
    const parts = String(v || "").split(".");
    return parts.length >= 2 ? Number(parts[0]) * 100 + Number(parts[1]) : NaN;
  };
  const cfg = majorMinor(configVersion);
  const min = majorMinor(minVersion);
  const max = maxVersion.endsWith(".x") ? majorMinor(maxVersion.replace(".x", ".0")) : majorMinor(maxVersion);
  if (!Number.isFinite(cfg) || !Number.isFinite(min) || !Number.isFinite(max)) {
    return { compatible: false, reason: "INVALID_VERSION" };
  }
  return {
    compatible: cfg >= min && cfg <= max,
    configVersion,
    supportedRange: `${minVersion} .. ${maxVersion}`,
  };
}
