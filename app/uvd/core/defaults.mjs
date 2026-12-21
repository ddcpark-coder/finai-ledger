// Default 3x2 canonical LayoutNode workspace and pure immutable tree helpers.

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

export function duplicateNode(config, nodeId) {
  const next = cloneConfig(config);
  if (!Array.isArray(next.root.children)) return next;
  const idx = next.root.children.findIndex((c) => c.id === nodeId);
  if (idx === -1) return next;
  const source = next.root.children[idx];
  const cols = next.root.gridConfig?.cols ?? 3;
  const rows = next.root.gridConfig?.rows ?? 2;
  const newId = `${source.id}-copy-${Date.now().toString(36).slice(-4)}`;
  const copy = cloneConfig(source);
  copy.id = newId;
  copy.label = `${source.label || source.id} (kopija)`;
  if (copy.geometry) {
    const nextX = copy.geometry.x + 1 + copy.geometry.w <= cols ? copy.geometry.x + 1 : 0;
    const nextY = copy.geometry.y + copy.geometry.h <= rows ? copy.geometry.y : 0;
    copy.geometry = { ...copy.geometry, x: nextX, y: nextY };
  }
  next.root.children.splice(idx + 1, 0, copy);
  return { config: next, newId };
}

export function removeNode(config, nodeId) {
  if (config.root.id === nodeId) return config;
  const next = cloneConfig(config);
  if (Array.isArray(next.root.children)) {
    next.root.children = next.root.children.filter((c) => c.id !== nodeId);
  }
  return next;
}

export function moveNodeInList(config, sourceId, targetId) {
  if (!sourceId || !targetId || sourceId === targetId) return config;
  const next = cloneConfig(config);
  if (!Array.isArray(next.root.children)) return next;
  const fromIdx = next.root.children.findIndex((c) => c.id === sourceId);
  const toIdx = next.root.children.findIndex((c) => c.id === targetId);
  if (fromIdx === -1 || toIdx === -1) return next;
  const [moved] = next.root.children.splice(fromIdx, 1);
  // Swap grid coordinates too so visual placement updates immediately.
  const target = next.root.children[toIdx >= fromIdx ? toIdx - 1 : toIdx];
  if (moved.geometry && target?.geometry) {
    const tmpX = moved.geometry.x;
    const tmpY = moved.geometry.y;
    moved.geometry.x = target.geometry.x;
    moved.geometry.y = target.geometry.y;
    target.geometry.x = tmpX;
    target.geometry.y = tmpY;
  }
  next.root.children.splice(toIdx, 0, moved);
  return next;
}

export function clampNodeGeometry(config, nodeId, patch) {
  const cols = config.root.gridConfig?.cols ?? 3;
  const rows = config.root.gridConfig?.rows ?? 2;
  return updateNode(config, nodeId, (node) => {
    const cur = node.geometry ?? { x: 0, y: 0, w: 1, h: 1 };
    const w = Math.max(1, Math.min(cols, Math.trunc(patch.w ?? cur.w)));
    const h = Math.max(1, Math.min(rows, Math.trunc(patch.h ?? cur.h)));
    const x = Math.max(0, Math.min(cols - w, Math.trunc(patch.x ?? cur.x)));
    const y = Math.max(0, Math.min(rows - h, Math.trunc(patch.y ?? cur.y)));
    return { ...node, geometry: { ...cur, x, y, w, h } };
  });
}
