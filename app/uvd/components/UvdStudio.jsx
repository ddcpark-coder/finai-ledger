"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import "../../finai-design-tokens.css";
import "../uvd-studio.css";
import { createDefaultRegistries, getCompatibleDataSources } from "../core/registries.mjs";
import { createMockDataAdapter } from "../core/mockDataAdapter.mjs";
import {
  addContainerNode,
  addWidgetToContainer,
  createDefaultWorkspace,
  duplicateNode,
  findNodeById,
  flattenNodes,
  getEmptyGridCells,
  moveNodeInList,
  moveNodeToContainer,
  moveNodeToEmptyCell,
  removeNode,
  resizeNodeSafe,
  setNodeLock,
  switchWidgetDataSource,
  switchWidgetType,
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
import ProfileManagerBar from "./ProfileManagerBar";
import { createProfileManager } from "../pm/profileManager.mjs";
import { createVerifiedHostContext } from "../sp02/profiles.mjs";

function buildNodeInlineStyle(styleObj, gridStyle) {
  const inline = { ...(gridStyle ?? {}) };
  if (styleObj && typeof styleObj === "object") {
    if (styleObj.backgroundColor) inline.backgroundColor = styleObj.backgroundColor;
    if (styleObj.textColor) inline.color = styleObj.textColor;
    if (styleObj.borderColor) inline.borderColor = styleObj.borderColor;
    if (styleObj.textAlign) inline.textAlign = styleObj.textAlign;
  }
  return inline;
}

function buildStyleClasses(node, inheritedClasses = []) {
  const own = Array.isArray(node.styleClasses) ? node.styleClasses : [];
  const merged = [...new Set([...inheritedClasses, ...own])];
  const s = node.style ?? {};
  if (s.fontSize) merged.push(`uvd-font-${s.fontSize}`);
  if (s.padding) merged.push(`uvd-pad-${s.padding}`);
  if (s.accent && s.accent !== "none") merged.push(`uvd-accent-${s.accent}`);
  return merged;
}

export default function UvdStudio() {
  const registries = useMemo(() => createDefaultRegistries(), []);
  const adapter = useMemo(() => createMockDataAdapter(), []);
  const defaultWorkspace = useMemo(() => createDefaultWorkspace(), []);
  const storageKey = useMemo(() => storageKeyForScope(defaultWorkspace.scope), [defaultWorkspace.scope]);
  const hostContext = useMemo(
    () =>
      createVerifiedHostContext({
        tenantId: defaultWorkspace.scope.companyId || "demo-company-1",
        userId: "demo-user",
        role: "designer",
        permissions: ["uvd.read", "uvd.customize", "uvd.publish", "uvd.rollback", "uvd.audit.read"],
      }),
    [defaultWorkspace.scope.companyId]
  );
  const pmManagerRef = useRef(null);
  if (!pmManagerRef.current) {
    pmManagerRef.current = createProfileManager({
      storage: typeof window !== "undefined" ? window.localStorage : undefined,
      registries,
    });
  }

  const [history, setHistory] = useState(() => createHistory(defaultWorkspace));
  const [activeProfile, setActiveProfile] = useState(null);
  const [isDirty, setIsDirty] = useState(false);
  const [autoSave, setAutoSave] = useState(false);
  const [pmTick, setPmTick] = useState(0);
  const [selectedId, setSelectedId] = useState("widget-invoices");
  const [selectedEmptyCell, setSelectedEmptyCell] = useState(null); // { containerId, x, y }
  const [viewport, setViewport] = useState("desktop");
  const [dragSourceId, setDragSourceId] = useState(null);
  const [dragOverId, setDragOverId] = useState(null);
  const [dragOverEmptyKey, setDragOverEmptyKey] = useState(null);
  const [statusMessage, setStatusMessage] = useState("");
  const resizeStateRef = useRef(null);

  const config = history.present;
  const locale = config.locale || "sl";
  const validation = useMemo(() => validateLayoutConfig(config, registries), [config, registries]);
  const flatNodes = useMemo(() => flattenNodes(config.root), [config.root]);
  const selectedNode = useMemo(() => findNodeById(config.root, selectedId), [config.root, selectedId]);
  const containers = useMemo(
    () => flatNodes.filter(({ node }) => node.type === "grid" || node.type === "stack").map(({ node }) => node),
    [flatNodes]
  );
  const gridCols = config.root.gridConfig?.cols ?? 3;
  const gridRows = config.root.gridConfig?.rows ?? 2;

  useEffect(() => {
    if (typeof window === "undefined") return;
    // Recreate manager bound to browser localStorage on client mount.
    pmManagerRef.current = createProfileManager({ storage: window.localStorage, registries });
    const loaded = loadWorkspace(window.localStorage, storageKey, registries, defaultWorkspace);
    const active = pmManagerRef.current.getActiveProfile({ hostContext });
    setActiveProfile(active);
    if (loaded.status === "loaded" || loaded.recovered) {
      setHistory(createHistory(loaded.config));
      if (loaded.recovered) setStatusMessage(t(loaded.config.locale || "sl", "status.recovered"));
    } else if (active?.payload?.layout) {
      setHistory(createHistory(active.payload.layout));
    }
    setIsDirty(false);
    setPmTick((tick) => tick + 1);
  }, [storageKey, registries, defaultWorkspace, hostContext]);

  const commit = (nextConfig, message = "") => {
    setHistory((prev) => pushHistory(prev, nextConfig));
    setIsDirty(true);
    if (message) setStatusMessage(message);
  };

  const feedbackForReason = (reason) => {
    if (reason === "NO_FREE_SLOT") return t(locale, "status.noFreeSlot");
    if (reason === "NODE_LOCKED") return t(locale, "status.locked");
    if (reason === "MAX_DEPTH_EXCEEDED") return t(locale, "status.maxDepth");
    if (reason === "INCOMPATIBLE_DATA_SOURCE") return t(locale, "status.incompatibleDs");
    return t(locale, "status.invalidMove");
  };

  const handleSave = () => {
    if (typeof window === "undefined") return;
    const res = saveWorkspace(window.localStorage, storageKey, config, registries);
    if (res.saved && activeProfile && pmManagerRef.current) {
      const pmRes = pmManagerRef.current.saveProfile({
        hostContext,
        profileId: activeProfile.id,
        layout: config,
        expectedRevision: activeProfile.revision,
        note: "Ročno shranjeno iz orodne vrstice",
      });
      if (pmRes.ok) {
        setActiveProfile(pmRes.profile);
        setIsDirty(false);
        setPmTick((tick) => tick + 1);
      }
    }
    setStatusMessage(res.saved ? t(locale, "status.saved") : t(locale, "status.validationError"));
  };

  const handleSwitchProfile = (profileId) => {
    if (!pmManagerRef.current) return;
    const nextProf = pmManagerRef.current.setActiveProfile({ hostContext, profileId });
    setActiveProfile(nextProf);
    if (nextProf?.payload?.layout) {
      setHistory(createHistory(nextProf.payload.layout));
      if (typeof window !== "undefined") {
        saveWorkspace(window.localStorage, storageKey, nextProf.payload.layout, registries);
      }
    }
    setIsDirty(false);
    setPmTick((tick) => tick + 1);
    setStatusMessage(locale === "en" ? `Switched to profile '${nextProf.name}'.` : `Preklopljeno na profil '${nextProf.name}'.`);
  };

  useEffect(() => {
    if (!autoSave || !isDirty || !activeProfile || typeof window === "undefined") return;
    const timer = setTimeout(() => {
      handleSave();
    }, 4000);
    return () => clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoSave, isDirty, config, activeProfile]);

  const handleReset = () => {
    if (typeof window === "undefined") return;
    const fresh = resetWorkspace(window.localStorage, storageKey, defaultWorkspace);
    setHistory(createHistory(fresh));
    setSelectedId("widget-invoices");
    setSelectedEmptyCell(null);
    setStatusMessage(t(fresh.locale, "status.reset"));
  };

  const handleUndo = () => setHistory((prev) => undoHistory(prev));
  const handleRedo = () => setHistory((prev) => redoHistory(prev));

  const handleResizePointerDown = (event, node, containerCols) => {
    event.preventDefault();
    event.stopPropagation();
    if (node.locked) {
      setStatusMessage(t(locale, "status.locked"));
      return;
    }
    const cardEl = event.currentTarget.parentElement;
    const gridEl = cardEl?.parentElement;
    const gridRect = gridEl?.getBoundingClientRect();
    if (!gridRect) return;

    resizeStateRef.current = {
      nodeId: node.id,
      startX: event.clientX,
      startY: event.clientY,
      startW: node.geometry?.w ?? 1,
      startH: node.geometry?.h ?? 1,
      colWidth: Math.max(60, gridRect.width / Math.max(1, containerCols)),
      rowHeight: 150,
    };

    const onMove = (moveEv) => {
      const st = resizeStateRef.current;
      if (!st) return;
      const deltaCols = Math.round((moveEv.clientX - st.startX) / st.colWidth);
      const deltaRows = Math.round((moveEv.clientY - st.startY) / st.rowHeight);
      if (deltaCols === 0 && deltaRows === 0) return;
      const nextW = Math.max(1, st.startW + deltaCols);
      const nextH = Math.max(1, st.startH + deltaRows);
      const res = resizeNodeSafe(config, st.nodeId, { w: nextW, h: nextH });
      if (res.ok) {
        setHistory((prev) => pushHistory(prev, res.config));
        st.startX = moveEv.clientX;
        st.startY = moveEv.clientY;
        st.startW = nextW;
        st.startH = nextH;
      } else {
        setStatusMessage(feedbackForReason(res.reason));
      }
    };

    const onUp = () => {
      resizeStateRef.current = null;
      window.removeEventListener("pointermove", onMove);
      window.removeEventListener("pointerup", onUp);
    };

    window.addEventListener("pointermove", onMove);
    window.addEventListener("pointerup", onUp);
  };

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
      if (selectedNode?.locked) {
        setStatusMessage(t(locale, "status.locked"));
        return;
      }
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

  const updateStyleField = (nodeId, field, value) => {
    commit(
      updateNode(config, nodeId, (node) => {
        const nextStyle = { ...(node.style ?? {}) };
        if (value === "" || value === undefined) delete nextStyle[field];
        else nextStyle[field] = value;
        return { ...node, style: nextStyle };
      })
    );
  };

  const targetContainerId =
    selectedEmptyCell?.containerId ??
    (selectedNode && (selectedNode.type === "grid" || selectedNode.type === "stack")
      ? selectedNode.id
      : config.root.id);

  const handleAddFromPalette = (componentId) => {
    const res = addWidgetToContainer(
      config,
      targetContainerId,
      componentId,
      registries,
      selectedEmptyCell?.containerId === targetContainerId ? selectedEmptyCell : null
    );
    if (!res.ok) {
      setStatusMessage(feedbackForReason(res.reason));
      return;
    }
    commit(res.config);
    setSelectedId(res.newId);
    setSelectedEmptyCell(null);
  };

  const handleAddContainer = (containerType) => {
    const res = addContainerNode(config, targetContainerId, containerType);
    if (!res.ok) {
      setStatusMessage(feedbackForReason(res.reason));
      return;
    }
    commit(res.config);
    setSelectedId(res.newId);
    setSelectedEmptyCell(null);
  };

  const isStack = config.root.type === "stack";
  const selectedDs = selectedNode?.dataSourceId ? registries.dataSources.get(selectedNode.dataSourceId) : null;
  const compatibleDsList = selectedNode?.type === "widget"
    ? getCompatibleDataSources(registries, selectedNode.componentId)
    : [];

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
          <ProfileManagerBar
            manager={pmManagerRef.current}
            hostContext={hostContext}
            activeProfile={activeProfile}
            isDirty={isDirty}
            locale={locale}
            autoSave={autoSave}
            refreshSignal={pmTick}
            onToggleAutoSave={setAutoSave}
            onSwitchProfile={handleSwitchProfile}
            onSaveCurrent={handleSave}
            onProfilesChanged={() => setPmTick((tick) => tick + 1)}
            onNotify={setStatusMessage}
          />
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
            onClick={() =>
              commit({
                ...config,
                root: { ...config.root, type: "grid", gridConfig: config.root.gridConfig ?? { cols: 3, rows: 2, gap: 14 } },
              })
            }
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
                  onClick={() => {
                    setSelectedId(node.id);
                    setSelectedEmptyCell(null);
                  }}
                >
                  <span>
                    {node.locked ? "🔒 " : ""}
                    {node.label || node.id}
                  </span>
                  <span className="uvd-tree-meta">{node.type}</span>
                </button>
              </li>
            ))}
          </ul>

          <div className="uvd-palette" aria-label={t(locale, "panel.palette")}>
            <h2 className="uvd-panel-title" style={{ marginBottom: 4 }}>
              {t(locale, "panel.palette")}
            </h2>
            {registries.components.list().map((comp) => (
              <button
                key={comp.id}
                type="button"
                className="uvd-palette-btn"
                data-uvd-palette-add={comp.id}
                onClick={() => handleAddFromPalette(comp.id)}
              >
                + {t(locale, comp.titleKey)}
              </button>
            ))}
            <button type="button" className="uvd-palette-btn" onClick={() => handleAddContainer("grid")}>
              {t(locale, "palette.addGrid")}
            </button>
            <button type="button" className="uvd-palette-btn" onClick={() => handleAddContainer("stack")}>
              {t(locale, "palette.addStack")}
            </button>
          </div>
        </aside>

        <main className="uvd-canvas-area" aria-label={t(locale, "panel.canvas")}>
          <div className={`uvd-canvas-frame viewport-${viewport}`}>
            {(() => {
              const renderLayoutNode = (node, parentType, parentCols = gridCols, inheritedClasses = []) => {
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
                  const emptyCells = childIsStack ? [] : getEmptyGridCells(node);
                  const inheritable = (node.styleClasses ?? []).filter((c) => c !== "uvd-root");
                  const containerStyle = buildNodeInlineStyle(
                    node.style,
                    childIsStack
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
                        }
                  );

                  return (
                    <div
                      key={node.id}
                      data-uvd-container-id={node.id}
                      data-uvd-container-type={node.type}
                      className={[
                        childIsStack ? "uvd-stack" : "uvd-grid",
                        parentType ? "uvd-container-box" : "",
                        parentType && selectedId === node.id ? "selected" : "",
                        ...buildStyleClasses(node, []),
                      ]
                        .filter(Boolean)
                        .join(" ")}
                      style={containerStyle}
                      onClick={(e) => {
                        if (parentType) {
                          e.stopPropagation();
                          setSelectedId(node.id);
                          setSelectedEmptyCell(null);
                        }
                      }}
                    >
                      {(node.children ?? []).map((child) =>
                        renderLayoutNode(child, node.type, containerCols, [...inheritedClasses, ...inheritable])
                      )}
                      {emptyCells.map((cell) => {
                        const cellKey = `${node.id}:${cell.x},${cell.y}`;
                        const isSelectedCell =
                          selectedEmptyCell?.containerId === node.id &&
                          selectedEmptyCell?.x === cell.x &&
                          selectedEmptyCell?.y === cell.y;
                        return (
                          <button
                            key={cellKey}
                            type="button"
                            data-uvd-empty-cell={`${cell.x},${cell.y}`}
                            className={`uvd-empty-cell ${isSelectedCell ? "selected" : ""} ${dragOverEmptyKey === cellKey ? "drag-over" : ""}`}
                            style={{ gridColumn: `${cell.x + 1} / span 1`, gridRow: `${cell.y + 1} / span 1` }}
                            onClick={(e) => {
                              e.stopPropagation();
                              setSelectedEmptyCell({ containerId: node.id, x: cell.x, y: cell.y });
                              setSelectedId(node.id);
                            }}
                            onDragOver={(e) => {
                              e.preventDefault();
                              e.stopPropagation();
                              setDragOverEmptyKey(cellKey);
                            }}
                            onDragLeave={() => setDragOverEmptyKey(null)}
                            onDrop={(e) => {
                              e.preventDefault();
                              e.stopPropagation();
                              setDragOverEmptyKey(null);
                              if (dragSourceId) {
                                const res = moveNodeToEmptyCell(config, dragSourceId, cell.x, cell.y);
                                if (res.ok) commit(res.config);
                                else setStatusMessage(feedbackForReason(res.reason));
                              }
                              setDragSourceId(null);
                            }}
                          >
                            + {t(locale, "palette.emptySlot")} ({cell.x},{cell.y})
                          </button>
                        );
                      })}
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
                  node.locked ? "locked" : "",
                  ...buildStyleClasses(node, inheritedClasses),
                ]
                  .filter(Boolean)
                  .join(" ");

                return (
                  <section
                    key={node.id}
                    data-uvd-node-id={node.id}
                    className={classes}
                    style={buildNodeInlineStyle(node.style, gridStyle)}
                    tabIndex={0}
                    draggable={!node.locked}
                    aria-label={node.label || node.id}
                    onClick={(e) => {
                      e.stopPropagation();
                      setSelectedId(node.id);
                      setSelectedEmptyCell(null);
                    }}
                    onDragStart={(e) => {
                      if (node.locked) {
                        e.preventDefault();
                        setStatusMessage(t(locale, "status.locked"));
                        return;
                      }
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
                        const swapped = moveNodeInList(config, dragSourceId, node.id);
                        if (swapped === config) setStatusMessage(t(locale, "status.invalidMove"));
                        else commit(swapped);
                      }
                      setDragSourceId(null);
                      setDragOverId(null);
                    }}
                  >
                    <div className="uvd-node-header">
                      <h3 className="uvd-node-title">{node.label || node.id}</h3>
                      <span className="uvd-tree-meta" style={{ display: "inline-flex", alignItems: "center", gap: 4 }}>
                        {node.locked && <span className="uvd-lock-badge">LOCKED</span>}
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
                    {isInGrid && !node.locked && (
                      <div
                        className="uvd-resize-handle"
                        data-uvd-resize-handle={node.id}
                        title={locale === "en" ? "Drag to resize" : "Povlecite za spremembo velikosti"}
                        onPointerDown={(e) => handleResizePointerDown(e, node, parentCols)}
                      />
                    )}
                  </section>
                );
              };

              return renderLayoutNode(config.root, null, gridCols, []);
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

              {selectedNode.type === "stack" && (
                <div className="uvd-field">
                  <label htmlFor="uvd-insp-dir">{t(locale, "inspector.direction")}</label>
                  <select
                    id="uvd-insp-dir"
                    className="uvd-select"
                    value={selectedNode.direction ?? "vertical"}
                    onChange={(e) => commit(updateNode(config, selectedNode.id, (n) => ({ ...n, direction: e.target.value })))}
                  >
                    <option value="vertical">vertical</option>
                    <option value="horizontal">horizontal</option>
                  </select>
                </div>
              )}

              {selectedNode.type === "widget" && (
                <>
                  <div className="uvd-field">
                    <label htmlFor="uvd-insp-comp">{t(locale, "inspector.component")}</label>
                    <select
                      id="uvd-insp-comp"
                      className="uvd-select"
                      value={selectedNode.componentId}
                      disabled={Boolean(selectedNode.locked)}
                      onChange={(e) => {
                        const res = switchWidgetType(config, selectedNode.id, e.target.value, registries);
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {registries.components.list().map((c) => (
                        <option key={c.id} value={c.id}>
                          {t(locale, c.titleKey)} ({c.id})
                        </option>
                      ))}
                    </select>
                  </div>

                  <div className="uvd-field">
                    <label htmlFor="uvd-insp-ds">{t(locale, "inspector.dataSource")}</label>
                    <select
                      id="uvd-insp-ds"
                      className="uvd-select"
                      value={selectedNode.dataSourceId ?? ""}
                      disabled={Boolean(selectedNode.locked)}
                      onChange={(e) => {
                        const res = switchWidgetDataSource(config, selectedNode.id, e.target.value, registries);
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {compatibleDsList.map((ds) => (
                        <option key={ds.id} value={ds.id}>
                          {t(locale, ds.labelKey)} ({ds.id})
                        </option>
                      ))}
                    </select>
                  </div>

                  {selectedNode.componentId === "uvd.chart" && (
                    <div className="uvd-field">
                      <label htmlFor="uvd-insp-chart-type">{t(locale, "inspector.chartType")}</label>
                      <select
                        id="uvd-insp-chart-type"
                        className="uvd-select"
                        value={selectedNode.props?.chartType ?? "bar"}
                        onChange={(e) =>
                          commit(
                            updateNode(config, selectedNode.id, (n) => ({
                              ...n,
                              props: { ...(n.props ?? {}), chartType: e.target.value },
                            }))
                          )
                        }
                      >
                        <option value="bar">Bar</option>
                        <option value="line">Line</option>
                      </select>
                    </div>
                  )}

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
                              disabled={Boolean(selectedNode.locked)}
                              min={axis === "x" || axis === "y" ? 0 : 1}
                              value={selectedNode.geometry[axis]}
                              onChange={(e) => {
                                const res = resizeNodeSafe(config, selectedNode.id, { [axis]: Number(e.target.value) });
                                if (res.ok) commit(res.config);
                                else setStatusMessage(feedbackForReason(res.reason));
                              }}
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
                          max={selectedDs?.maxLimit ?? 100}
                          className="uvd-input"
                          value={selectedNode.props?.limit ?? 10}
                          onChange={(e) => {
                            const val = Math.max(1, Math.min(selectedDs?.maxLimit ?? 100, Number(e.target.value) || 1));
                            commit(updateNode(config, selectedNode.id, (n) => ({ ...n, props: { ...(n.props ?? {}), limit: val } })));
                          }}
                        />
                      </div>

                      <div className="uvd-field">
                        <label>{t(locale, "inspector.columns")}</label>
                        <div className="uvd-checkbox-grid">
                          {(selectedDs?.columns ?? []).map((col) => {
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

                  <div className="uvd-section-divider">
                    <div className="uvd-panel-title" style={{ marginBottom: 6 }}>
                      {t(locale, "inspector.style")}
                    </div>
                    <div className="uvd-color-row" style={{ marginBottom: 8 }}>
                      <label className="uvd-field" style={{ marginBottom: 0 }}>
                        <span>{t(locale, "inspector.bgColor")}</span>
                        <input
                          type="color"
                          id="uvd-insp-bg"
                          className="uvd-color-input"
                          value={selectedNode.style?.backgroundColor || "#0d1b2b"}
                          onChange={(e) => updateStyleField(selectedNode.id, "backgroundColor", e.target.value)}
                        />
                      </label>
                      <label className="uvd-field" style={{ marginBottom: 0 }}>
                        <span>{t(locale, "inspector.textColor")}</span>
                        <input
                          type="color"
                          id="uvd-insp-fg"
                          className="uvd-color-input"
                          value={selectedNode.style?.textColor || "#f4f8ff"}
                          onChange={(e) => updateStyleField(selectedNode.id, "textColor", e.target.value)}
                        />
                      </label>
                      <label className="uvd-field" style={{ marginBottom: 0 }}>
                        <span>{t(locale, "inspector.borderColor")}</span>
                        <input
                          type="color"
                          id="uvd-insp-border"
                          className="uvd-color-input"
                          value={selectedNode.style?.borderColor || "#1c3147"}
                          onChange={(e) => updateStyleField(selectedNode.id, "borderColor", e.target.value)}
                        />
                      </label>
                    </div>

                    <div className="uvd-geom-grid">
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-font">{t(locale, "inspector.fontSize")}</label>
                        <select
                          id="uvd-insp-font"
                          className="uvd-select"
                          value={selectedNode.style?.fontSize ?? "md"}
                          onChange={(e) => updateStyleField(selectedNode.id, "fontSize", e.target.value)}
                        >
                          <option value="sm">sm</option>
                          <option value="md">md</option>
                          <option value="lg">lg</option>
                          <option value="xl">xl</option>
                        </select>
                      </div>
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-align">{t(locale, "inspector.textAlign")}</label>
                        <select
                          id="uvd-insp-align"
                          className="uvd-select"
                          value={selectedNode.style?.textAlign ?? "left"}
                          onChange={(e) => updateStyleField(selectedNode.id, "textAlign", e.target.value)}
                        >
                          <option value="left">left</option>
                          <option value="center">center</option>
                          <option value="right">right</option>
                        </select>
                      </div>
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-pad">{t(locale, "inspector.padding")}</label>
                        <select
                          id="uvd-insp-pad"
                          className="uvd-select"
                          value={selectedNode.style?.padding ?? "md"}
                          onChange={(e) => updateStyleField(selectedNode.id, "padding", e.target.value)}
                        >
                          <option value="none">none</option>
                          <option value="sm">sm</option>
                          <option value="md">md</option>
                          <option value="lg">lg</option>
                        </select>
                      </div>
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-accent">{t(locale, "inspector.accent")}</label>
                        <select
                          id="uvd-insp-accent"
                          className="uvd-select"
                          value={selectedNode.style?.accent ?? "none"}
                          onChange={(e) => updateStyleField(selectedNode.id, "accent", e.target.value)}
                        >
                          <option value="none">none</option>
                          <option value="teal">teal</option>
                          <option value="blue">blue</option>
                          <option value="violet">violet</option>
                          <option value="warn">warn</option>
                          <option value="danger">danger</option>
                          <option value="ok">ok</option>
                        </select>
                      </div>
                    </div>
                  </div>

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

                  <div className="uvd-section-divider">
                    <label style={{ display: "flex", alignItems: "center", gap: 6, fontSize: 12, marginBottom: 6 }}>
                      <input
                        id="uvd-insp-lock"
                        type="checkbox"
                        checked={Boolean(selectedNode.locked)}
                        onChange={(e) =>
                          commit(setNodeLock(config, selectedNode.id, e.target.checked, selectedNode.lockReason || "Zaščiten gradnik"))
                        }
                      />
                      {t(locale, "inspector.lock")}
                    </label>
                    {selectedNode.locked && (
                      <div className="uvd-field">
                        <label htmlFor="uvd-insp-lock-reason">{t(locale, "inspector.lockReason")}</label>
                        <input
                          id="uvd-insp-lock-reason"
                          className="uvd-input"
                          value={selectedNode.lockReason ?? ""}
                          onChange={(e) => commit(setNodeLock(config, selectedNode.id, true, e.target.value))}
                        />
                      </div>
                    )}
                  </div>

                  {containers.length > 1 && (
                    <div className="uvd-field">
                      <label htmlFor="uvd-insp-move-container">{t(locale, "inspector.moveContainer")}</label>
                      <select
                        id="uvd-insp-move-container"
                        className="uvd-select"
                        defaultValue=""
                        onChange={(e) => {
                          if (!e.target.value) return;
                          const res = moveNodeToContainer(config, selectedNode.id, e.target.value);
                          if (res.ok) commit(res.config);
                          else setStatusMessage(feedbackForReason(res.reason));
                          e.target.value = "";
                        }}
                      >
                        <option value="">—</option>
                        {containers.map((c) => (
                          <option key={c.id} value={c.id}>
                            {c.label || c.id} ({c.type})
                          </option>
                        ))}
                      </select>
                    </div>
                  )}

                  <div className="uvd-inspector-actions">
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = resizeNodeSafe(config, selectedNode.id, { w: (selectedNode.geometry?.w ?? 1) + 1 });
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {t(locale, "inspector.mergeRight")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = resizeNodeSafe(config, selectedNode.id, { h: (selectedNode.geometry?.h ?? 1) + 1 });
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {t(locale, "inspector.mergeDown")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = resizeNodeSafe(config, selectedNode.id, { w: Math.max(1, (selectedNode.geometry?.w ?? 1) - 1) });
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {t(locale, "inspector.shrinkW")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = resizeNodeSafe(config, selectedNode.id, { h: Math.max(1, (selectedNode.geometry?.h ?? 1) - 1) });
                        if (res.ok) commit(res.config);
                        else setStatusMessage(feedbackForReason(res.reason));
                      }}
                    >
                      {t(locale, "inspector.shrinkH")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn"
                      onClick={() => {
                        const res = duplicateNode(config, selectedNode.id);
                        if (res.ok) {
                          commit(res.config);
                          setSelectedId(res.newId);
                        } else {
                          setStatusMessage(feedbackForReason(res.reason));
                        }
                      }}
                    >
                      {t(locale, "inspector.duplicate")}
                    </button>
                    <button
                      type="button"
                      className="uvd-btn danger"
                      disabled={Boolean(selectedNode.locked)}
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
