import assert from "node:assert/strict";
import test from "node:test";
import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import { createVerifiedHostContext, createTrustedLockRegistry } from "../../app/uvd/sp02/profiles.mjs";
import { createProfileManager } from "../../app/uvd/pm/profileManager.mjs";
import {
  createImplementationEngine,
  historyStorageKey,
  recoverPendingTransactions,
  runtimeConfigKey,
  sha256Hex,
  walStorageKey,
} from "../../app/uvd/im/implementationEngine.mjs";
import { getFinaiTrustedLocks } from "../../app/uvd/im/systemLocks.mjs";
import {
  DEFAULT_RUNTIME_PRESENTATION,
  loadActiveScreenPresentation,
} from "../../app/uvd/im/runtimeConfigAdapter.mjs";
import { createUniversalProjectRegistry } from "../../app/uvd/rc04/projectRegistry.mjs";
import {
  checkConfigVersionCompatibility,
  defineComponentContract,
  validateComponentPatch,
} from "../../app/uvd/rc04/adapterSdk.mjs";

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
    baseCommit: "5f8834de8a5cb80ee4681da8a0cb6b63b8a1a015",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
  });
  assert.equal(ok.ok, true);
  assert.equal(ok.digestAlgorithm, "SHA-256");
  assert.equal(ok.digest, await sha256Hex(ok.bundleJson));
});

test("SEC02 & SEC03: Full scope isolation and collision-free injective keys", () => {
  const keys = [
    runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a:b", userId: "u1", screenId: "s1", mode: "A" }),
    runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a%3Ab", userId: "u1", screenId: "s1", mode: "A" }),
    runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a.b", userId: "u1", screenId: "s1", mode: "A" }),
    runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a-b", userId: "u1", screenId: "s1", mode: "A" }),
    runtimeConfigKey({ projectId: "finai-ledger", target: "Windows", tenantId: "a.b", userId: "u1", screenId: "s1", mode: "A" }),
    runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "a.b", userId: "u2", screenId: "s1", mode: "A" }),
  ];
  assert.equal(new Set(keys).size, 6);
  assert.notEqual(
    historyStorageKey({ projectId: "finai-ledger", target: "WEB", tenantId: "t1", userId: "u1", screenId: "s1", mode: "A" }),
    historyStorageKey({ projectId: "finai-ledger", target: "WEB", tenantId: "t1", userId: "u2", screenId: "s1", mode: "A" })
  );
});

test("SEC04 & Conversion: Ownership verified and A->B requires uvd.publish + provenance", async () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const userA = makeUserHost("company-1", "user-a");
  const userB = makeUserHost("company-1", "user-b");
  const admin = makeAdminHost("company-1", "admin-1");

  const profileA = pm.createProfile({ hostContext: userA, name: "Privatni A", layout: createDefaultWorkspace(), layer: "user" }).profile;

  // Cross-user activation rejected
  assert.equal(
    im.applyPersonalImplementation({ hostContext: userB, screenId: "finai.screen.issued_invoices", profile: profileA }).reason,
    "USER_ISOLATION_VIOLATION"
  );

  // Regular user cannot convert into system mode B (missing uvd.publish)
  assert.throws(() => im.convertProfileMode({ hostContext: userA, profile: profileA, targetMode: "B" }));

  // Admin converting a system-owned profile succeeds with provenance and zero extra permissions
  const sysSrc = pm.createProfile({ hostContext: admin, name: "Sys src", layout: createDefaultWorkspace(), layer: "system" }).profile;
  const conv = im.convertProfileMode({ hostContext: admin, profile: sysSrc, targetMode: "B" });
  assert.equal(conv.ok, true);
  assert.equal(conv.grantsAdditionalPermissions, false);
  assert.equal(conv.provenance.sourceProfileId, sysSrc.id);
  assert.equal(conv.provenance.convertedBy, "admin-1");
});

test("SEC05: System locks preserve ACTUAL Mode B system values (not generic defaults)", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const locks = getFinaiTrustedLocks("finai.screen.issued_invoices", [
    {
      nodeId: "issued.toolbar",
      sourceLayer: "system",
      lockedProperties: ["accent"],
      lockedValues: { accent: "blue" },
      reason: "Corporate accent lock",
    },
  ]);

  const imUnrestricted = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const user = makeUserHost();

  // Admin publishes Mode B system config with accent = "teal"
  const sysProfile = pm.createProfile({
    hostContext: admin,
    name: "Sys Teal",
    layout: createDefaultWorkspace(),
    layer: "system",
    extras: { presentation: { density: "comfortable", accent: "teal", showFlowBar: true } },
  }).profile;
  imUnrestricted.applySystemImplementation({ hostContext: admin, screenId: "finai.screen.issued_invoices", profile: sysProfile });

  // User tries to override accent = "danger" and showFlowBar = false
  const userProfile = pm.createProfile({
    hostContext: user,
    name: "User Override",
    layout: createDefaultWorkspace(),
    layer: "user",
    extras: { presentation: { density: "compact", accent: "danger", showFlowBar: false } },
  }).profile;
  imUnrestricted.applyPersonalImplementation({ hostContext: user, screenId: "finai.screen.issued_invoices", profile: userProfile });

  // Loading with authoritative system locks preserves ACTUAL Mode B value ("teal") and showFlowBar=true,
  // while still letting unlocked "density" become "compact" from Mode A!
  const resolved = loadActiveScreenPresentation({
    storage,
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: user.tenantId,
    userId: user.userId,
    screenId: "finai.screen.issued_invoices",
    trustedLocks: locks,
  });
  assert.equal(resolved.accent, "teal");
  assert.equal(resolved.showFlowBar, true);
  assert.equal(resolved.density, "compact");

  // Wildcard lock still falls back safely when Mode B is absent
  const wildcardLock = createTrustedLockRegistry([
    { nodeId: "root-grid", sourceLayer: "system", lockedProperties: ["*"], reason: "Hard lock" },
  ]);
  const emptyStorage = createMemoryStorage();
  imUnrestricted.applyPersonalImplementation({ hostContext: user, screenId: "finai.screen.issued_invoices", profile: userProfile });
  assert.deepEqual(
    loadActiveScreenPresentation({
      storage: emptyStorage,
      tenantId: user.tenantId,
      userId: user.userId,
      screenId: "finai.screen.issued_invoices",
      trustedLocks: wildcardLock,
    }),
    DEFAULT_RUNTIME_PRESENTATION
  );
});

