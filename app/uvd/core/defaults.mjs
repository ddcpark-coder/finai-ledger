// Default 3x2 canonical LayoutNode workspace and pure recursive immutable tree helpers.
// All destructive/layout mutations preserve the last valid state on failure.

import { DEFAULT_POLICY, rectsOverlap } from "./validator.mjs";
import { getCompatibleDataSources, isDataSourceCompatible } from "./registries.mjs";

export function createDefaultWorkspace() {
  return {
    schemaVersion: "4.1.0",
    id: "uvd-finai-sp01-default",
    title: "FinAI Nadzorna plošča (demo)",
    scope: {
      companyId: "demo-company-1",
      moduleKey: "uvd_studio",
      subviewKey: "default",
    },
    theme: "dark",
    locale: "sl",
    density: "comfortable",
    tokens: {},
    root: {
      id: "root-grid",
      type: "grid",
      label: "Osnovna mreža 3 × 2",
      gridConfig: { cols: 3, rows: 2, gap: 14 },
      styleClasses: ["uvd-root"],
      children: [
        {
          id: "widget-kpi-1",
          type: "widget",
          label: "Prihodki",
          componentId: "uvd.kpi",
          dataSourceId: "finai.demo.kpi.summary",
          actionIds: ["uvd.action.refresh"],
          geometry: { x: 0, y: 0, w: 1, h: 1 },
          styleClasses: ["uvd-card"],
          props: { title: "Prihodki (demo)", metricIndex: 0, showTrend: true },
        },
        {
          id: "widget-kpi-2",
          type: "widget",
          label: "Odprti računi",
          componentId: "uvd.kpi",
          dataSourceId: "finai.demo.kpi.summary",
          actionIds: ["uvd.action.refresh"],
          geometry: { x: 1, y: 0, w: 1, h: 1 },
          styleClasses: ["uvd-card"],
          props: { title: "Odprti računi (demo)", metricIndex: 1, showTrend: true },
        },
        {
          id: "widget-alerts",
          type: "widget",
          label: "Opozorila",
          componentId: "uvd.alerts",
          dataSourceId: "finai.demo.alerts",
          actionIds: ["uvd.action.refresh"],
          geometry: { x: 2, y: 0, w: 1, h: 1 },
          styleClasses: ["uvd-card", "uvd-accent-border"],
          props: { title: "Opozorila (demo)", limit: 5 },
        },
        {
          id: "widget-invoices",
          type: "widget",
          label: "Tabela računov",
          componentId: "uvd.table",
          dataSourceId: "finai.demo.invoices",
          actionIds: ["uvd.action.refresh", "uvd.action.exportPreview"],
          geometry: { x: 0, y: 1, w: 2, h: 1 },
          styleClasses: ["uvd-card"],
          props: {
            title: "Pregled računov (demo)",
            limit: 10,
            columns: ["number", "partner", "date", "amount", "status"],
            sortBy: "date",
            sortDir: "desc",
          },
        },
        {
          id: "widget-cashflow",
          type: "widget",
          label: "Denarni tok",
          componentId: "uvd.chart",
          dataSourceId: "finai.demo.cashflow.chart",
          actionIds: ["uvd.action.refresh"],
          geometry: { x: 2, y: 1, w: 1, h: 1 },
          styleClasses: ["uvd-card"],
          props: { title: "Denarni tok (demo)", chartType: "bar", limit: 6 },
        },
      ],
    },
  };
}

export function cloneConfig(config) {
  return JSON.parse(JSON.stringify(config));
}

export function flattenNodes(root) {
  const result = [];
  function walk(node, depth) {
    if (!node) return;
    result.push({ node, depth });
    if (Array.isArray(node.children)) {
      node.children.forEach((child) => walk(child, depth + 1));
    }
  }
  walk(root, 1);
  return result;
}

