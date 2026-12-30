import test from "node:test";
import assert from "node:assert/strict";
import { generateKeyPairSync, sign, createHash } from "node:crypto";
import { mkdtemp, writeFile, rm, realpath } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { compareSemver, rapidUpdateSigningBody, verifyRapidUpdateManifest } from "../../app/lib/rapidUpdateManifest.mjs";
import { createPinnedEd25519Verifier, verifyUpdatePreflight } from "../../ops/finai-rapidupdate-preflight.mjs";

const hash = data => createHash("sha256").update(data).digest("hex");
const commit = "b".repeat(40);
const qa = {
  schemaVersion: 2, channel: "synthetic_qa", target: "windows_full_offline",
  architecture: "win-x64", version: "0.1.18", minimumInstalledVersion: "0.1.16",
  artifactSha256: hash("candidate"), gitCommitSha: commit, recoveryPointRequired: true,
};
const expected = {
  currentVersion: "0.1.17", expectedTarget: "windows_full_offline", expectedArchitecture: "win-x64",
};
const policy = (manifest, extra = {}) => verifyRapidUpdateManifest({ ...expected, manifest, ...extra });

test("strict SemVer: numeric prereleases, release, metadata, unsafe numeric precision and malformed identifiers", () => {
  assert.equal(compareSemver("1.0.0-rc.2", "1.0.0-rc.10"), -1);
  assert.equal(compareSemver("1.0.0-1", "1.0.0-a"), -1);
  assert.equal(compareSemver("1.0.0-rc", "1.0.0-rc.1"), -1);
  assert.equal(compareSemver("1.0.0-rc.1", "1.0.0"), -1);
  assert.equal(compareSemver("1.0.0+build.1", "1.0.0+build.2"), 0);
  assert.equal(compareSemver("9007199254740992.0.0", "9007199254740993.0.0"), -1);
  for (const bad of ["1.0.0-01", "1.0.0-a..b", "1.0.0-.", " 1.0.0", "01.0.0", "1.0.0.0"])
    assert.throws(() => compareSemver(bad, "1.0.0"), /INVALID_SEMVER/);
});

test("manifest: compatible unsigned synthetic only; target, architecture, minimum and recovery enforced", () => {
  const dev = { allowUnsignedDev: true };
  const allowed = policy(qa, dev);
  assert.equal(allowed.signatureStatus, "unsigned_dev_only");
  assert.equal(allowed.autoInstallAllowed, false);
  assert.equal(policy(qa).reason, "UNSIGNED_RELEASE_BLOCKED");
  assert.equal(policy({ ...qa, channel: "release" }, dev).reason, "UNSIGNED_RELEASE_BLOCKED");
  assert.equal(policy({ ...qa, target: "windows_standard" }, dev).reason, "TARGET_MISMATCH");
  assert.equal(policy({ ...qa, architecture: "web" }, dev).reason, "ARCHITECTURE_MISMATCH");
  assert.equal(policy({ ...qa, minimumInstalledVersion: "0.2.0" }, dev).reason, "INVALID_MINIMUM_VERSION");
  assert.equal(policy({ ...qa, minimumInstalledVersion: "0.1.17-rc" }, { ...dev, currentVersion: "0.1.16" }).reason, "INSTALLED_VERSION_INCOMPATIBLE");
  assert.equal(policy({ ...qa, recoveryPointRequired: "true" }, dev).reason, "RECOVERY_POINT_REQUIRED");
  assert.equal(policy({ ...qa, version: "0.1.17+rebuild" }, dev).reason, "DOWNGRADE_OR_SAME_VERSION_REJECTED");
  assert.equal(policy({ ...qa, version: "0.1.16" }, dev).reason, "DOWNGRADE_OR_SAME_VERSION_REJECTED");
  const { schemaVersion, ...legacy } = qa;
  assert.equal(policy(legacy, dev).reason, "MANIFEST_SCHEMA_REQUIRED");
  assert.equal(verifyRapidUpdateManifest({ manifest: legacy, currentVersion: "0.1.17", allowUnsignedDev: true }).autoInstallAllowed, false);
});

