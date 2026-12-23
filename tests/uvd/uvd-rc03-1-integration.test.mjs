import assert from "node:assert/strict";
import test from "node:test";
import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import { createVerifiedHostContext } from "../../app/uvd/sp02/profiles.mjs";
import { createProfileManager } from "../../app/uvd/pm/profileManager.mjs";
import { createImplementationEngine } from "../../app/uvd/im/implementationEngine.mjs";
import { getFinaiTrustedLocks } from "../../app/uvd/im/systemLocks.mjs";
import { loadActiveScreenPresentation } from "../../app/uvd/im/runtimeConfigAdapter.mjs";
import { createUniversalProjectRegistry } from "../../app/uvd/rc04/projectRegistry.mjs";

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

function makeHost(tenantId, userId, perms) {
  return createVerifiedHostContext({ tenantId, userId, role: perms.includes("uvd.publish") ? "admin" : "user", permissions: perms });
}

function buildIssuedLayoutA() {
  const base = createDefaultWorkspace();
  base.density = "compact";
  base.root = {
    id: "issued-root-a",
    type: "grid",
    gridConfig: { cols: 2, rows: 2, gap: 8 },
    children: [
      { id: "slot-toolbar", props: { slotId: "issued.toolbar" }, type: "widget", componentId: "uvd.kpi", dataSourceId: "finai.demo.kpi.summary", geometry: { x: 0, y: 0, w: 2, h: 1 } },
      { id: "slot-flow", props: { slotId: "issued.flow" }, type: "widget", componentId: "uvd.alerts", dataSourceId: "finai.demo.alerts", geometry: { x: 0, y: 1, w: 1, h: 1 } },
      { id: "slot-list", props: { slotId: "issued.list" }, type: "widget", componentId: "uvd.table", dataSourceId: "finai.demo.invoices", geometry: { x: 1, y: 1, w: 1, h: 1 } },
    ],
  };
  return base;
}

function buildIssuedLayoutB() {
  const base = createDefaultWorkspace();
  base.density = "comfortable";
  base.root = {
    id: "issued-root-b",
    type: "grid",
    gridConfig: { cols: 3, rows: 2, gap: 16 },
    children: [
      { id: "slot-chain", props: { slotId: "issued.business_chain" }, type: "widget", componentId: "uvd.kpi", dataSourceId: "finai.demo.kpi.summary", geometry: { x: 0, y: 0, w: 3, h: 1 } },
      { id: "slot-list-b", props: { slotId: "issued.list" }, type: "widget", componentId: "uvd.table", dataSourceId: "finai.demo.invoices", geometry: { x: 0, y: 1, w: 2, h: 1 } },
      { id: "slot-detail-b", props: { slotId: "issued.detail" }, type: "widget", componentId: "uvd.alerts", dataSourceId: "finai.demo.alerts", geometry: { x: 2, y: 1, w: 1, h: 1 } },
    ],
  };
  return base;
}

test("RC03.1 Integration: Two substantively different profiles transfer real LayoutNode, switch, persist, and roll back", () => {
  const storage = createMemoryStorage();
  const registries = createDefaultRegistries();
  const locks = getFinaiTrustedLocks("finai.screen.issued_invoices");
  const pm = createProfileManager({ storage, registries });
  const im = createImplementationEngine({ storage, registries, trustedLocks: locks });
  const admin = makeHost("demo-company-1", "admin-1", ["uvd.read", "uvd.customize", "uvd.publish", "uvd.rollback", "uvd.audit.read"]);

  const profA = pm.createProfile({
    hostContext: admin,
    name: "Profil A — Kompaktna analiza",
    layout: buildIssuedLayoutA(),
    extras: { presentation: { density: "compact", accent: "teal", showFlowBar: true } },
    layer: "user",
  });
  const profB = pm.createProfile({
    hostContext: admin,
    name: "Profil B — Pregledna prodaja",
    layout: buildIssuedLayoutB(),
    extras: { presentation: { density: "comfortable", accent: "blue", showFlowBar: true } },
    layer: "user",
  });
  assert.equal(profA.ok, true);
  assert.equal(profB.ok, true);

  // Verify real screen component compatibility mapping (not static demo!)
  const compatA = im.checkCompatibility({
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.screen.issued_invoices",
    profilePayload: profA.profile.payload,
  });
  assert.equal(compatA.compatible, true);
  assert.equal(compatA.mappedComponents.length, 3);
  assert.ok(compatA.coverageRatio > 0);

  // Activate Profile A
  const actA = im.applyPersonalImplementation({ hostContext: admin, screenId: "finai.screen.issued_invoices", profile: profA.profile, target: "WEB" });
  assert.equal(actA.ok, true);
  const loadedA = loadActiveScreenPresentation({
    storage,
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: "demo-company-1",
    userId: "admin-1",
    screenId: "finai.screen.issued_invoices",
    trustedLocks: locks,
  });
  assert.equal(loadedA.profileName, "Profil A — Kompaktna analiza");
  assert.equal(loadedA.layout.root.gridConfig.cols, 2);
  assert.equal(loadedA.density, "compact");
  assert.equal(loadedA.accent, "teal");

  // Switch to substantively different Profile B
  const actB = im.applyPersonalImplementation({ hostContext: admin, screenId: "finai.screen.issued_invoices", profile: profB.profile, target: "WEB" });
  assert.equal(actB.ok, true);
  const loadedB = loadActiveScreenPresentation({
    storage,
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: "demo-company-1",
    userId: "admin-1",
    screenId: "finai.screen.issued_invoices",
    trustedLocks: locks,
  });
  assert.equal(loadedB.profileName, "Profil B — Pregledna prodaja");
  assert.equal(loadedB.layout.root.gridConfig.cols, 3);
  assert.equal(loadedB.density, "comfortable");
  assert.equal(loadedB.accent, "blue");

  // Roll back Profile B -> restores exact Profile A LayoutNode & settings
  const rb = im.rollbackImplementation({
    hostContext: admin,
    projectId: "finai-ledger",
    target: "WEB",
    screenId: "finai.screen.issued_invoices",
    mode: "A",
    implementationId: "impl-2",
    expectedRevision: 2,
  });
  assert.equal(rb.ok, true);
  const restored = loadActiveScreenPresentation({
    storage,
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: "demo-company-1",
    userId: "admin-1",
    screenId: "finai.screen.issued_invoices",
    trustedLocks: locks,
  });
  assert.equal(restored.profileName, "Profil A — Kompaktna analiza");
  assert.equal(restored.layout.root.gridConfig.cols, 2);
  assert.equal(restored.density, "compact");
});

test("RC04 synthetic multi-project isolation prevents cross-project collisions", () => {
  const registry = createUniversalProjectRegistry();
  const keyCrm = registry.buildIsolatedProfileKey("synthetic-crm-demo", "WEB", "tenant-1", "user-1");
  const keyErp = registry.buildIsolatedProfileKey("synthetic-erp-win", "Windows", "tenant-1", "user-1");
  assert.notEqual(keyCrm, keyErp);
  assert.throws(() => registry.buildIsolatedProfileKey("synthetic-erp-win", "WEB", "tenant-1", "user-1"));
});