export function getNodeDepth(root, targetId, depth = 1) {
  if (!root) return -1;
  if (root.id === targetId) return depth;
  if (Array.isArray(root.children)) {
    for (const child of root.children) {
      const found = getNodeDepth(child, targetId, depth + 1);
      if (found !== -1) return found;
    }
  }
  return -1;
}

export function getSubtreeHeight(node) {
  if (!node || !Array.isArray(node.children) || node.children.length === 0) return 1;
  let maxChild = 0;
  for (const child of node.children) {
    const h = getSubtreeHeight(child);
    if (h > maxChild) maxChild = h;
  }
  return 1 + maxChild;
}

export function findNodeById(root, id) {
  if (!root) return null;
  if (root.id === id) return root;
  if (Array.isArray(root.children)) {
    for (const child of root.children) {
      const found = findNodeById(child, id);
      if (found) return found;
    }
  }
  return null;
}

export function findParentContainer(root, targetId) {
  if (!root || !Array.isArray(root.children)) return null;
  for (const child of root.children) {
    if (child.id === targetId) return root;
    const nested = findParentContainer(child, targetId);
    if (nested) return nested;
  }
  return null;
}

export function isDescendantOf(root, possibleAncestorId, targetId) {
  const ancestor = findNodeById(root, possibleAncestorId);
  if (!ancestor || possibleAncestorId === targetId) return false;
  return findNodeById(ancestor, targetId) !== null;
}

export function wouldOverlapSiblings(parent, candidateGeom, excludeId = null) {
  if (!parent || !Array.isArray(parent.children) || !candidateGeom) return false;
  return parent.children.some((child) => {
    if (excludeId && child.id === excludeId) return false;
    if (!child.geometry) return false;
    return rectsOverlap(candidateGeom, child.geometry);
  });
}

export function canPlaceInGrid(parent, geom, excludeId = null) {
  if (!parent || parent.type !== "grid" || !geom) return false;
  const cols = parent.gridConfig?.cols ?? 3;
  const rows = parent.gridConfig?.rows ?? 2;
  if (!Number.isInteger(geom.x) || !Number.isInteger(geom.y) || !Number.isInteger(geom.w) || !Number.isInteger(geom.h)) {
    return false;
  }
  if (geom.x < 0 || geom.y < 0 || geom.w < 1 || geom.h < 1) return false;
  if (geom.x + geom.w > cols || geom.y + geom.h > rows) return false;
  return !wouldOverlapSiblings(parent, geom, excludeId);
}

export function findFreeGridSlot(parent, w = 1, h = 1, excludeId = null) {
  const cols = parent?.gridConfig?.cols ?? 3;
  const rows = parent?.gridConfig?.rows ?? 2;
  const safeW = Math.max(1, Math.min(cols, w));
  const safeH = Math.max(1, Math.min(rows, h));

  for (let y = 0; y <= rows - safeH; y += 1) {
    for (let x = 0; x <= cols - safeW; x += 1) {
      const candidate = { x, y, w: safeW, h: safeH };
      if (!wouldOverlapSiblings(parent, candidate, excludeId)) {
        return candidate;
      }
    }
  }
  return null;
}

export function getEmptyGridCells(parent) {
  if (!parent || parent.type !== "grid") return [];
  const cols = parent.gridConfig?.cols ?? 3;
  const rows = parent.gridConfig?.rows ?? 2;
  const empty = [];
  for (let y = 0; y < rows; y += 1) {
    for (let x = 0; x < cols; x += 1) {
      if (!wouldOverlapSiblings(parent, { x, y, w: 1, h: 1 })) {
        empty.push({ x, y });
      }
    }
  }
  return empty;
}

export function updateNode(config, nodeId, updater) {
  const next = cloneConfig(config);
  function walk(node) {
    if (node.id === nodeId) {
      return updater(node);
    }
    if (Array.isArray(node.children)) {
      node.children = node.children.map(walk);
    }
    return node;
  }
  next.root = walk(next.root);
  return next;
}

