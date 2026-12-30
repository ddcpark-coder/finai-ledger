// FinAI SP09/P19 — version and manifest policy. No installer execution here.
// V1 remains a development preview only; V2 binds compatibility in the signed body.
const VERSION = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?(?:\+([0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*))?$/;
const TARGETS = new Set(["web", "windows_standard", "windows_full_offline", "mobile_pwa", "uvd_standard", "uvd_full_offline"]);
const ARCHITECTURES = new Set(["win-x64", "web"]);
const SHA = /^[a-f0-9]{64}$/i;
const COMMIT = /^[a-f0-9]{40}$/i;
const KEY_ID = /^[a-zA-Z0-9_.-]{1,80}$/;
const HEX64 = /^[a-f0-9]{128}$/i;

function parseSemver(version) {
  if (typeof version !== "string" || version.length > 200) return null;
  const m = VERSION.exec(version);
  if (!m) return null;
  const pre = m[4]?.split(".") ?? null;
  if (pre?.some(id => /^0\d+$/.test(id))) return null;
  return { core: m.slice(1, 4).map(BigInt), pre };
}

export function compareSemver(a, b) {
  const x = parseSemver(a), y = parseSemver(b);
  if (!x || !y) throw new Error("INVALID_SEMVER");
  const cmp = (l, r) => l === r ? 0 : l < r ? -1 : 1;
  for (let i = 0; i < 3; i++) {
    const n = cmp(x.core[i], y.core[i]);
    if (n) return n;
  }
  if (!x.pre || !y.pre) return x.pre === y.pre ? 0 : x.pre ? -1 : 1;
  for (let i = 0; i < Math.min(x.pre.length, y.pre.length); i++) {
    const l = x.pre[i], r = y.pre[i];
    const ln = /^\d+$/.test(l), rn = /^\d+$/.test(r);
    const n = ln && rn ? cmp(BigInt(l), BigInt(r))
      : ln !== rn ? (ln ? -1 : 1) : cmp(l, r);
    if (n) return n;
  }
  return cmp(x.pre.length, y.pre.length);
}

const denied = reason => ({ allowed: false, reason });
const isText = (value, matcher) => typeof value === "string" && matcher.test(value);

export function rapidUpdateSigningBody(manifest) {
  // Domain-separated and versioned; ALL compatibility and trust fields are bound.
  return JSON.stringify([
    "FinAI RapidUpdate", 2, manifest.channel, manifest.target, manifest.architecture,
    manifest.version, manifest.minimumInstalledVersion, manifest.artifactSha256.toLowerCase(),
    manifest.gitCommitSha.toLowerCase(), manifest.recoveryPointRequired, manifest.issuerKeyId,
  ]);
}

export function verifyRapidUpdateManifest({
  manifest, currentVersion, expectedTarget, expectedArchitecture,
  allowUnsignedDev = false, verifySignature = null,
}) {
  if (!manifest || typeof manifest !== "object" || Array.isArray(manifest)) return denied("INVALID_MANIFEST");
  if (!TARGETS.has(manifest.target)) return denied("UNSUPPORTED_TARGET");
  if (!parseSemver(manifest.version) || !parseSemver(currentVersion)) return denied("INVALID_SEMVER");
  if (compareSemver(manifest.version, currentVersion) <= 0) return denied("DOWNGRADE_OR_SAME_VERSION_REJECTED");
  if (!isText(manifest.artifactSha256, SHA)) return denied("INVALID_ARTIFACT_SHA256");
  if (!isText(manifest.gitCommitSha, COMMIT)) return denied("INVALID_GIT_COMMIT_SHA");
  if (manifest.recoveryPointRequired !== true) return denied("RECOVERY_POINT_REQUIRED");

  const v2 = manifest.schemaVersion === 2;
  if (!v2 && manifest.schemaVersion !== undefined) return denied("UNSUPPORTED_MANIFEST_SCHEMA");
  const signed = Object.hasOwn(manifest, "signature");
  let signatureStatus = "unsigned_dev_only";
  if (!v2) {
    // Preserve V1 unsigned preview compatibility; it cannot authorize an install.
    if (signed || expectedTarget !== undefined || expectedArchitecture !== undefined)
      return denied("MANIFEST_SCHEMA_REQUIRED");
    if (allowUnsignedDev !== true) return denied("UNSIGNED_RELEASE_BLOCKED");
  } else {
    if (!TARGETS.has(expectedTarget) || manifest.target !== expectedTarget) return denied("TARGET_MISMATCH");
    if (!ARCHITECTURES.has(expectedArchitecture) || manifest.architecture !== expectedArchitecture)
      return denied("ARCHITECTURE_MISMATCH");
    const isWeb = manifest.target === "web" || manifest.target === "mobile_pwa";
    if (manifest.architecture !== (isWeb ? "web" : "win-x64")) return denied("ARCHITECTURE_TARGET_MISMATCH");
    if (!parseSemver(manifest.minimumInstalledVersion)
      || compareSemver(manifest.minimumInstalledVersion, manifest.version) >= 0)
      return denied("INVALID_MINIMUM_VERSION");
    if (compareSemver(currentVersion, manifest.minimumInstalledVersion) < 0)
      return denied("INSTALLED_VERSION_INCOMPATIBLE");
    if (manifest.channel !== "release" && manifest.channel !== "synthetic_qa")
      return denied("INVALID_RELEASE_CHANNEL");
    if (signed) {
      if (manifest.channel !== "release" || !isText(manifest.issuerKeyId, KEY_ID)
        || !isText(manifest.signature, HEX64)) return denied("INVALID_RELEASE_SIGNATURE");
      if (typeof verifySignature !== "function") return denied("SIGNATURE_VERIFIER_REQUIRED");
      try {
        if (verifySignature(rapidUpdateSigningBody(manifest), manifest.signature, manifest.issuerKeyId) !== true)
          return denied("MANIFEST_SIGNATURE_INVALID");
      } catch {
        return denied("MANIFEST_SIGNATURE_INVALID");
      }
      signatureStatus = "signed_verified";
    } else {
      if (manifest.channel !== "synthetic_qa" || allowUnsignedDev !== true)
        return denied("UNSIGNED_RELEASE_BLOCKED");
      if (manifest.issuerKeyId !== undefined) return denied("UNSIGNED_KEY_ID_NOT_ALLOWED");
    }
  }

  return Object.freeze({
    allowed: true, target: manifest.target, fromVersion: currentVersion,
    toVersion: manifest.version, artifactSha256: manifest.artifactSha256.toLowerCase(),
    gitCommitSha: manifest.gitCommitSha.toLowerCase(), signatureStatus,
    // Requires independent artifact, recovery, and installed-version evidence.
    preflightRequired: true, autoInstallAllowed: false,
  });
}
