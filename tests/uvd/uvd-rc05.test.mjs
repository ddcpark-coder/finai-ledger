import assert from "node:assert/strict";
import test from "node:test";
import {
  checkConfigVersionCompatibility,
  compareSemVer,
  defineComponentContract,
} from "../../app/uvd/rc04/adapterSdk.mjs";
import { createUniversalProjectRegistry } from "../../app/uvd/rc04/projectRegistry.mjs";
import { runtimeConfigKey } from "../../app/uvd/im/implementationEngine.mjs";

test("RC05 Adapter SDK: strict typing rejects untyped allowedProps and deep-freezes nested specs", () => {
  assert.throws(() =>
    defineComponentContract({
      id: "w.strict",
      platform: "WEB",
      controlType: "Panel",
      allowedProps: ["padding", "accent"],
      propSpecs: { padding: { type: "number", min: 0, max: 48 } },
      requireStrictTyping: true,
    })
  );

  const ok = defineComponentContract({
    id: "w.strict.ok",
    platform: "WEB",
    controlType: "Panel",
    allowedProps: ["padding", "density"],
    propSpecs: {
      padding: { type: "number", min: 0, max: 48 },
      density: { type: "enum", enumValues: ["compact", "comfortable"] },
    },
    requireStrictTyping: true,
  });
  assert.equal(Object.isFrozen(ok.propSpecs.density.enumValues), true);
  assert.throws(() => {
    ok.propSpecs.density.enumValues.push("huge");
  });
});

test("RC05 SemVer 2.0.0 prerelease precedence and 4.3.x range compatibility", () => {
  assert.ok(compareSemVer("4.3.0-alpha.1", "4.3.0-alpha.2") < 0);
  assert.ok(compareSemVer("4.3.0-alpha.2", "4.3.0-alpha.10") < 0);
  assert.ok(compareSemVer("4.3.0-alpha.10", "4.3.0-beta") < 0);
  assert.ok(compareSemVer("4.3.0-rc.1", "4.3.0") < 0);
  assert.equal(checkConfigVersionCompatibility("4.3.0").compatible, true);
  assert.equal(checkConfigVersionCompatibility("4.4.0").compatible, false);
});

test("RC05 key compatibility between RC03.1 runtimeConfigKey and RC04 projectRegistry", () => {
  const reg = createUniversalProjectRegistry();
  const rc03Key = runtimeConfigKey({
    projectId: "finai-ledger",
    target: "WEB",
    tenantId: "demo-company-1",
    userId: "user-1",
    screenId: "finai.screen.issued_invoices",
    mode: "A",
  });
  const rc04Key = reg.buildIsolatedProfileKey("finai-ledger", "WEB", "demo-company-1", "user-1");
  assert.match(rc03Key, /^finai:uvd:rc03:runtime:v2:/);
  assert.match(rc04Key, /^uvd:rc04:/);
  assert.notEqual(rc03Key, rc04Key);
});
