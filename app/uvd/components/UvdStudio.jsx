"use client";

import { useEffect, useMemo, useState } from "react";
import "../../finai-design-tokens.css";
import "../uvd-studio.css";
import { createDefaultRegistries } from "../core/registries.mjs";
import { createMockDataAdapter } from "../core/mockDataAdapter.mjs";
import {
  clampNodeGeometry,
  createDefaultWorkspace,
  duplicateNode,
  findNodeById,
  flattenNodes,
  moveNodeInList,
  removeNode,
  updateGridDimensions,
  updateNode,
} from "../core/defaults.mjs";
import { validateLayoutConfig } from "../core/validator.mjs";
import {
  createHistory,
  loadWorkspace,
  pushHistory,
  redoHistory,
  resetWorkspace,
  saveWorkspace,
  storageKeyForScope,
  undoHistory,
} from "../core/persistence.mjs";
import { STYLE_CLASSES } from "../core/tokens.mjs";
import { t } from "../core/i18n.mjs";
import WidgetRenderer from "./WidgetRenderer";
import WidgetErrorBoundary from "./WidgetErrorBoundary";

export default function UvdStudio() {
  const registries = useMemo(() => createDefaultRegistries(), []);
  const adapter = useMemo(() => createMockDataAdapter(), []);
  const defaultWorkspace = useMemo(() => createDefaultWorkspace(), []);
  const storageKey = useMemo(() => storageKeyForScope(defaultWorkspace.scope), [defaultWorkspace.scope]);

  const [history, setHistory] = useState(() => createHistory(defaultWorkspace));
  const [selectedId, setSelectedId] = useState("widget-invoices");
  const [viewport, setViewport] = useState("desktop");
  const [dragSourceId, setDragSourceId] = useState(null);
  const [dragOverId, setDragOverId] = useState(null);
  const [statusMessage, setStatusMessage] = useState("");

  const config = history.present;
  const locale = config.locale || "sl";
  const validation = useMemo(() => validateLayoutConfig(config, registries), [config, registries]);
  const flatNodes = useMemo(() => flattenNodes(config.root), [config.root]);
  const selectedNode = useMemo(() => findNodeById(config.root, selectedId), [config.root, selectedId]);
  const gridCols = config.root.gridConfig?.cols ?? 3;
  const gridRows = config.root.gridConfig?.rows ?? 2;

  useEffect(() => {
    if (typeof window === "undefined") return;
    const loaded = loadWorkspace(window.localStorage, storageKey, registries, defaultWorkspace);
    setHistory(createHistory(loaded.config));
    if (loaded.recovered) {
      setStatusMessage(t(loaded.config.locale || "sl", "status.recovered"));
    }
  }, [storageKey, registries, defaultWorkspace]);

  const commit = (nextConfig) => {
    setHistory((prev) => pushHistory(prev, nextConfig));
  };

  const handleSave = () => {
    if (typeof window === "undefined") return;
    const res = saveWorkspace(window.localStorage, storageKey, config, registries);
    setStatusMessage(res.saved ? t(locale, "status.saved") : t(locale, "status.validationError"));
  };

  const handleReset = () => {
    if (typeof window === "undefined") return;
    const fresh = resetWorkspace(window.localStorage, storageKey, defaultWorkspace);
    setHistory(createHistory(fresh));
    setSelectedId("widget-invoices");
    setStatusMessage(t(fresh.locale, "status.reset"));
  };

  const handleUndo = () => setHistory((prev) => undoHistory(prev));
  const handleRedo = () => setHistory((prev) => redoHistory(prev));

  const handleKeyDown = (event) => {
    const tag = event.target?.tagName?.toLowerCase();
    if (tag === "input" || tag === "select" || tag === "textarea") return;

    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "z") {
      event.preventDefault();
      if (event.shiftKey) handleRedo();
      else handleUndo();
      return;
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === "y") {
      event.preventDefault();
      handleRedo();
      return;
    }
    if (event.key === "ArrowDown" || event.key === "ArrowRight") {
      const idx = flatNodes.findIndex((entry) => entry.node.id === selectedId);
      const nextIdx = (idx + 1) % flatNodes.length;
      setSelectedId(flatNodes[nextIdx].node.id);
      return;
    }
    if (event.key === "ArrowUp" || event.key === "ArrowLeft") {
      const idx = flatNodes.findIndex((entry) => entry.node.id === selectedId);
      const nextIdx = (idx - 1 + flatNodes.length) % flatNodes.length;
      setSelectedId(flatNodes[nextIdx].node.id);
      return;
    }
    if (event.key === "Delete" && selectedId && selectedId !== config.root.id) {
      commit(removeNode(config, selectedId));
      setSelectedId(config.root.id);
    }
  };

  const handleSort = (nodeId, colKey) => {
    commit(
      updateNode(config, nodeId, (node) => {
        const curDir = node.props?.sortBy === colKey ? node.props?.sortDir : "desc";
        const nextDir = curDir === "asc" ? "desc" : "asc";
        return { ...node, props: { ...(node.props ?? {}), sortBy: colKey, sortDir: nextDir } };
      })
    );
  };

  const toggleColumn = (nodeId, colKey) => {
    commit(
      updateNode(config, nodeId, (node) => {
        const current = Array.isArray(node.props?.columns) ? node.props.columns : [];
        const has = current.includes(colKey);
        const nextCols = has
          ? current.length > 1
            ? current.filter((c) => c !== colKey)
            : current
          : [...current, colKey];
        return { ...node, props: { ...(node.props ?? {}), columns: nextCols } };
      })
    );
  };

  const toggleStyleClass = (nodeId, clsId) => {
    commit(
      updateNode(config, nodeId, (node) => {
        const cur = Array.isArray(node.styleClasses) ? node.styleClasses : [];
        const next = cur.includes(clsId) ? cur.filter((c) => c !== clsId) : [...cur, clsId];
        return { ...node, styleClasses: next };
      })
    );
  };

  const invoiceDs = registries.dataSources.get("finai.demo.invoices");
  const isStack = config.root.type === "stack";

  return (
    <div
      className={`app uvd-shell ${config.theme === "light" ? "light" : ""}`}
      onKeyDown={handleKeyDown}
      tabIndex={-1}
      data-uvd-theme={config.theme}
    >
      <header className="uvd-toolbar">
        <div className="uvd-brand">
          <div className="uvd-brand-row">
            <h1>{t(locale, "app.title")}</h1>
            <span className="uvd-badge">{t(locale, "app.badge.synthetic")}</span>
            <span className={`uvd-badge ${validation.valid ? "ok" : "danger"}`}>
              {validation.valid ? t(locale, "status.valid") : `${validation.errors.length} err`}
            </span>
          </div>
          <div className="uvd-subtitle">{t(locale, "app.subtitle")}</div>
        </div>

        <div className="uvd-controls">
          <div className="uvd-control-group">
            <span>{t(locale, "toolbar.grid")}:</span>
            <label htmlFor="uvd-cols">{t(locale, "toolbar.cols")}</label>
            <input
              id="uvd-cols"
              type="number"
              min={1}
              max={12}
              value={gridCols}
              className="uvd-input uvd-num"
              onChange={(e) => commit(updateGridDimensions(config, Number(e.target.value), gridRows))}
            />
            <label htmlFor="uvd-rows">{t(locale, "toolbar.rows")}</label>
            <input
              id="uvd-rows"
              type="number"
              min={1}
              max={12}
              value={gridRows}
              className="uvd-input uvd-num"
              onChange={(e) => commit(updateGridDimensions(config, gridCols, Number(e.target.value)))}
            />
          </div>

          <button
            type="button"
            className={`uvd-btn ${!isStack ? "active" : ""}`}
            onClick={() => commit({ ...config, root: { ...config.root, type: "grid", gridConfig: config.root.gridConfig ?? { cols: 3, rows: 2, gap: 14 } } })}
          >
            Grid
          </button>
          <button
            type="button"
            className={`uvd-btn ${isStack ? "active" : ""}`}
            onClick={() => commit({ ...config, root: { ...config.root, type: "stack" } })}
          >
            Stack
          </button>

          <div className="uvd-control-group">
            {["desktop", "tablet", "mobile"].map((vp) => (
              <button
                key={vp}
                type="button"
                className={`uvd-btn ${viewport === vp ? "active" : ""}`}
                onClick={() => setViewport(vp)}
              >
                {t(locale, `toolbar.viewport.${vp}`)}
              </button>
            ))}
          </div>

          <button
            type="button"
            className="uvd-btn"
            onClick={() => commit({ ...config, theme: config.theme === "dark" ? "light" : "dark" })}
          >
            {config.theme === "dark" ? t(locale, "toolbar.theme.light") : t(locale, "toolbar.theme.dark")}
          </button>

          <button
            type="button"
            className="uvd-btn"
            onClick={() => commit({ ...config, locale: locale === "sl" ? "en" : "sl" })}
          >
            {locale === "sl" ? "EN" : "SL"}
          </button>

          <button type="button" className="uvd-btn" onClick={handleUndo} disabled={history.past.length === 0}>
            {t(locale, "toolbar.undo")}
          </button>
          <button type="button" className="uvd-btn" onClick={handleRedo} disabled={history.future.length === 0}>
            {t(locale, "toolbar.redo")}
          </button>
          <button type="button" className="uvd-btn" onClick={handleReset}>
            {t(locale, "toolbar.reset")}
          </button>
          <button type="button" className="uvd-btn primary" onClick={handleSave}>
            {t(locale, "toolbar.save")}
          </button>
        </div>
      </header>

      <div className="uvd-workbench">
        <aside className="uvd-sidebar" aria-label={t(locale, "panel.tree")}>
          <h2 className="uvd-panel-title">{t(locale, "panel.tree")}</h2>
          <ul className="uvd-tree-list">
            {flatNodes.map(({ node, depth }) => (
              <li key={node.id} style={{ paddingLeft: (depth - 1) * 12 }}>
                <button
                  type="button"
                  data-uvd-tree-id={node.id}
                  className={`uvd-tree-btn ${selectedId === node.id ? "selected" : ""}`}
                  onClick={() => setSelectedId(node.id)}
                >
                  <span>{node.label || node.id}</span>
                  <span className="uvd-tree-meta">{node.type}</span>
                </button>
              </li>
            ))}
          </ul>
        </aside>

        <main className="uvd-canvas-area" aria-label={t(locale, "panel.canvas")}>
          <div className={`uvd-canvas-frame viewport-${viewport}`}>
            {(() => {
              const renderLayoutNode = (node, parentType) => {
                const geom = node.geometry ?? { x: 0, y: 0, w: 1, h: 1 };
                const isInGrid = parentType === "grid";
                const gridStyle = isInGrid
                  ? {
                      gridColumn: `${geom.x + 1} / span ${geom.w}`,
                      gridRow: `${geom.y + 1} / span ${geom.h}`,
                    }
                  : undefined;

                if (node.type === "grid" || node.type === "stack") {
                  const childIsStack = node.type === "stack";
                  const containerCols = node.gridConfig?.cols ?? 3;
                  const containerGap = node.gridConfig?.gap ?? 14;
                  const containerStyle = childIsStack
                    ? {
                        display: "flex",
                        flexDirection: node.direction === "horizontal" ? "row" : "column",
                        gap: `${containerGap}px`,
                        ...gridStyle,
                      }
                    : {
                        display: "grid",
                        gridTemplateColumns: `repeat(${containerCols}, minmax(0, 1fr))`,
                        gridAutoRows: "minmax(150px, auto)",
                        gap: `${containerGap}px`,
                        ...gridStyle,
                      };

                  return (
                    <div
                      key={node.id}
                      data-uvd-container-id={node.id}
                      data-uvd-container-type={node.type}
                      className={childIsStack ? "uvd-stack" : "uvd-grid"}
                      style={containerStyle}
                    >
                      {(node.children ?? []).map((child) => renderLayoutNode(child, node.type))}
                    </div>
                  );
                }

                if (node.type !== "widget") {
                  return (
                    <section
                      key={node.id}
                      data-uvd-node-id={node.id}
                      className="uvd-node-card uvd-alert-item warn"
                      style={gridStyle}
                    >
                      <strong>{node.label || node.id}</strong>
                      <div className="uvd-subtitle">
                        {locale === "en"
                          ? `Container type '${node.type}' is reserved for VD-SP03.`
                          : `Tip vsebnika '${node.type}' je rezerviran za VD-SP03.`}
                      </div>
                    </section>
                  );
                }

                const classes = [
                  "uvd-node-card",
                  selectedId === node.id ? "selected" : "",
                  dragOverId === node.id ? "drag-over" : "",
                  ...(node.styleClasses ?? []),
                ]
                  .filter(Boolean)
                  .join(" ");

                return (
                  <section
                    key={node.id}
                    data-uvd-node-id={node.id}
                    className={classes}
                    style={gridStyle}
                    tabIndex={0}
                    draggable
                    aria-label={node.label || node.id}
                    onClick={(e) => {
                      e.stopPropagation();
                      setSelectedId(node.id);
                    }}
                    onDragStart={(e) => {
                      e.stopPropagation();
                      setDragSourceId(node.id);
                    }}
                    onDragOver={(e) => {
                      e.preventDefault();
                      e.stopPropagation();
                      setDragOverId(node.id);
                    }}
                    onDragLeave={() => setDragOverId(null)}
                    onDrop={(e) => {
                      e.preventDefault();
                      e.stopPropagation();
                      if (dragSourceId && dragSourceId !== node.id) {
                        commit(moveNodeInList(config, dragSourceId, node.id));
                      }
                      setDragSourceId(null);
                      setDragOverId(null);
                    }}
                  >
                    <div className="uvd-node-header">
                      <h3 className="uvd-node-title">{node.label || node.id}</h3>
                      <span className="uvd-tree-meta">
                        {!isInGrid ? node.componentId : `${geom.w}×${geom.h}`}
                      </span>
                    </div>
                    <WidgetErrorBoundary nodeId={node.id} locale={locale}>
                      <WidgetRenderer
                        node={node}
                        adapter={adapter}
                        registries={registries}
                        locale={locale}
                        onSort={handleSort}
                      />
                    </WidgetErrorBoundary>
                  </section>
                );
              };

              return renderLayoutNode(config.root, null);
            })()}
          </div>
        </main>

        <aside className="uvd-inspector" aria-label={t(locale, "panel.inspector")}>
          <h2 className="uvd-panel-title">{t(locale, "panel.inspector")}</h2>
          {!selectedNode ? (
            <p className="uvd-subtitle">{t(locale, "inspector.empty")}</p>
          ) : (
            <div>
              <div className="uvd-field">
                <label htmlFor="uvd-insp-label">{t(locale, "inspector.label")}</label>
                <input
                  id="uvd-insp-label"
                  className="uvd-input"
                  value={selectedNode.label ?? ""}
                  onChange={(e) => commit(updateNode(config, selectedNode.id, (n) => ({ ...n, label: e.target.value })))}
                />
              </div>

              {selectedNode.type === "widget" && (
                <>
                  <div className="uvd-field">
                    <label>{t(locale, "inspector.component")}</label>
                    <div className="uvd-subtitle">{selectedNode.componentId}</div>
                  </div>

                  <div className="uvd-field">
                    <label>{t(locale, "inspector.dataSource")}</label>
                    <div className="uvd-subtitle">{selectedNode.dataSourceId}</div>
                  </div>

                  {selectedNode.geometry && (
                    <div className="uvd-field">
                      <label>{t(locale, "inspector.geometry")}</label>
                      <div className="uvd-geom-grid">
                        {["x", "y", "w", "h"].map((axis) => (
                          <label key={axis} style={{ display: "flex", alignItems: "center", gap: 4 }}>
                            {axis.toUpperCase()}
                            <input
                              type="number"
                              className="uvd-input uvd-num"
                              min={axis === "x" || axis === "y" ? 0 : 1}
                              value={selectedNode.geometry[axis]}
                              onChange={(e) => commit(clampNodeGeometry(config, selectedNode.id, { [axis]: Number(e.target.value) }))}
                            />
                          </label>
                        ))}
                      </div>
                    </div>
                  )}

                  {selectedNode.componentId === "uvd.table" && (
                    <>
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-limit">{t(locale, "inspector.limit")}</label>
                        <input
                          id="uvd-insp-limit"
                          type="number"
                          min={1}
                          max={invoiceDs?.maxLimit ?? 100}
                          className="uvd-input"
                          value={selectedNode.props?.limit ?? 10}
                          onChange={(e) => {
                            const val = Math.max(1, Math.min(invoiceDs?.maxLimit ?? 100, Number(e.target.value) || 1));
                            commit(updateNode(config, selectedNode.id, (n) => ({ ...n, props: { ...(n.props ?? {}), limit: val } })));
                          }}
                        />
                      </div>

                      <div className="uvd-field">
                        <label>{t(locale, "inspector.columns")}</label>
                        <div className="uvd-checkbox-grid">
                          {(invoiceDs?.columns ?? []).map((col) => {
                            const checked = (selectedNode.props?.columns ?? []).includes(col.key);
                            return (
                              <label key={col.key} style={{ display: "flex", alignItems: "center", gap: 4 }}>
                                <input
                                  type="checkbox"
                                  checked={checked}
                                  onChange={() => toggleColumn(selectedNode.id, col.key)}
                                />
                                {t(locale, col.labelKey)}
                              </label>
                            );
                          })}
                        </div>
                      </div>
                    </>
                  )}

                  <div className="uvd-field">
                    <label>{t(locale, "inspector.styleClasses")}</label>
                    <div className="uvd-checkbox-grid">
                      {STYLE_CLASSES.map((cls) => (
                        <label key={cls.id} style={{ display: "flex", alignItems: "center", gap: 4 }}>
                          <input
                            type="checkbox"
                            checked={(selectedNode.styleClasses ?? []).includes(cls.id)}
                            onChange={() => toggleStyleClass(selectedNode.id, cls.id)}
                          />
                          {locale === "en" ? cls.labelEn : cls.labelSl}
                        </label>
                      ))}
                    </div>
                  </div>

                  <div className="uvd-inspector-actions">
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() =>
                        commit(
                          clampNodeGeometry(config, selectedNode.id, {
                            w: (selectedNode.geometry?.w ?? 1) + 1,
                          })
                        )
                      }
                    >
                      {t(locale, "inspector.mergeRight")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() =>
                        commit(
                          clampNodeGeometry(config, selectedNode.id, {
                            h: (selectedNode.geometry?.h ?? 1) + 1,
                          })
                        )
                      }
                    >
                      {t(locale, "inspector.mergeDown")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = duplicateNode(config, selectedNode.id);
                        if (res?.config) {
                          commit(res.config);
                          setSelectedId(res.newId);
                        }
                      }}
                    >
                      {t(locale, "inspector.duplicate")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn danger"
                      onClick={() => {
                        commit(removeNode(config, selectedNode.id));
                        setSelectedId(config.root.id);
                      }}
                    >
                      {t(locale, "inspector.remove")}
                    </button>
                  </div>
                </>
              )}

              {!validation.valid && (
                <div style={{ marginTop: 12 }}>
                  <div className="uvd-panel-title" style={{ color: "var(--danger)" }}>
                    {t(locale, "status.validationError")}
                  </div>
                  <ul className="uvd-alerts-list">
                    {validation.errors.map((err, i) => (
                      <li key={`${err.code}-${i}`} className="uvd-alert-item danger">
                        {err.code}: {err.message}
                      </li>
                    ))}
                  </ul>
                </div>
              )}

              {validation.warnings?.length > 0 && (
                <div style={{ marginTop: 12 }}>
                  <div className="uvd-panel-title" style={{ color: "var(--warn)" }}>
                    {locale === "en" ? "Warnings" : "Opozorila"}
                  </div>
                  <ul className="uvd-alerts-list">
                    {validation.warnings.map((warn, i) => (
                      <li key={`${warn.code}-${i}`} className="uvd-alert-item warn">
                        {warn.code}: {warn.message}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </div>
          )}
        </aside>
      </div>

      <footer className="uvd-statusbar">
        <span>{statusMessage || t(locale, "hint.keyboard")}</span>
        <span>
          Nodes: {validation.stats.nodeCount} · Max depth: {validation.stats.maxDepthObserved}/6 · History: {history.past.length}/{history.future.length}
        </span>
      </footer>
    </div>
  );
}
