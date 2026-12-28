import test from "node:test";
import assert from "node:assert/strict";
import { createEntitlementRegistry } from "../../app/lib/moduleEntitlements.mjs";

test("P17: tenant-scoped modular activation enforces deny-by-default, dependencies & reverse-dependency lock", () => {
  const reg = createEntitlementRegistry();

  // Deny by default.
  assert.equal(reg.isEnabled({ tenantId: "co-1", moduleId: "core_ledger" }), false);
  assert.equal(reg.activate({ tenantId: "co-1", moduleId: "unknown_mod" }).reason, "UNKNOWN_MODULE");

  // Cannot activate dependent before prerequisite.
  const noDep = reg.activate({ tenantId: "co-1", moduleId: "production_wo" });
  assert.equal(noDep.ok, false);
  assert.equal(noDep.reason, "MISSING_DEPENDENCIES");
  assert.deepEqual(noDep.missingDeps, ["inventory_bom"]);

  // Activate in dependency order.
  assert.equal(reg.activate({ tenantId: "co-1", moduleId: "core_ledger" }).ok, true);
  assert.equal(reg.activate({ tenantId: "co-1", moduleId: "inventory_bom" }).ok, true);
  assert.equal(reg.activate({ tenantId: "co-1", moduleId: "production_wo" }).ok, true);
  assert.equal(reg.isEnabled({ tenantId: "co-1", moduleId: "production_wo" }), true);

  // Tenant isolation.
  assert.equal(reg.isEnabled({ tenantId: "co-2", moduleId: "core_ledger" }), false);
  assert.deepEqual(reg.listEnabled("co-2"), []);

  // Cannot deactivate module while active dependent exists.
  const locked = reg.deactivate({ tenantId: "co-1", moduleId: "inventory_bom" });
  assert.equal(locked.ok, false);
  assert.equal(locked.reason, "HAS_ACTIVE_DEPENDENTS");
  assert.deepEqual(locked.dependents, ["production_wo"]);

  // Reverse order succeeds cleanly.
  assert.equal(reg.deactivate({ tenantId: "co-1", moduleId: "production_wo" }).ok, true);
  assert.equal(reg.deactivate({ tenantId: "co-1", moduleId: "inventory_bom" }).ok, true);
});
