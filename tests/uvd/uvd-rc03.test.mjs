import assert from "node:assert/strict";
import test from "node:test";
import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import { createVerifiedHostContext, createTrustedLockRegistry } from "../../app/uvd/sp02/profiles.mjs";
import { createProfileManager } from "../../app/uvd/pm/profileManager.mjs";
import { createImplementationEngine } from "../../app/uvd/im/implementationEngine.mjs";
import {
  DEFAULT_RUNTIME_PRESENTATION,
  loadActiveScreenPresentation,
} from "../../app/uvd/im/runtimeConfigAdapter.mjs";

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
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

test("Mode A personal activation persists and overrides Mode B presentation-only fields", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const host = makeAdminHost();

  const layout = createDefaultWorkspace();
  layout.density = "compact";
  const created = pm.createProfile({
    hostContext: host,
    name: "Osebni A",
    layout,
    extras: { presentation: { density: "compact", showFlowBar: false, accent: "teal" } },
  });
  assert.equal(created.ok, true);

  const res = im.applyPersonalImplementation({
    hostContext: host,
    screenId: "finai.screen.issued_invoices",
    profile: created.profile,
    target: "WEB",
  });
  assert.equal(res.ok, true);
  assert.equal(res.mode, "A");

  const active = loadActiveScreenPresentation({
    storage,
    tenantId: "demo-company-1",
    screenId: "finai.screen.issued_invoices",
  });
  assert.equal(active.mode, "A");
  assert.equal(active.density, "compact");
  assert.equal(active.showFlowBar, false);
  assert.equal(active.accent, "teal");
  assert.equal(active.profileName, "Osebni A");

  // SafeMode must always return clean default presentation
  const safe = loadActiveScreenPresentation({
    storage,
    tenantId: "demo-company-1",
    screenId: "finai.screen.issued_invoices",
    safeMode: true,
  });
  assert.deepEqual(safe, DEFAULT_RUNTIME_PRESENTATION);
});

test("Mode B enforces uvd.publish permission and trusted system locks", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const trustedLocks = createTrustedLockRegistry([
    {
      nodeId: "root-grid",
      sourceLayer: "system",
      lockedProperties: ["*"],
      reason: "Zaklep sistemske predloge",
    },
  ]);

  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries, trustedLocks });
  const admin = makeAdminHost();
  const regularUser = makeUserHost();

  const userProfile = pm.createProfile({
    hostContext: regularUser,
    name: "Uporabniški poskus",
    layout: createDefaultWorkspace(),
    layer: "user",
  });
  assert.equal(userProfile.ok, true);

  // Regular user lacks uvd.publish -> must throw
  assert.throws(() =>
    im.applySystemImplementation({
      hostContext: regularUser,
      screenId: "finai.screen.issued_invoices",
      profile: userProfile.profile,
    })
  );

  // Admin cannot publish a user-layer profile when system wildcard lock applies
  const blockedByLock = im.applySystemImplementation({
    hostContext: admin,
    screenId: "finai.screen.issued_invoices",
    profile: userProfile.profile,
  });
  assert.equal(blockedByLock.ok, false);
  assert.equal(blockedByLock.reason, "TRUSTED_LOCK_VIOLATION");

  // System-layer profile succeeds for admin
  const sysProfile = pm.createProfile({
    hostContext: admin,
    name: "Sistemski profil B",
    layout: createDefaultWorkspace(),
    layer: "system",
  });
  const ok = im.applySystemImplementation({
    hostContext: admin,
    screenId: "finai.screen.issued_invoices",
    profile: sysProfile.profile,
  });
  assert.equal(ok.ok, true);
  assert.equal(ok.mode, "B");
});

test("Mode C enforces repository/path allowlist and never fakes remote GitHub writes", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const admin = makeAdminHost();
  const profile = pm.getActiveProfile({ hostContext: admin });

  // Unregistered repo rejected
  const badRepo = im.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "other-project",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/x.uvdprofile",
    profile,
  });
  assert.equal(badRepo.ok, false);
  assert.equal(badRepo.reason, "UNREGISTERED_REPOSITORY");

  // Path traversal rejected
  const badPath = im.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/../../secrets.json",
    profile,
  });
  assert.equal(badPath.ok, false);
  assert.equal(badPath.reason, "DISALLOWED_TARGET_PATH");

  // Valid allowlisted request without token explicitly reports blocked_no_scoped_token
  const ok = im.prepareDevelopmentImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    baseCommit: "2616834ba1f0b2e189d3c13803d5f657464c5a3a",
    targetPath: "app/uvd/releases/issued-invoices.uvdprofile",
    profile,
    writeTokenPresent: false,
  });
  assert.equal(ok.ok, true);
  assert.equal(ok.autoProductionDeploy, false);
  assert.equal(ok.githubWriteStatus, "blocked_no_scoped_token");
  assert.match(ok.suggestedBranch, /^uvd-impl\/[0-9a-f]{8}$/);
  assert.equal(typeof ok.digest, "string");
});

test("Profile conversion A <-> B <-> C preserves LayoutNode and grants no extra permissions", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const user = makeUserHost();
  const profile = pm.getActiveProfile({ hostContext: user });

  for (const targetMode of ["B", "C", "A"]) {
    const conv = im.convertProfileMode({ hostContext: user, profile, targetMode });
    assert.equal(conv.ok, true);
    assert.equal(conv.grantsAdditionalPermissions, false);
    assert.equal(conv.convertedProfile.payload.layout.root.cols, profile.payload.layout.root.cols);
    assert.equal(conv.convertedProfile.inheritedFrom, `converted:${profile.id}`);
  }
});

test("Rollback restores previous snapshot and tenant isolation is preserved", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries });
  const hostA = makeAdminHost("company-a", "user-a");
  const hostB = makeAdminHost("company-b", "user-b");

  const p1 = pm.createProfile({ hostContext: hostA, name: "Prvi", layout: createDefaultWorkspace() }).profile;
  const p2Layout = createDefaultWorkspace();
  p2Layout.density = "compact";
  const p2 = pm.createProfile({ hostContext: hostA, name: "Drugi", layout: p2Layout }).profile;

  im.applyPersonalImplementation({ hostContext: hostA, screenId: "finai.screen.issued_invoices", profile: p1 });
  const second = im.applyPersonalImplementation({ hostContext: hostA, screenId: "finai.screen.issued_invoices", profile: p2 });
  assert.equal(second.ok, true);

  // Tenant B sees default, not Tenant A's runtime config
  const tenantB = loadActiveScreenPresentation({
    storage,
    tenantId: "company-b",
    screenId: "finai.screen.issued_invoices",
  });
  assert.equal(tenantB.mode, "default");

  // Rollback second implementation in Tenant A
  const history = im.listHistory({ hostContext: hostA });
  assert.equal(history.length, 2);
  const rb = im.rollbackImplementation({ hostContext: hostA, implementationId: history[1].id });
  assert.equal(rb.ok, true);
  assert.equal(rb.restoredPrevious, true);

  const restored = loadActiveScreenPresentation({
    storage,
    tenantId: "company-a",
    screenId: "finai.screen.issued_invoices",
  });
  assert.equal(restored.profileName, "Prvi");
});
