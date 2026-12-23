import assert from "node:assert/strict";
import test from "node:test";
import { createUniversalProjectManager } from "../../app/uvd/rc04/projectManager.mjs";
import { createUniversalProjectRegistry } from "../../app/uvd/rc04/projectRegistry.mjs";
import { analyzeWinFormsSource, proposeWinFormsContracts } from "../../app/uvd/rc04/winformsDiscovery.mjs";
import { validateComponentPatch } from "../../app/uvd/rc04/adapterSdk.mjs";

test("RC04 3-project isolation: configs, history, platforms, and keys never collide", () => {
  const pm = createUniversalProjectManager();
  assert.equal(pm.registerSyntheticProject({ id: "synthetic-portal-v1", name: "Portal V1", platforms: ["WEB"] }).ok, true);

  const reg = createUniversalProjectRegistry([
    { id: "synthetic-portal-v1", name: "Portal V1", synthetic: true, platforms: ["WEB"] },
  ]);

  const kCrm = reg.buildIsolatedProfileKey("synthetic-crm-demo", "WEB", "company-1", "user-1");
  const kErp = reg.buildIsolatedProfileKey("synthetic-erp-win", "Windows", "company-1", "user-1");
  const kPortal = reg.buildIsolatedProfileKey("synthetic-portal-v1", "WEB", "company-1", "user-1");
  assert.equal(new Set([kCrm, kErp, kPortal]).size, 3);

  // Separate histories remain isolated across projects
  pm.updateProjectConfig({ projectId: "synthetic-crm-demo", config: { schemaVersion: "4.0.0", title: "CRM v1" } });
  pm.updateProjectConfig({ projectId: "synthetic-erp-win", config: { schemaVersion: "4.1.0", title: "ERP v1" } });
  assert.equal(pm.listHistory("synthetic-crm-demo").length, 1);
  assert.equal(pm.listHistory("synthetic-erp-win").length, 1);
  assert.equal(pm.listHistory("synthetic-portal-v1").length, 1);
  assert.equal(pm.listHistory("synthetic-portal-v1")[0].action, "register");
});

test("RC04 WinForms read-only discovery protects security controls and forbids business props", () => {
  const cs = `
    private readonly Button secureOrders = new();
    private readonly TextBox amountInput = new();
    private readonly DataGridView invoiceGrid = new();
    private readonly CheckBox approvedFlag = new();
  `;
  const analysis = analyzeWinFormsSource(cs, { filePath: "MainWindow.cs", screenPrefix: "win.toolbar" });
  assert.equal(analysis.readOnly, true);
  assert.equal(analysis.controls.length, 4);
  assert.equal(analysis.securityWarnings.length, 0);

  const contracts = proposeWinFormsContracts(analysis);
  const secureContract = contracts.find((c) => c.id === "win.toolbar.secureOrders");
  const chkContract = contracts.find((c) => c.id === "win.toolbar.approvedFlag");

  // Security-sensitive control locks visible & enabled
  assert.equal(validateComponentPatch(secureContract, { visible: false }).rejected[0].reason, "LOCKED_PROP");
  // Business CheckBox.Checked is forbidden by SEC11/SEC18
  assert.equal(validateComponentPatch(chkContract, { checked: true }).rejected[0].reason, "FORBIDDEN_BUSINESS_PROP");
  // Safe presentation property passes
  assert.equal(validateComponentPatch(chkContract, { fontSize: 11 }).valid, true);
});
