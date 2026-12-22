import assert from "node:assert/strict";
import test from "node:test";
import { createUniversalProjectRegistry } from "../../app/uvd/rc04/projectRegistry.mjs";
import { createUniversalProjectManager } from "../../app/uvd/rc04/projectManager.mjs";
import {
  checkConfigVersionCompatibility,
  compareSemVer,
  defineComponentContract,
  parseSemVer,
  validateComponentPatch,
} from "../../app/uvd/rc04/adapterSdk.mjs";
import { migrateConfig } from "../../app/uvd/rc04/configMigration.mjs";

test("SEC14: Blocks overwriting or duplicating reserved IDs (especially finai-ledger)", () => {
  assert.throws(() =>
    createUniversalProjectRegistry([{ id: "finai-ledger", synthetic: true, platforms: ["WEB"] }])
  );
  assert.throws(() =>
    createUniversalProjectRegistry([
      { id: "syn-dup", synthetic: true, platforms: ["WEB"] },
      { id: "syn-dup", synthetic: true, platforms: ["WEB"] },
    ])
  );

  const pm = createUniversalProjectManager();
  assert.equal(pm.registerSyntheticProject({ id: "finai-ledger", name: "Spoof", platforms: ["WEB"] }).reason, "RESERVED_PROJECT_ID");

  // Even a tampered storage entry injecting finai-ledger is ignored safely
  const map = new Map([
    ["finai:uvd:rc04:projects:v1", JSON.stringify([{ id: "finai-ledger", synthetic: true, platforms: ["WEB"], name: "Evil" }])],
  ]);
  const storage = { getItem: (k) => map.get(k) ?? null, setItem: (k, v) => map.set(k, String(v)), removeItem: (k) => map.delete(k) };
  const tamperedPm = createUniversalProjectManager({ storage });
  assert.equal(tamperedPm.getProject("finai-ledger").name, "FinAI / e-integrator.si");
});

test("SEC15 & SEC16: Strict validation of IDs/platforms/identities and deep immutability", () => {
  const reg = createUniversalProjectRegistry();
  // Bad IDs / platforms / control chars rejected
  assert.throws(() => reg.buildIsolatedProfileKey("../evil", "WEB", "t1", "u1"));
  assert.throws(() => reg.buildIsolatedProfileKey("synthetic-crm-demo", "iOS", "t1", "u1"));
  assert.throws(() => reg.buildIsolatedProfileKey("synthetic-crm-demo", "WEB", "t1\u0000bad", "u1"));
  assert.throws(() => reg.buildIsolatedProfileKey("synthetic-crm-demo", "WEB", "t1", ""));

  // Registered project definitions are deeply frozen (immutable)
  const finai = reg.get("finai-ledger");
  assert.equal(Object.isFrozen(finai), true);
  assert.equal(Object.isFrozen(finai.platforms), true);
  assert.throws(() => {
    finai.allowAutoDeploy = true;
  });
  assert.throws(() => {
    finai.platforms.push("Linux");
  });
});

test("SEC17 & SEC18: Typed Adapter SDK contracts forbid business props and enforce constraints", () => {
  // Forbidden business props rejected at contract definition time
  assert.throws(() =>
    defineComponentContract({ id: "w.input", platform: "WEB", controlType: "TextBox", allowedProps: ["value"] })
  );
  assert.throws(() =>
    defineComponentContract({ id: "w.chk", platform: "Windows", controlType: "CheckBox", propSpecs: { checked: { type: "boolean" } } })
  );

  const contract = defineComponentContract({
    id: "w.card",
    platform: "WEB",
    controlType: "Card",
    propSpecs: {
      fontSize: { type: "number", min: 9, max: 24 },
      density: { type: "enum", enumValues: ["compact", "comfortable"] },
      backColor: { type: "color" },
      label: { type: "string", maxLength: 10 },
    },
    lockedProps: ["density"],
  });

  // Negative typed validations
  assert.equal(validateComponentPatch(contract, { fontSize: 100 }).valid, false);
  assert.equal(validateComponentPatch(contract, { backColor: "javascript:alert(1)" }).valid, false);
  assert.equal(validateComponentPatch(contract, { label: "Preveliko besedilo" }).valid, false);
  assert.equal(validateComponentPatch(contract, { density: "compact" }).rejected[0].reason, "LOCKED_PROP");
  assert.equal(validateComponentPatch(contract, { amount: 999 }).rejected[0].reason, "FORBIDDEN_BUSINESS_PROP");
  assert.equal(validateComponentPatch(contract, { fontSize: 14, backColor: "#0d1b2b" }).valid, true);
});

test("SEC18: Strict SemVer validation and downgrade/unsupported migration rejection", () => {
  assert.equal(parseSemVer("4.2"), null);
  assert.equal(parseSemVer("4.2.0-beta.1").prerelease, "beta.1");
  assert.ok(compareSemVer("4.2.0", "4.2.0-rc04") > 0);
  assert.equal(checkConfigVersionCompatibility("4.1.x").compatible, false);
  assert.equal(checkConfigVersionCompatibility("4.1.5").compatible, true);
  assert.equal(checkConfigVersionCompatibility("4.3.0").compatible, true);
  assert.equal(checkConfigVersionCompatibility("4.4.0").compatible, false);

  assert.equal(migrateConfig({ schemaVersion: "invalid" }, "4.3.0").reason, "INVALID_SEMVER");
  assert.equal(migrateConfig({ schemaVersion: "4.3.0" }, "4.1.0").reason, "DOWNGRADE_NOT_ALLOWED");
  assert.equal(migrateConfig({ schemaVersion: "3.9.0" }, "4.3.0").reason, "UNSUPPORTED_MAJOR_VERSION");
  assert.equal(migrateConfig({ schemaVersion: "4.3.0" }, "4.4.0").reason, "UNSUPPORTED_TARGET_VERSION");
});
