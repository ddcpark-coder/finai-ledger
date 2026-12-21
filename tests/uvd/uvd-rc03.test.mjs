import assert from "node:assert/strict";
import test from "node:test";
import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import { createVerifiedHostContext, createTrustedLockRegistry } from "../../app/uvd/sp02/profiles.mjs";
import { createProfileManager } from "../../app/uvd/pm/profileManager.mjs";
import {
  createImplementationEngine,
  historyStorageKey,
  runtimeConfigKey,
  sha256Hex,
} from "../../app/uvd/im/implementationEngine.mjs";
import {
  DEFAULT_RUNTIME_PRESENTATION,
  loadActiveScreenPresentation,
} from "../../app/uvd/im/runtimeConfigAdapter.mjs";

function createMemoryStorage({ failOnKeySubstring = null } = {}) {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => {
      if (failOnKeySubstring && String(k).includes(failOnKeySubstring)) {
        throw new Error("SIMULATED_STORAGE_FAILURE");
      }
      map.set(k, String(v));
    },
    removeItem: (k) => map.delete(k),
    _dump: () => new Map(map),
  };
}

function makeAdminHost(tenantId = "demo-company-1", userId = "admin-1") {
  return createVerifiedHostContext({
    tenantId,
    userId,
    role: "admin",
    permissions: ["uvd.read", "uvd.customize", "uvd.publish", "uvd.rollback", "uvd.audit.read"],
  });
}

function makeUserHost(tenantId = "demo-company-1", userId = "user-1") {
  return createVerifiedHostContext({
    tenantId,
    userId,
    role: "user",
    permissions: ["uvd.read", "uvd.customize"],
  });
}

test("SEC01: Mode C uses real cryptographic SHA-256 over UTF-8 bytes", async () => {
  const known = await sha256Hex("FinAI-čžš");
  assert.equal(known.length, 64);
  assert.match(known, /^[0-9a-f]{64}$/);
  // Verify exact NIST/OpenSSL SHA-256 digest of empty string
  assert.equal(
    await sha256Hex(""),
    "e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"
  );

  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const profile = pm.getActiveProfile({ hostContext: admin });

  const ok = await im.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
  });
  assert.equal(ok.ok, true);
  assert.equal(ok.digestAlgorithm, "SHA-256");
  assert.equal(ok.digest, await sha256Hex(ok.bundleJson));
});

test("SEC02 & SEC03: Full scope isolation and collision-free injective keys", () => {
  const k1 = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a:b", userId: "u1", screenId: "s1", mode: "A" });
  const k2 = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a%3Ab", userId: "u1", screenId: "s1", mode: "A" });
  const k3 = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a.b", userId: "u1", screenId: "s1", mode: "A" });
  const k4 = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a-b", userId: "u1", screenId: "s1", mode: "A" });
  const kWin = runtimeConfigKey({ projectId: "finai-ledger", target: "Windows", tenantId: "a.b", userId: "u1", screenId: "s1", mode: "A" });
  const kU2 = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a.b", userId: "u2", screenId: "s1", mode: "A" });

  assert.equal(new Set([k1, k2, k3, k4, kWin, kU2]).size, 6);
  assert.notEqual(
    historyStorageKey({ projectId: "finai-ledger", target: "WEB", tenantId: "t1", userId: "u1", screenId: "s1", mode: "A" }),
    historyStorageKey({ projectId: "finai-ledger", target: "WEB", tenantId: "t1", userId: "u2", screenId: "s1", mode: "A" })
  );
  assert.throws(() => runtimeConfigKey({ projectId: "", target: "WEB", tenantId: "t1", userId: "u1", screenId: "s1" }));
});

test("SEC04: Profile ownership verified across activation, conversion, and Mode C", async () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const userA = makeUserHost("company-1", "user-a");
  const userB = makeUserHost("company-1", "user-b");
  const otherTenant = makeAdminHost("company-2", "admin-2");

  const profileA = pm.createProfile({ hostContext: userA, name: "Privatni A", layout: createDefaultWorkspace(), layer: "user" }).profile;

  // Cross-user activation rejected
  const crossUser = im.applyPersonalImplementation({ hostContext: userB, screenId: "finai.screen.issued_invoices", profile: profileA });
  assert.equal(crossUser.ok, false);
  assert.equal(crossUser.reason, "USER_ISOLATION_VIOLATION");

  // Cross-tenant conversion rejected
  const crossTenantConv = im.convertProfileMode({ hostContext: otherTenant, profile: profileA, targetMode: "B" });
  assert.equal(crossTenantConv.ok, false);
  assert.equal(crossTenantConv.reason, "TENANT_ISOLATION_VIOLATION");

  // Cross-tenant Mode C rejected
  const crossTenantC = await im.prepareDevelopmentImplementation({
    hostContext: otherTenant,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile: profileA,
  });
  assert.equal(crossTenantC.ok, false);
  assert.equal(crossTenantC.reason, "TENANT_ISOLATION_VIOLATION");
});

