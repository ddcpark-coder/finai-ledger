import test from "node:test";
import assert from "node:assert/strict";

import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace } from "../../app/uvd/core/defaults.mjs";
import { validateLayoutConfig } from "../../app/uvd/core/validator.mjs";
import {
  clampBoundedAbsolute,
  createSampleSp03Containers,
  SP03_POLICY_OVERRIDE,
} from "../../app/uvd/sp03/containerAdapters.mjs";
import {
  addFormField,
  addMenuItem,
  computePivotSummary,
  createDefaultFormSchema,
  createDefaultNavigation,
  createDefaultScreens,
  createScreen,
  moveMenuItem,
  toggleMenuItemVisibility,
} from "../../app/uvd/sp03/studioModels.mjs";
import { createInteractionRegistry, discoverWebComponents } from "../../app/uvd/sp03/interactions.mjs";

const HOST = {
  verified: true,
  tenantId: "company-1",
  userId: "u1",
  role: "analyst",
  permissions: ["uvd.interact"],
};

test("SP03 containers validate with SP03 policy override and clamp bounded-absolute", () => {
  const registries = createDefaultRegistries();
  const samples = createSampleSp03Containers();

  const cfg = createDefaultWorkspace();
  cfg.root.type = "tabs";
  cfg.root.children = [
    { id: "c-flex", type: "flex", children: [] },
    { id: "c-split", type: "split", children: [] },
    { id: "c-dock", type: "dock", children: [] },
    { id: "c-abs", type: "bounded-absolute", children: [] },
  ];

  // Rejected under default SP01 policy
  assert.equal(validateLayoutConfig(cfg, registries).valid, false);
  // Accepted under SP03 policy override
  assert.equal(validateLayoutConfig(cfg, registries, SP03_POLICY_OVERRIDE).valid, true);
  assert.ok(samples["bounded-absolute"]);

  const clamped = clampBoundedAbsolute({ x: 9999, y: -50, w: 300, h: 200 }, { width: 800, height: 500 });
  assert.deepEqual(clamped, { x: 500, y: 0, w: 300, h: 200 });
});

test("navigation, form designer, screen designer, and pivot summary", () => {
  let nav = createDefaultNavigation();
  nav = addMenuItem(nav, { id: "nav-new", labelSl: "Novo", targetScreenId: "screen-main" });
  nav = moveMenuItem(nav, "nav-new", "up");
  nav = toggleMenuItemVisibility(nav, "nav-new");
  assert.equal(nav.find((n) => n.id === "nav-new").visible, false);

  let form = createDefaultFormSchema();
  form = addFormField(form, { name: "note", labelSl: "Opomba", type: "text" });
  assert.equal(form.fields.some((f) => f.name === "note"), true);

  let screens = createDefaultScreens();
  screens = createScreen(screens, { id: "screen-4", titleSl: "Poročilo" });
  assert.equal(screens.length, 4);

  const pivot = computePivotSummary([
    { status: "plačano", amount: 100 },
    { status: "plačano", amount: 50 },
    { status: "odprto", amount: 200 },
  ]);
  assert.equal(pivot[0].key, "odprto");
  assert.equal(pivot[1].total, 150);
});

test("Trigger -> Condition -> Action enforces permission and Discovery rejects executable fields", () => {
  const registries = createDefaultRegistries();
  const interactions = createInteractionRegistry();
  interactions.register({
    id: "int-refresh-on-high",
    trigger: "onSave",
    condition: { gt: [{ var: "count" }, 10] },
    actionId: "uvd.action.refresh",
    requiredPermission: "uvd.interact",
  });

  const denied = interactions.execute("onSave", { count: 20 }, registries.actions, { ...HOST, permissions: [] });
  assert.equal(denied[0].executed, false);
  assert.equal(denied[0].reason, "PERMISSION_DENIED");

  const skipped = interactions.execute("onSave", { count: 2 }, registries.actions, HOST);
  assert.equal(skipped[0].reason, "CONDITION_FALSE");

  const ran = interactions.execute("onSave", { count: 20 }, registries.actions, HOST);
  assert.equal(ran[0].executed, true);
  assert.equal(ran[0].outcome.ok, true);

  const discovered = discoverWebComponents([
    { id: "web.kpi.ok", category: "kpi", title: "OK" },
    { id: "web.bad", category: "kpi", script: "evil()" },
  ]);
  assert.equal(discovered.proposals.length, 1);
  assert.equal(discovered.proposals[0].status, "pending_approval");
  assert.equal(discovered.rejected.length, 1);
  assert.equal(discovered.rejected[0].reason, "FORBIDDEN_EXECUTABLE_FIELD");
});