test("release manifest: actual Ed25519 signature covers target, version, compatibility, commit and digest; unknown keys blocked", () => {
  const { publicKey, privateKey } = generateKeyPairSync("ed25519");
  const other = generateKeyPairSync("ed25519");
  const release = { ...qa, channel: "release", issuerKeyId: "synthetic-test-release-key" };
  release.signature = sign(null, Buffer.from(rapidUpdateSigningBody(release)), privateKey).toString("hex");
  const trust = createPinnedEd25519Verifier([[release.issuerKeyId, publicKey]]);
  assert.equal(policy(release, { verifySignature: trust }).signatureStatus, "signed_verified");
  for (const change of [{ artifactSha256: "a".repeat(64) }, { gitCommitSha: "a".repeat(40) }, { minimumInstalledVersion: "0.1.15" }, { version: "0.1.19" }, { issuerKeyId: "unknown" }])
    assert.equal(policy({ ...release, ...change }, { verifySignature: trust }).reason, "MANIFEST_SIGNATURE_INVALID");
  assert.equal(policy(release, { verifySignature: createPinnedEd25519Verifier([[release.issuerKeyId, other.publicKey]]) }).reason, "MANIFEST_SIGNATURE_INVALID");
  assert.equal(policy({ ...release, signature: "" }, { allowUnsignedDev: true }).reason, "INVALID_RELEASE_SIGNATURE");
  assert.equal(policy(release, { verifySignature() { throw new Error("failed"); } }).reason, "MANIFEST_SIGNATURE_INVALID");
  assert.equal(policy(release, { verifySignature: () => Promise.resolve(true) }).reason, "MANIFEST_SIGNATURE_INVALID");
});

test("isolated preflight hashes actual offline artifact and recovery file; tampering, missing evidence and wrong commit refused", async () => {
  const root = await mkdtemp(join(await realpath(tmpdir()), "finai-rup-test-"));
  try {
    const artifactPath = join(root, "candidate.exe");
    const recoveryPath = join(root, "recovery.finai");
    await writeFile(artifactPath, "candidate");
    await writeFile(recoveryPath, "synthetic-recovery");
    const args = { ...expected, manifest: qa, expectedCommit: commit, artifactPath, recoveryPath,
      expectedRecoveryHash: hash("synthetic-recovery"), allowUnsignedDev: true };
    const accepted = await verifyUpdatePreflight(args);
    assert.equal(accepted.allowed, true, accepted.reason);
    assert.equal(accepted.verifiedArtifact, true);
    assert.equal(accepted.verifiedRecoveryHash, true);
    assert.equal(accepted.autoInstallAllowed, false);
    assert.equal((await verifyUpdatePreflight({ ...args, allowUnsignedDev: false })).reason, "UNSIGNED_RELEASE_BLOCKED");
    assert.equal((await verifyUpdatePreflight({ ...args, expectedCommit: "c".repeat(40) })).reason, "COMMIT_MISMATCH");
    assert.equal((await verifyUpdatePreflight({ ...args, expectedRecoveryHash: "" })).reason, "RECOVERY_DIGEST_REQUIRED");
    await writeFile(artifactPath, "changed");
    assert.equal((await verifyUpdatePreflight(args)).reason, "ARTIFACT_SHA256_MISMATCH");
    await writeFile(artifactPath, "candidate");
    await writeFile(recoveryPath, "changed");
    assert.equal((await verifyUpdatePreflight(args)).reason, "RECOVERY_DIGEST_MISMATCH");
    await rm(recoveryPath);
    assert.equal((await verifyUpdatePreflight(args)).reason, "UNSAFE_OR_MISSING_ARTIFACT_OR_RECOVERY");
  } finally { await rm(root, { force: true, recursive: true }); }
});