test("SEC05: Trusted system locks enforced on activation, conversion, AND loading", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const trustedLocks = createTrustedLockRegistry([
    { nodeId: "root-grid", sourceLayer: "system", lockedProperties: ["*"], reason: "Global lock" },
  ]);

  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries, trustedLocks });
  const imNoLock = createImplementationEngine({ storage, registries });
  const user = makeUserHost();
  const userProfile = pm.createProfile({
    hostContext: user,
    name: "User locked test",
    layout: createDefaultWorkspace(),
    layer: "user",
    extras: { presentation: { density: "compact", showFlowBar: false, accent: "teal" } },
  }).profile;

  // Activation blocked by system lock
  assert.equal(im.applyPersonalImplementation({ hostContext: user, screenId: "finai.screen.issued_invoices", profile: userProfile }).reason, "TRUSTED_LOCK_VIOLATION");
  // Conversion blocked by system lock
  assert.equal(im.convertProfileMode({ hostContext: user, profile: userProfile, targetMode: "B" }).reason, "TRUSTED_LOCK_VIOLATION");

  // Even if someone bypassed write and saved a personal config, loading with trustedLocks enforces safe default
  imNoLock.applyPersonalImplementation({ hostContext: user, screenId: "finai.screen.issued_invoices", profile: userProfile });
  const loadedLocked = loadActiveScreenPresentation({
    storage,
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: user.tenantId,
    userId: user.userId,
    screenId: "finai.screen.issued_invoices",
    trustedLocks,
  });
  assert.deepEqual(loadedLocked, DEFAULT_RUNTIME_PRESENTATION);
});

test("SEC06: Rollback enforces revision check, Mode B publish permission, and snapshot validation", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const rollbackOnly = createVerifiedHostContext({
    tenantId: "demo-company-1",
    userId: "rb-user",
    role: "operator",
    permissions: ["uvd.read", "uvd.rollback"],
  });

  const sysProfile = pm.createProfile({ hostContext: admin, name: "Sys v1", layout: createDefaultWorkspace(), layer: "system" }).profile;
  const act1 = im.applySystemImplementation({ hostContext: admin, screenId: "finai.screen.issued_invoices", profile: sysProfile });
  assert.equal(act1.ok, true);
  assert.equal(act1.revision, 1);

  // Mode B rollback without uvd.publish throws PERMISSION_DENIED
  assert.throws(() =>
    im.rollbackImplementation({
      hostContext: rollbackOnly,
      projectId: "finai-ledger",
      target: "WEB",
      screenId: "finai.screen.issued_invoices",
      mode: "B",
      implementationId: "impl-1",
      expectedRevision: 1,
    })
  );

  // Missing or stale expectedRevision rejected
  const stale = im.rollbackImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.screen.issued_invoices",
    mode: "B",
    implementationId: "impl-1",
    expectedRevision: 99,
  });
  assert.equal(stale.ok, false);
  assert.equal(stale.reason, "REVISION_CONFLICT");

  // Valid revision rollback succeeds
  const ok = im.rollbackImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.screen.issued_invoices",
    mode: "B",
    implementationId: "impl-1",
    expectedRevision: 1,
  });
  assert.equal(ok.ok, true);
  assert.equal(ok.revision, 2);
});

test("SEC07 & SEC08: Mode C verifies baseCommit and restricts writes to exact registered config files", async () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const admin = makeAdminHost();
  const profile = pm.getActiveProfile({ hostContext: admin });

  // Broad source file rejected even inside repo
  const imOffline = createImplementationEngine({ storage, registries });
  const codeFile = await imOffline.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/issued/IssuedInvoicesWorkspace.jsx",
    profile,
  });
  assert.equal(codeFile.ok, false);
  assert.equal(codeFile.reason, "DISALLOWED_TARGET_PATH");

  // Requiring live baseCommit check without verifier fails closed
  const noVerifier = await imOffline.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
    requireVerifiedBaseCommit: true,
  });
  assert.equal(noVerifier.ok, false);
  assert.equal(noVerifier.reason, "BASE_COMMIT_VERIFIER_UNAVAILABLE");

  // Verifier rejecting non-existent or foreign commit blocks Mode C
  const imBadCommit = createImplementationEngine({
    storage,
    registries,
    verifyBaseCommit: async () => ({ exists: false, belongsToRepo: false }),
  });
  const badCommit = await imBadCommit.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
  });
  assert.equal(badCommit.ok, false);
  assert.equal(badCommit.reason, "BASE_COMMIT_NOT_VERIFIED");

  // Verifier confirming commit succeeds and marks baseCommitVerification === "verified"
  const imVerified = createImplementationEngine({
    storage,
    registries,
    verifyBaseCommit: async ({ repo, baseCommit }) => ({
      exists: repo === "ddcpark-coder/finai-ledger" && baseCommit.startsWith("2616834"),
      belongsToRepo: true,
    }),
  });
  const verified = await imVerified.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
  });
  assert.equal(verified.ok, true);
  assert.equal(verified.baseCommitVerification, "verified");
  assert.equal(verified.githubWriteStatus, "blocked_no_scoped_token");
});

test("Transaction rollback on storage failure and strict incompatible platform rejection", () => {
  const storage = createMemoryStorage({ failOnKeySubstring: "history:v2" });
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage: createMemoryStorage(), registries });
  const im = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const profile = pm.getActiveProfile({ hostContext: admin });

  // Writing runtime succeeds initially, then history throws -> transaction must restore runtime key to empty
  assert.throws(() =>
    im.applyPersonalImplementation({
      hostContext: admin,
      projectId: "finai-ledger",
      screenId: "finai.screen.issued_invoices",
      profile,
      target: "WEB",
    })
  );
  const key = runtimeConfigKey({
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: admin.tenantId,
    userId: admin.userId,
    screenId: "finai.screen.issued_invoices",
    mode: "A",
  });
  assert.equal(storage.getItem(key), null);

  // Incompatible platform is rejected strictly (not just warned)
  const compatWinOnWeb = im.checkCompatibility({
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.windows.main_window",
    profilePayload: profile.payload,
  });
  assert.equal(compatWinOnWeb.compatible, false);
  assert.ok(compatWinOnWeb.errors.some((e) => e.includes("INCOMPATIBLE_TARGET_PLATFORM")));
});
