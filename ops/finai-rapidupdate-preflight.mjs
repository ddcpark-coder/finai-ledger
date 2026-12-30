// FinAI P19 offline artifact preflight — NO installation, host access or network.
// The CLI is intentionally confined to the existing isolated synthetic Windows CI.
// No calls to exec/spawn, no production key material or automatic upgrade.
import { createHash, createPublicKey, verify } from "node:crypto";
import { createReadStream } from "node:fs";
import { lstat, readFile, realpath } from "node:fs/promises";
import { resolve, join } from "node:path";
import { pathToFileURL } from "node:url";
import { verifyRapidUpdateManifest } from "../app/lib/rapidUpdateManifest.mjs";

const SHA = /^[a-f0-9]{64}$/i;

export function createPinnedEd25519Verifier(trustedPublicKeys) {
  const keys = new Map();
  for (const [id, publicKey] of trustedPublicKeys) {
    const key = publicKey?.type === "public" ? publicKey : createPublicKey(publicKey);
    if (key.asymmetricKeyType !== "ed25519") throw new Error("INVALID_TRUSTED_KEY");
    keys.set(id, key);
  }
  return (body, signature, id) => {
    const key = keys.get(id);
    return !!key && verify(null, Buffer.from(body, "utf8"), key, Buffer.from(signature, "hex"));
  };
}

async function assertRegularFile(path) {
  const absolute = resolve(path);
  const stat = await lstat(absolute);
  const actual = await realpath(absolute);
  const normalized = value => process.platform === "win32" ? value.toLowerCase() : value;
  if (!stat.isFile() || stat.isSymbolicLink() || !stat.size || normalized(actual) !== normalized(absolute))
    throw new Error("UNSAFE_OR_EMPTY_FILE");
  return absolute;
}

export async function hashRegularFile(path) {
  const file = await assertRegularFile(path);
  const hash = createHash("sha256");
  for await (const chunk of createReadStream(file)) hash.update(chunk);
  return hash.digest("hex");
}

export async function verifyUpdatePreflight({
  manifest, currentVersion, expectedTarget, expectedArchitecture, expectedCommit,
  artifactPath, recoveryPath, expectedRecoveryHash, trustedPublicKeys = [],
  allowUnsignedDev = false,
}) {
  // Snapshot before awaits so validation cannot race caller mutation.
  let checkedManifest;
  try { checkedManifest = structuredClone(manifest); }
  catch { return { allowed: false, reason: "INVALID_MANIFEST" }; }
  const decision = verifyRapidUpdateManifest({
    manifest: checkedManifest, currentVersion, expectedTarget, expectedArchitecture,
    allowUnsignedDev, verifySignature: createPinnedEd25519Verifier(trustedPublicKeys),
  });
  if (!decision.allowed) return decision;
  if (typeof expectedCommit !== "string" || decision.gitCommitSha !== expectedCommit.toLowerCase())
    return { allowed: false, reason: "COMMIT_MISMATCH" };
  if (typeof expectedRecoveryHash !== "string" || !SHA.test(expectedRecoveryHash))
    return { allowed: false, reason: "RECOVERY_DIGEST_REQUIRED" };
  try {
    if (decision.artifactSha256 !== await hashRegularFile(artifactPath))
      return { allowed: false, reason: "ARTIFACT_SHA256_MISMATCH" };
    if (resolve(artifactPath) === resolve(recoveryPath)
      || expectedRecoveryHash.toLowerCase() !== await hashRegularFile(recoveryPath))
      return { allowed: false, reason: "RECOVERY_DIGEST_MISMATCH" };
  } catch {
    return { allowed: false, reason: "UNSAFE_OR_MISSING_ARTIFACT_OR_RECOVERY" };
  }
  return Object.freeze({ ...decision, verifiedArtifact: true, verifiedRecoveryHash: true,
    // File checks are not a successful restoration, an atomic upgrade, or an install grant.
    autoInstallAllowed: false });
}

async function main() {
  const [version, currentVersion, edition = "full"] = process.argv.slice(2);
  if (![4, 5].includes(process.argv.length) || !["full", "standard"].includes(edition) || process.platform !== "win32" || process.env.CI !== "true"
    || process.env.GITHUB_ACTIONS !== "true" || process.env.GITHUB_REPOSITORY !== "ddcpark-coder/finai-ledger"
    || !process.env.RUNNER_TEMP || !process.env.GITHUB_WORKSPACE)
    throw new Error("ISOLATED_SYNTHETIC_GITHUB_WINDOWS_QA_REQUIRED");
  const dir = join(process.env.GITHUB_WORKSPACE, "dist", "installer");
  const root = join(process.env.RUNNER_TEMP, "finai-synthetic-installer-upgrade-v1");
  const standard = edition === "standard";
  const manifestName = standard ? "rapidupdate-standard-manifest.json" : "rapidupdate-manifest.json";
  const artifactName = standard ? "e-integrator-desktop-standard-setup-win-x64-unsigned.exe"
    : "e-integrator-desktop-offline-setup-win-x64-unsigned.exe";
  const manifest = JSON.parse(await readFile(await assertRegularFile(join(dir, manifestName)), "utf8"));
  const expected = (await readFile(await assertRegularFile(join(root, "expected.txt")), "ascii")).trim().split(/\r?\n/);
  if (expected.length !== 5 || manifest.version !== version) throw new Error("INVALID_QA_EVIDENCE_OR_VERSION");
  const result = await verifyUpdatePreflight({
    manifest, currentVersion, expectedTarget: standard ? "windows_standard" : "windows_full_offline", expectedArchitecture: "win-x64",
    expectedCommit: process.env.GITHUB_SHA, artifactPath: join(dir, artifactName),
    recoveryPath: join(root, "recovery.finai"), expectedRecoveryHash: expected[3], allowUnsignedDev: true,
  });
  if (!result.allowed || result.signatureStatus !== "unsigned_dev_only")
    throw new Error(result.reason ?? "UNEXPECTED_QA_SIGNATURE");
  console.log("FINAI_RAPIDUPDATE_UNSIGNED_DEV_PREFLIGHT=PASS");
}

if (process.argv[1] && import.meta.url === pathToFileURL(resolve(process.argv[1])).href) {
  main().catch(error => { console.error("FINAI_RAPIDUPDATE_PREFLIGHT=FAIL", error.message); process.exitCode = 1; });
}
