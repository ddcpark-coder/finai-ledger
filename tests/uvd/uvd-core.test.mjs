import test from "node:test";
import assert from "node:assert/strict";

import {
  createActionRegistry,
  createComponentRegistry,
  createDataSourceRegistry,
  createDefaultRegistries,
} from "../../app/uvd/core/registries.mjs";
import { validateLayoutConfig } from "../../app/uvd/core/validator.mjs";
import { createMockDataAdapter } from "../../app/uvd/core/mockDataAdapter.mjs";
import {
  cloneConfig,
  createDefaultWorkspace,
  updateGridDimensions,
  updateNode,
} from "../../app/uvd/core/defaults.mjs";
import {
  createHistory,
  lastValidKey,
  loadWorkspace,
  pushHistory,
  redoHistory,
  saveWorkspace,
  storageKeyForScope,
  undoHistory,
} from "../../app/uvd/core/persistence.mjs";

function createMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

test("validates default 3x2 configuration", () => {
  const registries = createDefaultRegistries();
  const config = createDefaultWorkspace();
  const result = validateLayoutConfig(config, registries);
  assert.equal(result.valid, true);
  assert.equal(result.errors.length, 0);
  assert.equal(config.root.gridConfig.cols, 3);
  assert.equal(config.root.gridConfig.rows, 2);
});

test("rejects excessive nesting depth (> 6) and respects configurable policy", () => {
  const registries = createDefaultRegistries();
  const config = createDefaultWorkspace();
  let cur = {
    id: "leaf-widget",
    type: "widget",
    componentId: "uvd.alerts",
    dataSourceId: "finai.demo.alerts",
  };
  for (let i = 6; i >= 1; i -= 1) {
    cur = { id: `stack-${i}`, type: "stack", children: [cur] };
  }
  config.root.children = [cur]; // root(1) -> stack-1..6(2..7) -> leaf(8)

  const strictResult = validateLayoutConfig(config, registries);
  assert.equal(strictResult.valid, false);
  assert.ok(strictResult.errors.some((e) => e.code === "MAX_DEPTH_EXCEEDED"));

  const relaxedResult = validateLayoutConfig(config, registries, { maxDepth: 10 });
  assert.equal(relaxedResult.valid, true);
});

test("rejects cycles and forbidden security keys", () => {
  const registries = createDefaultRegistries();
  const cyclic = createDefaultWorkspace();
  const selfNode = { id: "self-stack", type: "stack", children: [] };
  selfNode.children.push(selfNode);
  cyclic.root.children = [selfNode];

  const cycleRes = validateLayoutConfig(cyclic, registries);
  assert.equal(cycleRes.valid, false);
  assert.ok(cycleRes.errors.some((e) => e.code === "CYCLE_DETECTED"));

  const unsafe = createDefaultWorkspace();
  unsafe.root.children[0].props.permissions = ["admin"];
  const unsafeRes = validateLayoutConfig(unsafe, registries);
  assert.equal(unsafeRes.valid, false);
  assert.ok(unsafeRes.errors.some((e) => e.code === "FORBIDDEN_KEY"));
});

test("rejects unknown data source and unsupported SP03 containers explicitly", () => {
  const registries = createDefaultRegistries();
  const badSource = createDefaultWorkspace();
  badSource.root.children[0].dataSourceId = "unknown.source.live";
  const resSource = validateLayoutConfig(badSource, registries);
  assert.equal(resSource.valid, false);
  assert.ok(resSource.errors.some((e) => e.code === "UNKNOWN_DATA_SOURCE"));

  const sp03Container = createDefaultWorkspace();
  sp03Container.root.children.push({ id: "future-flex", type: "flex", children: [] });
  const resContainer = validateLayoutConfig(sp03Container, registries);
  assert.equal(resContainer.valid, false);
  assert.ok(resContainer.errors.some((e) => e.code === "UNSUPPORTED_CONTAINER_IN_SP01"));
});