export function updateGridDimensions(config, cols, rows) {
  const safeCols = Math.max(1, Math.min(12, Math.trunc(cols)));
  const safeRows = Math.max(1, Math.min(12, Math.trunc(rows)));
  const next = cloneConfig(config);
  if (next.root.type === "grid") {
    next.root.gridConfig = {
      ...(next.root.gridConfig ?? { gap: 14 }),
      cols: safeCols,
      rows: safeRows,
    };
    next.root.label = `Osnovna mreža ${safeCols} × ${safeRows}`;
    if (Array.isArray(next.root.children)) {
      next.root.children = next.root.children.map((child) => {
        if (!child.geometry) return child;
        const w = Math.min(child.geometry.w, safeCols);
        const h = Math.min(child.geometry.h, safeRows);
        const x = Math.max(0, Math.min(child.geometry.x, safeCols - w));
        const y = Math.max(0, Math.min(child.geometry.y, safeRows - h));
        return { ...child, geometry: { ...child.geometry, x, y, w, h } };
      });
    }
  }
  return next;
}

function makeUniqueIds(node, suffix) {
  const copy = cloneConfig(node);
  copy.id = `${copy.id}-${suffix}`;
  if (Array.isArray(copy.children)) {
    copy.children = copy.children.map((child, idx) => makeUniqueIds(child, `${suffix}-${idx}`));
  }
  return copy;
}

let idCounter = 0;
function nextShortId(prefix) {
  idCounter += 1;
  return `${prefix}-${Date.now().toString(36).slice(-4)}-${idCounter}`;
}

export function duplicateNode(config, nodeId) {
  const next = cloneConfig(config);
  const parent = findParentContainer(next.root, nodeId);
  if (!parent || !Array.isArray(parent.children)) {
    return { config, newId: null, ok: false, reason: "PARENT_NOT_FOUND" };
  }
  const idx = parent.children.findIndex((c) => c.id === nodeId);
  if (idx === -1) {
    return { config, newId: null, ok: false, reason: "NODE_NOT_FOUND" };
  }

  const source = parent.children[idx];
  const suffix = nextShortId("dup").slice(4);
  const copy = makeUniqueIds(source, suffix);
  copy.label = `${source.label || source.id} (kopija)`;
  copy.locked = false;
  delete copy.lockReason;

  if (parent.type === "grid" && copy.geometry) {
    const freeSlot = findFreeGridSlot(parent, copy.geometry.w, copy.geometry.h);
    if (!freeSlot) {
      // Strictly reject duplication on a full grid to prevent overlap.
      return { config, newId: null, ok: false, reason: "NO_FREE_SLOT" };
    }
    copy.geometry = { ...copy.geometry, ...freeSlot };
  }

  parent.children.splice(idx + 1, 0, copy);
  return { config: next, newId: copy.id, ok: true, reason: null };
}

export function removeNode(config, nodeId) {
  if (config.root.id === nodeId) return config;
  const target = findNodeById(config.root, nodeId);
  if (target?.locked) return config;
  const next = cloneConfig(config);
  function walk(node) {
    if (!Array.isArray(node.children)) return;
    node.children = node.children.filter((c) => c.id !== nodeId);
    node.children.forEach(walk);
  }
  walk(next.root);
  return next;
}

export function moveNodeToEmptyCell(config, nodeId, targetX, targetY) {
  const next = cloneConfig(config);
  const parent = findParentContainer(next.root, nodeId);
  if (!parent || parent.type !== "grid") {
    return { config, ok: false, reason: "NOT_IN_GRID" };
  }
  const node = parent.children.find((c) => c.id === nodeId);
  if (!node || !node.geometry) {
    return { config, ok: false, reason: "NODE_NOT_FOUND" };
  }
  if (node.locked) {
    return { config, ok: false, reason: "NODE_LOCKED" };
  }
  const candidate = { ...node.geometry, x: Math.trunc(targetX), y: Math.trunc(targetY) };
  if (!canPlaceInGrid(parent, candidate, node.id)) {
    return { config, ok: false, reason: "INVALID_TARGET_CELL" };
  }
  node.geometry = candidate;
  return { config: next, ok: true, reason: null };
}

