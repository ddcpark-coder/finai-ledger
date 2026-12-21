import assert from "node:assert/strict";
import test from "node:test";
import { createUniversalProjectManager } from "../../app/uvd/rc04/projectManager.mjs";
import { analyzeReactSource, proposeContractsFromAnalysis } from "../../app/uvd/rc04/componentDiscovery.mjs";
import { migrateConfig } from "../../app/uvd/rc04/configMigration.mjs";

test("RC04 Project Manager: CRUD, isolated history, rollback, export/import, sandbox enforcement", () => {
  const pm = createUniversalProjectManager();
  assert.ok(pm.listProjects().some((p) => p.id === "finai-ledger"));

  const regA = pm.registerSyntheticProject({ id: "syn-alpha", name: "Alpha Demo", platforms: ["WEB", "Mobile"] });
  const regB = pm.registerSyntheticProject({ id: "syn-beta", name: "Beta Win", platforms: ["Windows"] });
  assert.equal(regA.ok, true);
  assert.equal(regB.ok, true);
  assert.equal(pm.registerSyntheticProject({ id: "syn-alpha", name: "Dup" }).reason, "PROJECT_ALREADY_EXISTS");

  const upd = pm.updateProjectConfig({
    projectId: "syn-alpha",
    config: { schemaVersion: "4.0.0", title: "Alpha v1", root: { id: "r", type: "grid", children: [] } },
  });
  assert.equal(upd.ok, true);
  assert.equal(upd.revision, 2);
  assert.equal(upd.config.schemaVersion, "4.2.0");
  assert.equal(upd.migrationSteps.length, 2);

  // Per-project history is completely isolated
  assert.equal(pm.listHistory("syn-alpha").length, 2);
  assert.equal(pm.listHistory("syn-beta").length, 1);

  const rb = pm.rollbackProject("syn-alpha", 1);
  assert.equal(rb.ok, true);
  assert.equal(rb.revision, 3);

  const exported = pm.exportProjectBundle("syn-alpha");
  assert.equal(exported.ok, true);

  const freshPm = createUniversalProjectManager();
  const imported = freshPm.importProjectBundle(exported.bundleJson);
  assert.equal(imported.ok, true);
  assert.equal(imported.project.id, "syn-alpha");

  // Non-synthetic import rejected
  assert.equal(
    freshPm.importProjectBundle(JSON.stringify({ format: "uvd-project-bundle-v1", project: { id: "evil", synthetic: false } })).reason,
    "SANDBOX_ONLY_IMPORT"
  );
});

test("RC04 React/TS read-only discovery extracts components, slots, and proposes valid contracts", () => {
  const src = `
    export function DemoPanel({ title, density, companyId }) {
      return <div data-uvd-screen="syn.demo"><div data-uvd-slot="syn.demo.header" /><div data-uvd-slot="syn.demo.table" /></div>;
    }
  `;
  const analysis = analyzeReactSource(src, { platform: "WEB", filePath: "DemoPanel.jsx" });
  assert.equal(analysis.readOnly, true);
  assert.equal(analysis.components[0].name, "DemoPanel");
  assert.deepEqual(analysis.slots, ["syn.demo.header", "syn.demo.table"]);
  assert.equal(analysis.securityWarnings.length, 0);

  const contracts = proposeContractsFromAnalysis(analysis);
  assert.equal(contracts.length, 3);
  assert.equal(contracts[0].eventsPreserved, true);

  const unsafe = analyzeReactSource("export function Bad(){ return eval('1+1'); }");
  assert.equal(unsafe.securityWarnings.length, 1);
});

test("RC04 config migrations upgrade legacy RC01/RC02 (4.0.0 -> 4.1.0 -> 4.2.0) safely", () => {
  const mig = migrateConfig({ schemaVersion: "4.0.0", title: "Old" }, "4.2.0");
  assert.equal(mig.ok, true);
  assert.equal(mig.version, "4.2.0");
  assert.equal(mig.config.density, "comfortable");
  assert.equal(mig.config.projectId, "finai-ledger");
  assert.equal(mig.config.platform, "WEB");
});

test("SEC13: Local Mode B record without valid provenance/authority is NOT trusted", async () => {
  const { runtimeConfigKey } = await import("../../app/uvd/im/implementationEngine.mjs");
  const { loadActiveScreenPresentation, DEFAULT_RUNTIME_PRESENTATION } = await import("../../app/uvd/im/runtimeConfigAdapter.mjs");
  const map = new Map();
  const storage = { getItem: (k) => (map.has(k) ? map.get(k) : null), setItem: (k, v) => map.set(k, String(v)), removeItem: (k) => map.delete(k) };

  const keyB = runtimeConfigKey({ projectId: "finai-ledger", target: "WEB", tenantId: "t1", userId: null, screenId: "finai.screen.issued_invoices", mode: "B" });
  // Spoofed Mode B record missing approvedBy and layer="system"
  storage.setItem(keyB, JSON.stringify({
    mode: "B",
    tenantId: "t1",
    screenId: "finai.screen.issued_invoices",
    presentation: { accent: "danger", density: "compact", showFlowBar: false },
  }));
  assert.deepEqual(
    loadActiveScreenPresentation({ storage, tenantId: "t1", userId: "u1", screenId: "finai.screen.issued_invoices" }),
    DEFAULT_RUNTIME_PRESENTATION
  );

  // Even with provenance fields, rejecting verifySystemAuthority blocks elevation
  storage.setItem(keyB, JSON.stringify({
    mode: "B",
    layer: "system",
    approvedBy: "fake-local",
    tenantId: "t1",
    screenId: "finai.screen.issued_invoices",
    presentation: { accent: "danger", density: "compact", showFlowBar: true },
  }));
  assert.deepEqual(
    loadActiveScreenPresentation({
      storage,
      tenantId: "t1",
      userId: "u1",
      screenId: "finai.screen.issued_invoices",
      verifySystemAuthority: () => false,
    }),
    DEFAULT_RUNTIME_PRESENTATION
  );
});