test("validates coordinates and grid dimensions", () => {
  const registries = createDefaultRegistries();
  const outOfBounds = createDefaultWorkspace();
  outOfBounds.root.children[0].geometry = { x: 2, y: 0, w: 2, h: 1 }; // x+w=4 > cols=3
  const res1 = validateLayoutConfig(outOfBounds, registries);
  assert.equal(res1.valid, false);
  assert.ok(res1.errors.some((e) => e.code === "GEOMETRY_OUT_OF_BOUNDS"));

  const negative = createDefaultWorkspace();
  negative.root.children[0].geometry = { x: -1, y: 0, w: 0, h: 1 };
  const res2 = validateLayoutConfig(negative, registries);
  assert.equal(res2.valid, false);
  assert.ok(res2.errors.some((e) => e.code === "NEGATIVE_COORDINATE"));
  assert.ok(res2.errors.some((e) => e.code === "INVALID_DIMENSION"));
});

test("enforces registry contracts and rejects duplicates", () => {
  const comps = createComponentRegistry();
  comps.register({ id: "test.kpi", category: "kpi" });
  assert.equal(comps.has("test.kpi"), true);
  assert.throws(() => comps.register({ id: "test.kpi", category: "kpi" }));

  const ds = createDataSourceRegistry();
  ds.register({ id: "test.ds", kind: "collection", maxLimit: 50 });
  assert.equal(ds.get("test.ds").syntheticOnly, true);
  assert.throws(() => ds.register({ id: "test.ds", kind: "invalid" }));

  const acts = createActionRegistry();
  acts.register({ id: "test.act", handler: () => ({ ok: true }) });
  assert.deepEqual(acts.invoke("test.act", {}), { ok: true });
  assert.throws(() => acts.invoke("missing.act", {}));
});

test("supports Undo/Redo history", () => {
  const base = createDefaultWorkspace();
  let history = createHistory(base);
  const changed = updateGridDimensions(base, 4, 3);
  history = pushHistory(history, changed);

  assert.equal(history.present.root.gridConfig.cols, 4);
  history = undoHistory(history);
  assert.equal(history.present.root.gridConfig.cols, 3);
  history = redoHistory(history);
  assert.equal(history.present.root.gridConfig.cols, 4);
});

test("recovers last valid configuration when primary storage is corrupted", () => {
  const registries = createDefaultRegistries();
  const storage = createMemoryStorage();
  const fallback = createDefaultWorkspace();
  const key = storageKeyForScope(fallback.scope);

  const custom = updateGridDimensions(fallback, 4, 3);
  const saved = saveWorkspace(storage, key, custom, registries);
  assert.equal(saved.saved, true);

  // Corrupt primary entry while keeping last-valid backup intact.
  storage.setItem(key, "{invalid-json");
  assert.ok(storage.getItem(lastValidKey(key)));

  const loaded = loadWorkspace(storage, key, registries, fallback);
  assert.equal(loaded.recovered, true);
  assert.equal(loaded.status, "recovered_last_valid");
  assert.equal(loaded.config.root.gridConfig.cols, 4);
  assert.equal(loaded.config.root.gridConfig.rows, 3);
});

test("consolidated integration scenario: 3x2 -> 4x3, invoices limit 10 -> 25, add column, save, reload", () => {
  const registries = createDefaultRegistries();
  const adapter = createMockDataAdapter();
  const storage = createMemoryStorage();
  const initial = createDefaultWorkspace();
  const key = storageKeyForScope(initial.scope);

  // 1. Start at 3x2 with invoices limit 10
  assert.equal(initial.root.gridConfig.cols, 3);
  assert.equal(initial.root.gridConfig.rows, 2);
  const initialTable = initial.root.children.find((n) => n.id === "widget-invoices");
  assert.equal(initialTable.props.limit, 10);
  assert.equal(initialTable.props.columns.includes("vat"), false);

  // 2. Resize grid 3x2 -> 4x3
  let working = updateGridDimensions(cloneConfig(initial), 4, 3);

  // 3. Select invoice table, change limit 10 -> 25, add 'vat' column
  working = updateNode(working, "widget-invoices", (node) => ({
    ...node,
    props: {
      ...node.props,
      limit: 25,
      columns: [...node.props.columns, "vat"],
    },
  }));

  // 4. Save
  const saveRes = saveWorkspace(storage, key, working, registries);
  assert.equal(saveRes.saved, true);

  // 5. Reload and verify persistence
  const reloaded = loadWorkspace(storage, key, registries, initial);
  assert.equal(reloaded.status, "loaded");
  assert.equal(reloaded.config.root.gridConfig.cols, 4);
  assert.equal(reloaded.config.root.gridConfig.rows, 3);
  const reloadedTable = reloaded.config.root.children.find((n) => n.id === "widget-invoices");
  assert.equal(reloadedTable.props.limit, 25);
  assert.equal(reloadedTable.props.columns.includes("vat"), true);

  // 6. Verify adapter serves 25 synthetic rows
  const queryRes = adapter.query(reloadedTable.dataSourceId, {
    limit: reloadedTable.props.limit,
    sortBy: reloadedTable.props.sortBy,
    sortDir: reloadedTable.props.sortDir,
  });
  assert.equal(queryRes.synthetic, true);
  assert.equal(queryRes.items.length, 25);
});