export function moveNodeInList(config, sourceId, targetId) {
  if (!sourceId || !targetId || sourceId === targetId) return config;
  const next = cloneConfig(config);
  const sourceParent = findParentContainer(next.root, sourceId);
  const targetParent = findParentContainer(next.root, targetId);
  if (!sourceParent || !targetParent || sourceParent.id !== targetParent.id) {
    return config;
  }
  const children = sourceParent.children;
  const fromIdx = children.findIndex((c) => c.id === sourceId);
  const toIdx = children.findIndex((c) => c.id === targetId);
  if (fromIdx === -1 || toIdx === -1) return config;

  const source = children[fromIdx];
  const target = children[toIdx];
  if (source.locked || target.locked) {
    return config;
  }

  if (sourceParent.type === "grid" && source.geometry && target.geometry) {
    const newSourceGeom = { ...source.geometry, x: target.geometry.x, y: target.geometry.y };
    const newTargetGeom = { ...target.geometry, x: source.geometry.x, y: source.geometry.y };
    const cols = sourceParent.gridConfig?.cols ?? 3;
    const rows = sourceParent.gridConfig?.rows ?? 2;

    const inBounds = (g) => g.x >= 0 && g.y >= 0 && g.x + g.w <= cols && g.y + g.h <= rows;
    if (!inBounds(newSourceGeom) || !inBounds(newTargetGeom)) {
      return config;
    }

    // Check against all OTHER siblings AND between the swapped pair themselves.
    const others = children.filter((c) => c.id !== source.id && c.id !== target.id && c.geometry);
    const overlapsOther = others.some(
      (o) => rectsOverlap(newSourceGeom, o.geometry) || rectsOverlap(newTargetGeom, o.geometry)
    );
    const overlapsEachOther = rectsOverlap(newSourceGeom, newTargetGeom);
    if (overlapsOther || overlapsEachOther) {
      return config;
    }

    source.geometry = newSourceGeom;
    target.geometry = newTargetGeom;
  }

  const [moved] = children.splice(fromIdx, 1);
  children.splice(toIdx, 0, moved);
  return next;
}

export function resizeNodeSafe(config, nodeId, patch) {
  const parent = findParentContainer(config.root, nodeId);
  const node = findNodeById(config.root, nodeId);
  if (!node) return { config, ok: false, reason: "NODE_NOT_FOUND" };
  if (node.locked) return { config, ok: false, reason: "NODE_LOCKED" };

  if (!parent || parent.type !== "grid") {
    return { config, ok: false, reason: "NOT_IN_GRID" };
  }
  const cur = node.geometry ?? { x: 0, y: 0, w: 1, h: 1 };
  const candidate = {
    ...cur,
    x: patch.x !== undefined ? Math.trunc(patch.x) : cur.x,
    y: patch.y !== undefined ? Math.trunc(patch.y) : cur.y,
    w: patch.w !== undefined ? Math.trunc(patch.w) : cur.w,
    h: patch.h !== undefined ? Math.trunc(patch.h) : cur.h,
  };
  if (!canPlaceInGrid(parent, candidate, node.id)) {
    return { config, ok: false, reason: "OUT_OF_BOUNDS_OR_OVERLAP" };
  }
  const next = updateNode(config, nodeId, (n) => ({ ...n, geometry: candidate }));
  return { config: next, ok: true, reason: null };
}

export function clampNodeGeometry(config, nodeId, patch) {
  const res = resizeNodeSafe(config, nodeId, patch);
  return res.ok ? res.config : config;
}