test("SEC06 & WAL: Rollback OCC + crash-safe WAL recovery after simulated abrupt termination", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const sysProfile = pm.createProfile({ hostContext: admin, name: "Sys v1", layout: createDefaultWorkspace(), layer: "system" }).profile;

  const act1 = im.applySystemImplementation({ hostContext: admin, screenId: "finai.screen.issued_invoices", profile: sysProfile });
  assert.equal(act1.ok, true);
  assert.equal(act1.revision, 1);

  // Simulate abrupt crash leaving a dirty WAL journal and corrupted runtime value
  const scope = { projectId: "finai-ledger", target: "WEB", tenantId: admin.tenantId, userId: null, screenId: "finai.screen.issued_invoices", mode: "B" };
  const rtKey = runtimeConfigKey(scope);
  storage.setItem(walStorageKey(scope), JSON.stringify({
    id: "wal-crash-test",
    backups: { [rtKey]: null },
  }));
  storage.setItem(rtKey, "{CORRUPTED_PARTIAL_WRITE");

  const recovered = recoverPendingTransactions({ storage, scope });
  assert.equal(recovered.recovered, true);
  assert.equal(storage.getItem(rtKey), null);
  assert.equal(storage.getItem(walStorageKey(scope)), null);

  // Rollback revision conflict rejected
  assert.equal(
    im.rollbackImplementation({
      hostContext: admin,
      projectId: "finai-ledger",
      target: "WEB",
      screenId: "finai.screen.issued_invoices",
      mode: "B",
      implementationId: "impl-1",
      expectedRevision: 99,
    }).reason,
    "REVISION_CONFLICT"
  );
});

test("SEC07 & SEC08: Mandatory baseCommit check when writeTokenPresent=true and exact config allowlist", async () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const admin = makeAdminHost();
  const profile = pm.getActiveProfile({ hostContext: admin });
  const imOffline = createImplementationEngine({ storage, registries });

  // Source code file rejected
  const badPath = await imOffline.prepareDevelopmentImplementation({
    hostContext: admin,
    baseCommit: "5f8834de8a5cb80ee4681da8a0cb6b63b8a1a015",
    targetPath: "app/issued/IssuedInvoicesWorkspace.jsx",
    profile,
  });
  assert.equal(badPath.reason, "DISALLOWED_TARGET_PATH");

  // writeTokenPresent=true automatically requires baseCommit verification (fail closed!)
  const liveNoVerifier = await imOffline.prepareDevelopmentImplementation({
    hostContext: admin,
    baseCommit: "5f8834de8a5cb80ee4681da8a0cb6b63b8a1a015",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
    writeTokenPresent: true,
  });
  assert.equal(liveNoVerifier.ok, false);
  assert.equal(liveNoVerifier.reason, "BASE_COMMIT_VERIFIER_UNAVAILABLE");

  // Compatibility rejects unmapped component slots and incompatible platform
  const badLayout = createDefaultWorkspace();
  badLayout.root.children[0].slotId = "issued.does_not_exist";
  const compatBad = imOffline.checkCompatibility({
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.screen.issued_invoices",
    profilePayload: { layout: badLayout },
  });
  assert.equal(compatBad.compatible, false);
  assert.ok(compatBad.unmappedComponents.includes("issued.does_not_exist"));
});

test("RC04 prep: Universal project registry, Adapter SDK contracts, and version checks", () => {
  const registry = createUniversalProjectRegistry();
  assert.equal(registry.isPlatformSupported("finai-ledger", "Windows"), true);
  assert.equal(registry.isPlatformSupported("synthetic-erp-win", "WEB"), false);
  assert.match(registry.buildIsolatedProfileKey("synthetic-crm-demo", "WEB", "c1", "u1"), /^uvd:rc04:/);
  assert.throws(() => createUniversalProjectRegistry([{ id: "real-other", synthetic: false, platforms: ["WEB"] }]));

  const contract = defineComponentContract({
    id: "win.toolbar.secureOrders",
    platform: "Windows",
    controlType: "Button",
    allowedProps: ["backColor", "fontSize"],
    lockedProps: ["visible", "enabled"],
    eventsPreserved: true,
  });
  assert.equal(validateComponentPatch(contract, { visible: false }).valid, false);
  assert.equal(validateComponentPatch(contract, { fontSize: 12 }).valid, true);
  assert.equal(checkConfigVersionCompatibility("4.1.0").compatible, true);
  assert.equal(checkConfigVersionCompatibility("3.0.0").compatible, false);
});
