import assert from "node:assert/strict";
import test from "node:test";
import { migrateConfig, LATEST_CONFIG_VERSION } from "../../app/uvd/rc04/configMigration.mjs";
import { analyzeReactSource, proposeContractsFromAnalysis } from "../../app/uvd/rc04/componentDiscovery.mjs";
import { analyzeWinFormsSource, proposeWinFormsContracts } from "../../app/uvd/rc04/winformsDiscovery.mjs";

test("RC05.1 config migrations upgrade 4.0.0 -> 4.1.0 -> 4.2.0 -> 4.3.0 safely", () => {
  assert.equal(LATEST_CONFIG_VERSION, "4.3.0");
  const mig = migrateConfig({ schemaVersion: "4.0.0", title: "Legacy RC01" }, "4.3.0");
  assert.equal(mig.ok, true);
  assert.equal(mig.version, "4.3.0");
  assert.equal(mig.steps.length, 3);
  assert.equal(mig.config.integrityPolicy.sha256SidecarRequired, true);
  assert.equal(mig.config.sessionPolicy.requireAuthenticatedSession, true);

  // Negative checks preserved
  assert.equal(migrateConfig({ schemaVersion: "4.3.0" }, "4.2.0").reason, "DOWNGRADE_NOT_ALLOWED");
  assert.equal(migrateConfig({ schemaVersion: "3.0.0" }, "4.3.0").reason, "UNSUPPORTED_MAJOR_VERSION");
  assert.equal(migrateConfig({ schemaVersion: "4.2.0" }, "4.4.0").reason, "UNSUPPORTED_TARGET_VERSION");
});

test("RC05.1 React and WinForms discovery emit strictly typed contracts", () => {
  const reactAnalysis = analyzeReactSource(
    `export function DemoCard({ title }) { return <div data-uvd-slot="demo.slot" />; }`,
    { platform: "WEB", filePath: "DemoCard.jsx" }
  );
  const reactContracts = proposeContractsFromAnalysis(reactAnalysis);
  assert.ok(reactContracts.length >= 2);
  for (const c of reactContracts) {
    assert.equal(c.strictTyping, true);
    for (const prop of c.allowedProps) {
      assert.ok(Object.prototype.hasOwnProperty.call(c.propSpecs, prop));
    }
  }

  const winAnalysis = analyzeWinFormsSource(
    `private readonly Button secureOrders = new(); private readonly TextBox input = new();`,
    { filePath: "MainWindow.cs", screenPrefix: "win.toolbar" }
  );
  const winContracts = proposeWinFormsContracts(winAnalysis);
  assert.equal(winContracts.length, 2);
  for (const c of winContracts) {
    assert.equal(c.strictTyping, true);
    for (const prop of c.allowedProps) {
      assert.ok(Object.prototype.hasOwnProperty.call(c.propSpecs, prop));
    }
  }
});