export function addWidgetToContainer(config, containerId, componentId, registries, targetCell = null) {
  const next = cloneConfig(config);
  const container = findNodeById(next.root, containerId);
  if (!container || (container.type !== "grid" && container.type !== "stack")) {
    return { config, newId: null, ok: false, reason: "INVALID_CONTAINER" };
  }
  const parentDepth = getNodeDepth(next.root, containerId);
  if (parentDepth + 1 > DEFAULT_POLICY.maxDepth) {
    return { config, newId: null, ok: false, reason: "MAX_DEPTH_EXCEEDED" };
  }
  const compDef = registries?.components?.get(componentId);
  if (!compDef) {
    return { config, newId: null, ok: false, reason: "UNKNOWN_COMPONENT" };
  }
  const compatible = getCompatibleDataSources(registries, componentId);
  const defaultDs = compatible[0]?.id;

  const newId = nextShortId(`widget-${compDef.category}`);
  const widget = {
    id: newId,
    type: "widget",
    label: compDef.defaultProps?.title || compDef.id,
    componentId: compDef.id,
    ...(defaultDs ? { dataSourceId: defaultDs } : {}),
    actionIds: ["uvd.action.refresh"],
    styleClasses: ["uvd-card"],
    props: cloneConfig(compDef.defaultProps ?? {}),
  };

  if (container.type === "grid") {
    let slot = null;
    if (targetCell && Number.isInteger(targetCell.x) && Number.isInteger(targetCell.y)) {
      const candidate = { x: targetCell.x, y: targetCell.y, w: 1, h: 1 };
      if (canPlaceInGrid(container, candidate)) slot = candidate;
    } else {
      slot = findFreeGridSlot(container, 1, 1);
    }
    if (!slot) {
      return { config, newId: null, ok: false, reason: "NO_FREE_SLOT" };
    }
    widget.geometry = slot;
  }

  container.children = [...(container.children ?? []), widget];
  return { config: next, newId, ok: true, reason: null };
}

export function addContainerNode(config, parentId, containerType = "stack") {
  if (containerType !== "grid" && containerType !== "stack") {
    return { config, newId: null, ok: false, reason: "UNSUPPORTED_CONTAINER" };
  }
  const next = cloneConfig(config);
  const parent = findNodeById(next.root, parentId);
  if (!parent || (parent.type !== "grid" && parent.type !== "stack")) {
    return { config, newId: null, ok: false, reason: "INVALID_CONTAINER" };
  }
  const parentDepth = getNodeDepth(next.root, parentId);
  if (parentDepth + 1 > DEFAULT_POLICY.maxDepth) {
    return { config, newId: null, ok: false, reason: "MAX_DEPTH_EXCEEDED" };
  }

  const newId = nextShortId(`container-${containerType}`);
  const node = {
    id: newId,
    type: containerType,
    label: containerType === "grid" ? "Gnezdena mreža 2 × 1" : "Gnezdeni stack",
    styleClasses: ["uvd-card"],
    children: [],
    ...(containerType === "grid"
      ? { gridConfig: { cols: 2, rows: 1, gap: 10 } }
      : { direction: "vertical" }),
  };

  if (parent.type === "grid") {
    const slot = findFreeGridSlot(parent, 1, 1);
    if (!slot) {
      return { config, newId: null, ok: false, reason: "NO_FREE_SLOT" };
    }
    node.geometry = slot;
  }

  parent.children = [...(parent.children ?? []), node];
  return { config: next, newId, ok: true, reason: null };
}