import fs from "node:fs";
import {
  duplicateNode,
  findNodeById,
  moveNodeInList,
  removeNode,
} from "../../app/uvd/core/defaults.mjs";
import {
  GEOMETRY_ALLOWED_KEYS,
  GRID_CONFIG_ALLOWED_KEYS,
  NODE_ALLOWED_KEYS,
  ROOT_ALLOWED_KEYS,
  SCOPE_ALLOWED_KEYS,
} from "../../app/uvd/core/validator.mjs";

test("enforces exact parity with JSON Schema Draft 2020-12 allowed properties", () => {
  const schema = JSON.parse(
    fs.readFileSync(new URL("../../app/uvd/core/uvd-layout.schema.json", import.meta.url), "utf8")
  );
  assert.deepEqual([...ROOT_ALLOWED_KEYS].sort(), Object.keys(schema.properties).sort());
  assert.deepEqual([...SCOPE_ALLOWED_KEYS].sort(), Object.keys(schema.properties.scope.properties).sort());
  assert.deepEqual([...NODE_ALLOWED_KEYS].sort(), Object.keys(schema.$defs.layoutNode.properties).sort());
  assert.deepEqual([...GEOMETRY_ALLOWED_KEYS].sort(), Object.keys(schema.$defs.geometry.properties).sort());
  assert.deepEqual([...GRID_CONFIG_ALLOWED_KEYS].sort(), Object.keys(schema.$defs.gridConfig.properties).sort());

  const registries = createDefaultRegistries();
  const extra = createDefaultWorkspace();
  extra.unexpectedRootProp = true;
  const res = validateLayoutConfig(extra, registries);
  assert.equal(res.valid, false);
  assert.ok(res.errors.some((e) => e.code === "ADDITIONAL_PROPERTY"));
});

test("protects input traversal against extreme nesting and oversized payloads", () => {
  const registries = createDefaultRegistries();

  // Deeply nested props (depth 40) must NOT overflow stack.
  const deepConfig = createDefaultWorkspace();
  let nested = { leaf: true };
  for (let i = 0; i < 40; i += 1) nested = { next: nested };
  deepConfig.root.children[0].props.deep = nested;
  const deepRes = validateLayoutConfig(deepConfig, registries);
  assert.equal(deepRes.valid, false);
  assert.ok(deepRes.errors.some((e) => e.code === "INPUT_TOO_DEEP"));

  // Oversized payload rejected before deep walk.
  const hugeConfig = createDefaultWorkspace();
  hugeConfig.root.children[0].props.blob = "x".repeat(300000);
  const hugeRes = validateLayoutConfig(hugeConfig, registries);
  assert.equal(hugeRes.valid, false);
  assert.ok(hugeRes.errors.some((e) => e.code === "PAYLOAD_TOO_LARGE"));
});

test("detects grid cell overlaps, duplicates into free slot, and handles nested containers", () => {
  const registries = createDefaultRegistries();
  let cfg = updateGridDimensions(createDefaultWorkspace(), 4, 3);

  // Duplicate KPI into a free non-overlapping cell on the 4x3 grid.
  const dup = duplicateNode(cfg, "widget-kpi-1");
  assert.ok(dup.newId);
  cfg = dup.config;
  const dupValidation = validateLayoutConfig(cfg, registries);
  assert.equal(dupValidation.valid, true);
  assert.equal(dupValidation.warnings.filter((w) => w.code === "CELL_OVERLAP").length, 0);

  // Deliberately overlap two widgets and verify CELL_OVERLAP warning.
  cfg = updateNode(cfg, dup.newId, (n) => ({
    ...n,
    geometry: { x: 0, y: 0, w: 1, h: 1 },
  }));
  const overlapValidation = validateLayoutConfig(cfg, registries);
  assert.ok(overlapValidation.warnings.some((w) => w.code === "CELL_OVERLAP"));

  // Verify nested stack inside grid validates and supports swap/remove recursively.
  cfg.root.children.push({
    id: "nested-stack",
    type: "stack",
    direction: "vertical",
    geometry: { x: 3, y: 1, w: 1, h: 2 },
    children: [
      { id: "nested-a", type: "widget", componentId: "uvd.alerts", dataSourceId: "finai.demo.alerts" },
      { id: "nested-b", type: "widget", componentId: "uvd.kpi", dataSourceId: "finai.demo.kpi.summary" },
    ],
  });
  const nestedMoved = moveNodeInList(cfg, "nested-a", "nested-b");
  const nestedParent = findNodeById(nestedMoved.root, "nested-stack");
  assert.equal(nestedParent.children[0].id, "nested-b");
  const afterRemove = removeNode(nestedMoved, "nested-a");
  assert.equal(findNodeById(afterRemove.root, "nested-a"), null);
});

