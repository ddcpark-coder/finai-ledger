// Default 3x2 canonical LayoutNode workspace and pure recursive immutable tree helpers.

import { rectsOverlap } from "./validator.mjs";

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

export function findFreeGridSlot(parent, w = 1, h = 1) {
  const cols = parent?.gridConfig?.cols ?? 3;
  const rows = parent?.gridConfig?.rows ?? 2;
  const safeW = Math.max(1, Math.min(cols, w));
  const safeH = Math.max(1, Math.min(rows, h));
  const existing = (parent?.children ?? [])
    .map((c) => c?.geometry)
    .filter(Boolean);

  for (let y = 0; y <= rows - safeH; y += 1) {
    for (let x = 0; x <= cols - safeW; x += 1) {
      const candidate = { x, y, w: safeW, h: safeH };
      if (!existing.some((rect) => rectsOverlap(candidate, rect))) {
        return candidate;
      }
    }
  }
  return null;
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

export function duplicateNode(config, nodeId) {
  const next = cloneConfig(config);
  const parent = findParentContainer(next.root, nodeId);
  if (!parent || !Array.isArray(parent.children)) return { config: next, newId: null };
  const idx = parent.children.findIndex((c) => c.id === nodeId);
  if (idx === -1) return { config: next, newId: null };

  const source = parent.children[idx];
  const suffix = `copy-${Date.now().toString(36).slice(-4)}`;
  const copy = makeUniqueIds(source, suffix);
  copy.label = `${source.label || source.id} (kopija)`;

  if (parent.type === "grid" && copy.geometry) {
    const freeSlot = findFreeGridSlot(parent, copy.geometry.w, copy.geometry.h);
    if (freeSlot) {
      copy.geometry = { ...copy.geometry, ...freeSlot };
    }
  }

  parent.children.splice(idx + 1, 0, copy);
  return { config: next, newId: copy.id };
}

export function removeNode(config, nodeId) {
  if (config.root.id === nodeId) return config;
  const next = cloneConfig(config);
  function walk(node) {
    if (!Array.isArray(node.children)) return;
    node.children = node.children.filter((c) => c.id !== nodeId);
    node.children.forEach(walk);
  }
  walk(next.root);
  return next;
}

export function moveNodeInList(config, sourceId, targetId) {
  if (!sourceId || !targetId || sourceId === targetId) return config;
  const next = cloneConfig(config);
  const sourceParent = findParentContainer(next.root, sourceId);
  const targetParent = findParentContainer(next.root, targetId);
  if (!sourceParent || !targetParent || sourceParent.id !== targetParent.id) {
    return next;
  }
  const children = sourceParent.children;
  const fromIdx = children.findIndex((c) => c.id === sourceId);
  const toIdx = children.findIndex((c) => c.id === targetId);
  if (fromIdx === -1 || toIdx === -1) return next;

  const source = children[fromIdx];
  const target = children[toIdx];
  if (sourceParent.type === "grid" && source.geometry && target.geometry) {
    const tmpGeom = { x: source.geometry.x, y: source.geometry.y };
    source.geometry = { ...source.geometry, x: target.geometry.x, y: target.geometry.y };
    target.geometry = { ...target.geometry, x: tmpGeom.x, y: tmpGeom.y };
    // Clamp inside grid bounds after swap in case sizes differ.
    const cols = sourceParent.gridConfig?.cols ?? 3;
    const rows = sourceParent.gridConfig?.rows ?? 2;
    source.geometry.x = Math.max(0, Math.min(cols - source.geometry.w, source.geometry.x));
    source.geometry.y = Math.max(0, Math.min(rows - source.geometry.h, source.geometry.y));
    target.geometry.x = Math.max(0, Math.min(cols - target.geometry.w, target.geometry.x));
    target.geometry.y = Math.max(0, Math.min(rows - target.geometry.h, target.geometry.y));
  }

  const [moved] = children.splice(fromIdx, 1);
  children.splice(toIdx, 0, moved);
  return next;
}

export function clampNodeGeometry(config, nodeId, patch) {
  const parent = findParentContainer(config.root, nodeId);
  const cols = parent?.gridConfig?.cols ?? config.root.gridConfig?.cols ?? 3;
  const rows = parent?.gridConfig?.rows ?? config.root.gridConfig?.rows ?? 2;
  return updateNode(config, nodeId, (node) => {
    const cur = node.geometry ?? { x: 0, y: 0, w: 1, h: 1 };
    const w = Math.max(1, Math.min(cols, Math.trunc(patch.w ?? cur.w)));
    const h = Math.max(1, Math.min(rows, Math.trunc(patch.h ?? cur.h)));
    const x = Math.max(0, Math.min(cols - w, Math.trunc(patch.x ?? cur.x)));
    const y = Math.max(0, Math.min(rows - h, Math.trunc(patch.y ?? cur.y)));
    return { ...node, geometry: { ...cur, x, y, w, h } };
  });
}
