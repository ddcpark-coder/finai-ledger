import assert from "node:assert/strict";
import test from "node:test";
import { migrateConfig } from "../../app/uvd/rc04/configMigration.mjs";
import { analyzeReactSource } from "../../app/uvd/rc04/componentDiscovery.mjs";

test("RC06 migration strips forbidden business/executable keys from legacy profiles", () => {
  const mig = migrateConfig(
    {
      schemaVersion: "4.0.0",
      title: "Legacy unsafe",
      root: {
        id: "r",
        type: "grid",
        children: [{ id: "c1", checked: true, value: "999", onClick: "evil()", amount: 123, label: "OK" }],
      },
    },
    "4.3.0"
  );
  assert.equal(mig.ok, true);
  assert.equal(mig.version, "4.3.0");
  const child = mig.config.root.children[0];
  assert.equal(child.label, "OK");
  assert.equal("checked" in child, false);
  assert.equal("value" in child, false);
  assert.equal("onClick" in child, false);
  assert.equal("amount" in child, false);
  assert.ok(mig.steps.some((s) => s.startsWith("sanitized:")));
});

test("RC06 React discovery ignores commented-out exports and slots", () => {
  const src = `
    // export function CommentedOut({ fake }) { return <div data-uvd-slot="fake.slot" />; }
    /* export function BlockCommented() {} */
    export function RealPanel({ title }) {
      return <section data-uvd-slot="real.panel" />;
    }
  `;
  const analysis = analyzeReactSource(src, { platform: "WEB", filePath: "RealPanel.jsx" });
  assert.deepEqual(
    analysis.components.map((c) => c.name),
    ["RealPanel"]
  );
  assert.deepEqual(analysis.slots, ["real.panel"]);
});
