// FinAI SP09 (P19) — RapidUpdate Signed Manifest & Rollback Safety Verifier.
// Enforces strict SemVer upgrade ordering (no silent downgrade), SHA-256 checksum format,
// explicit recovery point, and clear unsigned-dev-only flagging (never auto-promotes).

const SEMVER_RE = /^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-([0-9A-Za-z.-]+))?$/;
const SUPPORTED_TARGETS = new Set(["web", "windows_standard", "windows_full_offline", "mobile_pwa", "uvd_standard", "uvd_full_offline"]);

function parseSemver(v) {
  const m = SEMVER_RE.exec(String(v || "").trim());
  if (!m) return null;
  return { major: Number(m[1]), minor: Number(m[2]), patch: Number(m[3]), pre: m[4] ?? null };
}

export function compareSemver(a, b) {
  const pa = parseSemver(a);
  const pb = parseSemver(b);
  if (!pa || !pb) throw new Error("INVALID_SEMVER");
  if (pa.major !== pb.major) return pa.major < pb.major ? -1 : 1;
  if (pa.minor !== pb.minor) return pa.minor < pb.minor ? -1 : 1;
  if (pa.patch !== pb.patch) return pa.patch < pb.patch ? -1 : 1;
  if (pa.pre === pb.pre) return 0;
  if (pa.pre === null) return 1;
  if (pb.pre === null) return -1;
  return pa.pre < pb.pre ? -1 : 1;
}

export function verifyRapidUpdateManifest({
  manifest,
  currentVersion,
  allowUnsignedDev = false,
  verifySignature = null,
}) {
  if (!manifest || typeof manifest !== "object") {
    return { allowed: false, reason: "INVALID_MANIFEST" };
  }
  if (!SUPPORTED_TARGETS.has(manifest.target)) {
    return { allowed: false, reason: "UNSUPPORTED_TARGET" };
  }
  if (!parseSemver(manifest.version) || !parseSemver(currentVersion)) {
    return { allowed: false, reason: "INVALID_SEMVER" };
  }
  if (compareSemver(manifest.version, currentVersion) <= 0) {
    return { allowed: false, reason: "DOWNGRADE_OR_SAME_VERSION_REJECTED" };
  }
  if (typeof manifest.artifactSha256 !== "string" || !/^[a-f0-9]{64}$/i.test(manifest.artifactSha256)) {
    return { allowed: false, reason: "INVALID_ARTIFACT_SHA256" };
  }
  if (typeof manifest.gitCommitSha !== "string" || !/^[a-f0-9]{40}$/i.test(manifest.gitCommitSha)) {
    return { allowed: false, reason: "INVALID_GIT_COMMIT_SHA" };
  }
  if (!manifest.recoveryPointRequired) {
    return { allowed: false, reason: "RECOVERY_POINT_REQUIRED" };
  }

  let signatureStatus = "unsigned";
  if (typeof manifest.signature === "string" && manifest.signature.trim()) {
    if (typeof verifySignature !== "function") {
      return { allowed: false, reason: "SIGNATURE_VERIFIER_REQUIRED" };
    }
    const body = JSON.stringify([
      manifest.target,
      manifest.version,
      manifest.artifactSha256.toLowerCase(),
      manifest.gitCommitSha.toLowerCase(),
    ]);
    const ok = verifySignature(body, manifest.signature) === true;
    if (!ok) return { allowed: false, reason: "MANIFEST_SIGNATURE_INVALID" };
    signatureStatus = "signed_verified";
  } else if (!allowUnsignedDev) {
    return { allowed: false, reason: "UNSIGNED_RELEASE_BLOCKED" };
  } else {
    signatureStatus = "unsigned_dev_only";
  }

  return Object.freeze({
    allowed: true,
    target: manifest.target,
    fromVersion: currentVersion,
    toVersion: manifest.version,
    artifactSha256: manifest.artifactSha256.toLowerCase(),
    gitCommitSha: manifest.gitCommitSha.toLowerCase(),
    signatureStatus,
    autoInstallAllowed: false,
  });
}