import {
  addContainerNode,
  addWidgetToContainer,
  moveNodeToContainer,
  moveNodeToEmptyCell,
  resizeNodeSafe,
  setNodeLock,
  switchWidgetDataSource,
  switchWidgetType,
} from "../../app/uvd/core/defaults.mjs";
import { STYLE_ALLOWED_KEYS } from "../../app/uvd/core/validator.mjs";

test("VD-SP01.3: schema parity includes nodeStyle, rejects incompatible dataSource, and validates style colors", () => {
  const schema = JSON.parse(
    fs.readFileSync(new URL("../../app/uvd/core/uvd-layout.schema.json", import.meta.url), "utf8")
  );
  assert.deepEqual([...STYLE_ALLOWED_KEYS].sort(), Object.keys(schema.$defs.nodeStyle.properties).sort());

  const registries = createDefaultRegistries();
  const badDs = createDefaultWorkspace();
  // Assign timeseries source to table widget -> incompatible!
  badDs.root.children.find((n) => n.id === "widget-invoices").dataSourceId = "finai.demo.cashflow.chart";
  const resDs = validateLayoutConfig(badDs, registries);
  assert.equal(resDs.valid, false);
  assert.ok(resDs.errors.some((e) => e.code === "INCOMPATIBLE_DATA_SOURCE"));

  const badColor = createDefaultWorkspace();
  badColor.root.children[0].style = { backgroundColor: "url(javascript:alert(1))" };
  const resColor = validateLayoutConfig(badColor, registries);
  assert.equal(resColor.valid, false);
  assert.ok(resColor.errors.some((e) => e.code === "INVALID_STYLE_COLOR"));
});

test("VD-SP01.3: prevents duplication on full grid, rejects invalid swaps/resizes, and allows empty cell moves", () => {
  const base = createDefaultWorkspace(); // 3x2 grid completely occupied by 5 widgets (total 6 cells)
  const fullDup = duplicateNode(base, "widget-kpi-1");
  assert.equal(fullDup.ok, false);
  assert.equal(fullDup.reason, "NO_FREE_SLOT");
  assert.equal(fullDup.config, base);

  // Invalid swap between 2x1 table (0,1) and 1x1 kpi (2,0) would overflow cols if placed at x=2
  const badSwap = moveNodeInList(base, "widget-invoices", "widget-alerts");
  assert.equal(badSwap, base);

  // Invalid resize overlapping sibling preserves last valid state
  const badResize = resizeNodeSafe(base, "widget-kpi-1", { w: 2 });
  assert.equal(badResize.ok, false);
  assert.equal(badResize.config, base);

  // Expand to 4x3 and move widget-kpi-1 to empty cell (3,0)
  const expanded = updateGridDimensions(base, 4, 3);
  const moved = moveNodeToEmptyCell(expanded, "widget-kpi-1", 3, 0);
  assert.equal(moved.ok, true);
  assert.deepEqual(findNodeById(moved.config.root, "widget-kpi-1").geometry, { x: 3, y: 0, w: 1, h: 1 });
});