export function moveNodeToContainer(config, nodeId, targetContainerId) {
  if (!nodeId || !targetContainerId || nodeId === targetContainerId) {
    return { config, ok: false, reason: "INVALID_TARGET" };
  }
  const next = cloneConfig(config);
  const sourceParent = findParentContainer(next.root, nodeId);
  const targetContainer = findNodeById(next.root, targetContainerId);
  if (!sourceParent || !targetContainer) {
    return { config, ok: false, reason: "NOT_FOUND" };
  }
  if (targetContainer.type !== "grid" && targetContainer.type !== "stack") {
    return { config, ok: false, reason: "INVALID_CONTAINER" };
  }
  if (isDescendantOf(next.root, nodeId, targetContainerId)) {
    return { config, ok: false, reason: "CYCLE_PREVENTED" };
  }
  const node = sourceParent.children.find((c) => c.id === nodeId);
  if (!node) return { config, ok: false, reason: "NODE_NOT_FOUND" };
  if (node.locked) return { config, ok: false, reason: "NODE_LOCKED" };

  const targetDepth = getNodeDepth(next.root, targetContainerId);
  const subtreeHeight = getSubtreeHeight(node);
  if (targetDepth + subtreeHeight > DEFAULT_POLICY.maxDepth) {
    return { config, ok: false, reason: "MAX_DEPTH_EXCEEDED" };
  }

  if (sourceParent.id === targetContainer.id) {
    return { config, ok: true, reason: null };
  }

  if (targetContainer.type === "grid") {
    const w = node.geometry?.w ?? 1;
    const h = node.geometry?.h ?? 1;
    const slot = findFreeGridSlot(targetContainer, w, h) ?? findFreeGridSlot(targetContainer, 1, 1);
    if (!slot) {
      return { config, ok: false, reason: "NO_FREE_SLOT" };
    }
    node.geometry = slot;
  } else {
    delete node.geometry;
  }

  sourceParent.children = sourceParent.children.filter((c) => c.id !== nodeId);
  targetContainer.children = [...(targetContainer.children ?? []), node];
  return { config: next, ok: true, reason: null };
}

export function switchWidgetType(config, nodeId, newComponentId, registries) {
  const node = findNodeById(config.root, nodeId);
  if (!node || node.type !== "widget") return { config, ok: false, reason: "NOT_A_WIDGET" };
  if (node.locked) return { config, ok: false, reason: "NODE_LOCKED" };
  const compDef = registries?.components?.get(newComponentId);
  if (!compDef) return { config, ok: false, reason: "UNKNOWN_COMPONENT" };

  const compatible = getCompatibleDataSources(registries, newComponentId);
  const nextDs = compatible.some((d) => d.id === node.dataSourceId)
    ? node.dataSourceId
    : compatible[0]?.id;

  const next = updateNode(config, nodeId, (n) => ({
    ...n,
    componentId: newComponentId,
    ...(nextDs ? { dataSourceId: nextDs } : {}),
    props: cloneConfig(compDef.defaultProps ?? {}),
  }));
  return { config: next, ok: true, reason: null };
}

export function switchWidgetDataSource(config, nodeId, newDataSourceId, registries) {
  const node = findNodeById(config.root, nodeId);
  if (!node || node.type !== "widget") return { config, ok: false, reason: "NOT_A_WIDGET" };
  if (node.locked) return { config, ok: false, reason: "NODE_LOCKED" };
  if (!isDataSourceCompatible(registries, node.componentId, newDataSourceId)) {
    return { config, ok: false, reason: "INCOMPATIBLE_DATA_SOURCE" };
  }
  const ds = registries.dataSources.get(newDataSourceId);
  const next = updateNode(config, nodeId, (n) => {
    const nextProps = { ...(n.props ?? {}) };
    if (n.componentId === "uvd.table" && ds?.columns?.length) {
      nextProps.columns = ds.columns.slice(0, 5).map((c) => c.key);
      nextProps.limit = ds.defaultLimit ?? 10;
      nextProps.sortBy = ds.columns[0].key;
      nextProps.sortDir = "asc";
    }
    return { ...n, dataSourceId: newDataSourceId, props: nextProps };
  });
  return { config: next, ok: true, reason: null };
}

export function setNodeLock(config, nodeId, locked, lockReason = "") {
  return updateNode(config, nodeId, (n) => {
    const updated = { ...n, locked: Boolean(locked) };
    if (updated.locked && lockReason) {
      updated.lockReason = String(lockReason).slice(0, 200);
    } else if (!updated.locked) {
      delete updated.lockReason;
    }
    return updated;
  });
}