test("VD-SP01.3: palette add, type/dataSource switch, locks, and cross-container move respect depth 6", () => {
  const registries = createDefaultRegistries();
  let cfg = updateGridDimensions(createDefaultWorkspace(), 4, 3);

  // Add widget into empty cell (3,0)
  const added = addWidgetToContainer(cfg, "root-grid", "uvd.kpi", registries, { x: 3, y: 0 });
  assert.equal(added.ok, true);
  cfg = added.config;

  // Switch table to compatible partners dataSource
  const switched = switchWidgetDataSource(cfg, "widget-invoices", "finai.demo.partners", registries);
  assert.equal(switched.ok, true);
  cfg = switched.config;
  assert.equal(findNodeById(cfg.root, "widget-invoices").dataSourceId, "finai.demo.partners");

  // Reject incompatible dataSource switch
  const badSwitch = switchWidgetDataSource(cfg, "widget-invoices", "finai.demo.alerts", registries);
  assert.equal(badSwitch.ok, false);
  assert.equal(badSwitch.reason, "INCOMPATIBLE_DATA_SOURCE");

  // Switch added widget type to alerts
  const typeSwitched = switchWidgetType(cfg, added.newId, "uvd.alerts", registries);
  assert.equal(typeSwitched.ok, true);
  cfg = typeSwitched.config;
  assert.equal(findNodeById(cfg.root, added.newId).dataSourceId, "finai.demo.alerts");

  // Lock blocks removal, resize, and move
  cfg = setNodeLock(cfg, added.newId, true, "Zaščiten test");
  assert.equal(findNodeById(cfg.root, added.newId).locked, true);
  assert.equal(removeNode(cfg, added.newId), cfg);
  assert.equal(resizeNodeSafe(cfg, added.newId, { h: 2 }).ok, false);

  // Unlock and move into nested stack container
  cfg = setNodeLock(cfg, added.newId, false);
  const stackRes = addContainerNode(cfg, "root-grid", "stack");
  assert.equal(stackRes.ok, true);
  cfg = stackRes.config;
  const movedContainer = moveNodeToContainer(cfg, added.newId, stackRes.newId);
  assert.equal(movedContainer.ok, true);
  assert.equal(findNodeById(movedContainer.config.root, stackRes.newId).children[0].id, added.newId);
  assert.equal(validateLayoutConfig(movedContainer.config, registries).valid, true);
});

test("VD-SP01 final: pre-serialization UTF-8 byte counting, extreme depth 5000, cyclic props, invalid JSON values", () => {
  const registries = createDefaultRegistries();

  // 1. Extreme nesting depth 5000 must abort cleanly with INPUT_TOO_DEEP (no stack overflow)
  const ultraDeep = createDefaultWorkspace();
  let node = { leaf: 1 };
  for (let i = 0; i < 5000; i += 1) node = { n: node };
  ultraDeep.root.children[0].props.deep = node;
  const deepRes = validateLayoutConfig(ultraDeep, registries);
  assert.equal(deepRes.valid, false);
  assert.ok(deepRes.errors.some((e) => e.code === "INPUT_TOO_DEEP"));

  // 2. Multibyte UTF-8 payload exceeding 262144 bytes while .length < 262144
  const utf8Huge = createDefaultWorkspace();
  utf8Huge.root.children[0].props.text = "€".repeat(100000); // 100k chars = 300k UTF-8 bytes
  assert.ok(utf8Huge.root.children[0].props.text.length < 262144);
  const utf8Res = validateLayoutConfig(utf8Huge, registries);
  assert.equal(utf8Res.valid, false);
  assert.ok(utf8Res.errors.some((e) => e.code === "PAYLOAD_TOO_LARGE"));

  // 3. Cycle inside props rejected before any serialization
  const cyclicProps = createDefaultWorkspace();
  const loop = {};
  loop.self = loop;
  cyclicProps.root.children[0].props.loop = loop;
  const cycRes = validateLayoutConfig(cyclicProps, registries);
  assert.equal(cycRes.valid, false);
  assert.ok(cycRes.errors.some((e) => e.code === "CYCLE_DETECTED"));

  // 4. Invalid JSON values (function, Infinity, NaN)
  const fnCfg = createDefaultWorkspace();
  fnCfg.root.children[0].props.bad = () => 1;
  assert.equal(validateLayoutConfig(fnCfg, registries).valid, false);
  assert.ok(validateLayoutConfig(fnCfg, registries).errors.some((e) => e.code === "INVALID_JSON_VALUE"));

  const nanCfg = createDefaultWorkspace();
  nanCfg.root.children[0].props.bad = Number.NaN;
  assert.ok(validateLayoutConfig(nanCfg, registries).errors.some((e) => e.code === "INVALID_JSON_VALUE"));
});
