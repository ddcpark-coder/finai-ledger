"use client";

import { useEffect, useMemo, useState } from "react";
import "../../finai-design-tokens.css";
import "../uvd-studio.css";
import { createDefaultWorkspace, updateGridDimensions } from "../core/defaults.mjs";
import { createMockDataAdapter } from "../core/mockDataAdapter.mjs";
import { diffConfigs } from "../sp02/versioning.mjs";
import { createSampleSp03Containers, SP03_CONTAINER_TYPES } from "./containerAdapters.mjs";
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
} from "./studioModels.mjs";
import { discoverWebComponents } from "./interactions.mjs";

const SAMPLE_MANIFESTS = [
  { id: "web.kpi.margin", category: "kpi", title: "Bruto marža (predlog)" },
  { id: "web.table.vat", category: "table", title: "DDV rekapitulacija (predlog)", supportedDataSources: ["finai.demo.invoices"] },
  { id: "unsafe.exec", category: "kpi", title: "Neveljaven", script: "alert(1)" },
];

export default function AdvancedDesigner() {
  const adapter = useMemo(() => createMockDataAdapter(), []);
  const sampleContainers = useMemo(() => createSampleSp03Containers(), []);
  const baseConfig = useMemo(() => createDefaultWorkspace(), []);
  const modifiedConfig = useMemo(() => updateGridDimensions(baseConfig, 4, 3), [baseConfig]);
  const visualDiff = useMemo(() => diffConfigs(baseConfig, modifiedConfig), [baseConfig, modifiedConfig]);
  const invoiceRows = useMemo(() => adapter.query("finai.demo.invoices", { limit: 35 }).items, [adapter]);
  const pivotRows = useMemo(() => computePivotSummary(invoiceRows, "status", "amount"), [invoiceRows]);

  const [theme, setTheme] = useState("dark");
  const [locale, setLocale] = useState("sl");
  const [activeTab, setActiveTab] = useState("containers");
  const [activeContainer, setActiveContainer] = useState("flex");
  const [activeInnerTab, setActiveInnerTab] = useState(0);
  const [navItems, setNavItems] = useState(() => createDefaultNavigation());
  const [newNavLabel, setNewNavLabel] = useState("");
  const [formSchema, setFormSchema] = useState(() => createDefaultFormSchema());
  const [newFieldName, setNewFieldName] = useState("");
  const [screens, setScreens] = useState(() => createDefaultScreens());
  const [activeScreenId, setActiveScreenId] = useState("screen-main");
  const [newScreenTitle, setNewScreenTitle] = useState("");
  const [discoveryResult, setDiscoveryResult] = useState(null);
  const [paletteOpen, setPaletteOpen] = useState(false);
  const [paletteQuery, setPaletteQuery] = useState("");

  useEffect(() => {
    const onKeyDown = (e) => {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === "k") {
        e.preventDefault();
        setPaletteOpen((prev) => !prev);
        setPaletteQuery("");
      } else if (e.key === "Escape") {
        setPaletteOpen(false);
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, []);

  const commands = [
    { id: "cmd-containers", label: locale === "en" ? "Open Containers (flex/split/dock/tabs)" : "Odpri vsebnike (flex/split/dock/tabs)", run: () => setActiveTab("containers") },
    { id: "cmd-nav", label: locale === "en" ? "Open Menu & Navigation Editor" : "Odpri urejevalnik menijev", run: () => setActiveTab("navigation") },
    { id: "cmd-form", label: locale === "en" ? "Open Form Designer" : "Odpri oblikovalnik obrazcev", run: () => setActiveTab("forms") },
    { id: "cmd-analyst", label: locale === "en" ? "Open Analyst Mode" : "Odpri Analyst način", run: () => setActiveTab("analyst") },
    { id: "cmd-discovery", label: locale === "en" ? "Run Discovery Engine" : "Zaženi Discovery Engine", run: () => { setDiscoveryResult(discoverWebComponents(SAMPLE_MANIFESTS)); setActiveTab("discovery"); } },
    { id: "cmd-diff", label: locale === "en" ? "Open Visual Diff" : "Odpri vizualno primerjavo (Diff)", run: () => setActiveTab("diff") },
    { id: "cmd-theme", label: locale === "en" ? "Toggle Light/Dark Theme" : "Preklopi svetlo/temno temo", run: () => setTheme((prev) => (prev === "dark" ? "light" : "dark")) },
  ];

  const filteredCommands = commands.filter((c) =>
    c.label.toLowerCase().includes(paletteQuery.trim().toLowerCase())
  );

  const renderExtendedContainer = () => {
    const def = sampleContainers[activeContainer];
    if (!def) return null;

    if (activeContainer === "flex") {
      return (
        <div data-uvd-sp03-container="flex" style={{ display: "flex", gap: 12, flexWrap: "wrap" }}>
          {def.children.map((c) => (
            <div key={c.id} className="uvd-node-card" style={{ flex: "1 1 200px" }}>
              <strong>{c.label}</strong>
              <div className="uvd-kpi-value">{c.props.value}</div>
              <div className="uvd-subtitle">{c.props.subtitle}</div>
            </div>
          ))}
        </div>
      );
    }

    if (activeContainer === "split") {
      return (
        <div data-uvd-sp03-container="split" style={{ display: "grid", gridTemplateColumns: "1fr 1.6fr", gap: 12 }}>
          {def.children.map((c) => (
            <div key={c.id} className="uvd-node-card">
              <strong>{c.label}</strong>
              <div className="uvd-badge ok">{c.props.text}</div>
            </div>
          ))}
        </div>
      );
    }

    if (activeContainer === "dock") {
      return (
        <div data-uvd-sp03-container="dock" style={{ display: "flex", flexDirection: "column", gap: 10 }}>
          <div className="uvd-node-card uvd-accent-teal">
            <strong>{def.children[0].label}</strong> — {def.children[0].props.text}
          </div>
          <div className="uvd-node-card" style={{ minHeight: 120 }}>
            <strong>{def.children[1].label}</strong>
            <div className="uvd-kpi-value">{def.children[1].props.value}</div>
            <div className="uvd-subtitle">{def.children[1].props.subtitle}</div>
          </div>
        </div>
      );
    }

    if (activeContainer === "tabs") {
      return (
        <div data-uvd-sp03-container="tabs" className="uvd-node-card">
          <div role="tablist" style={{ display: "flex", gap: 8 }}>
            {def.children.map((c, idx) => (
              <button
                key={c.id}
                type="button"
                role="tab"
                aria-selected={activeInnerTab === idx}
                className={`uvd-btn ${activeInnerTab === idx ? "active" : ""}`}
                onClick={() => setActiveInnerTab(idx)}
              >
                {c.label}
              </button>
            ))}
          </div>
          <div role="tabpanel" style={{ paddingTop: 10 }}>
            <div className="uvd-kpi-value">{def.children[activeInnerTab]?.props?.value}</div>
            <div className="uvd-subtitle">{def.children[activeInnerTab]?.props?.subtitle}</div>
          </div>
        </div>
      );
    }

    return (
      <div
        data-uvd-sp03-container="bounded-absolute"
        className="uvd-node-card"
        style={{ position: "relative", height: 220, overflow: "hidden" }}
      >
        {def.children.map((c) => (
          <div
            key={c.id}
            className="uvd-node-card uvd-accent-blue"
            style={{
              position: "absolute",
              left: c.geometry.x,
              top: c.geometry.y,
              width: c.geometry.w,
              height: c.geometry.h,
            }}
          >
            <strong>{c.label}</strong>
            <div className="uvd-kpi-value">{c.props.value}</div>
            <div className="uvd-subtitle">{c.props.subtitle}</div>
          </div>
        ))}
      </div>
    );
  };

  return (
    <div className={`app uvd-shell ${theme === "light" ? "light" : ""}`} data-uvd-theme={theme}>
      <header className="uvd-toolbar">
        <div className="uvd-brand">
          <div className="uvd-brand-row">
            <h1>FinAI Visual Designer V4.1 · VD-SP03</h1>
            <span className="uvd-badge">DEMO / SINTETIČNI PODATKI</span>
          </div>
          <div className="uvd-subtitle">
            {locale === "en"
              ? "Extended containers · Forms · Menus · Screens · Analyst · Discovery · Visual Diff"
              : "Razširjeni vsebniki · Obrazci · Meniji · Zasloni · Analyst · Discovery · Visual Diff"}
          </div>
        </div>

        <div className="uvd-controls">
          <button
            type="button"
            className="uvd-btn"
            onClick={() => { setPaletteOpen(true); setPaletteQuery(""); }}
            data-uvd-cmd-open
          >
            Ctrl+K
          </button>
          <button
            type="button"
            className="uvd-btn"
            onClick={() => setTheme((prev) => (prev === "dark" ? "light" : "dark"))}
          >
            {theme === "dark" ? (locale === "en" ? "Light" : "Svetla") : (locale === "en" ? "Dark" : "Temna")}
          </button>
          <button
            type="button"
            className="uvd-btn"
            onClick={() => setLocale((prev) => (prev === "sl" ? "en" : "sl"))}
          >
            {locale === "sl" ? "EN" : "SL"}
          </button>
        </div>
      </header>

      <div className="uvd-workbench" style={{ gridTemplateColumns: "240px 1fr" }}>
        <aside className="uvd-sidebar" aria-label="VD-SP03 Navigacija">
          <h2 className="uvd-panel-title">VD-SP03 moduli</h2>
          <ul className="uvd-tree-list">
            {[
              ["containers", locale === "en" ? "Extended containers" : "Vsebniki (Flex/Split/Dock/Tabs)"],
              ["navigation", locale === "en" ? "Menu & Navigation" : "Meniji in navigacija"],
              ["forms", locale === "en" ? "Form Designer" : "Oblikovalnik obrazcev"],
              ["screens", locale === "en" ? "Screen Designer" : "Oblikovalnik zaslonov"],
              ["analyst", locale === "en" ? "Analyst Mode" : "Analyst način (Pivot)"],
              ["discovery", "Discovery Engine"],
              ["diff", locale === "en" ? "Visual Diff" : "Vizualni Diff"],
            ].map(([id, label]) => (
              <li key={id}>
                <button
                  type="button"
                  data-uvd-sp03-tab={id}
                  className={`uvd-tree-btn ${activeTab === id ? "selected" : ""}`}
                  onClick={() => {
                    setActiveTab(id);
                    if (id === "discovery" && !discoveryResult) {
                      setDiscoveryResult(discoverWebComponents(SAMPLE_MANIFESTS));
                    }
                  }}
                >
                  <span>{label}</span>
                </button>
              </li>
            ))}
          </ul>
        </aside>

        <main className="uvd-canvas-area" style={{ alignItems: "stretch" }}>
          {activeTab === "containers" && (
            <div style={{ display: "flex", flexDirection: "column", gap: 12 }}>
              <div className="uvd-controls">
                {SP03_CONTAINER_TYPES.filter((c) => c !== "grid" && c !== "stack").map((cType) => (
                  <button
                    key={cType}
                    type="button"
                    data-uvd-select-container={cType}
                    className={`uvd-btn ${activeContainer === cType ? "active" : ""}`}
                    onClick={() => setActiveContainer(cType)}
                  >
                    {cType}
                  </button>
                ))}
              </div>
              {renderExtendedContainer()}
            </div>
          )}

          {activeTab === "navigation" && (
            <div className="uvd-node-card">
              <h2 className="uvd-panel-title">{locale === "en" ? "Menu & Navigation Editor" : "Urejevalnik menijev in navigacije"}</h2>
              <div className="uvd-controls" style={{ marginBottom: 10 }}>
                <input
                  className="uvd-input"
                  placeholder={locale === "en" ? "New menu item..." : "Nov menijski element..."}
                  value={newNavLabel}
                  onChange={(e) => setNewNavLabel(e.target.value)}
                />
                <button
                  type="button"
                  className="uvd-btn primary"
                  onClick={() => {
                    if (!newNavLabel.trim()) return;
                    setNavItems((prev) =>
                      addMenuItem(prev, {
                        id: `nav-${prev.length + 1}`,
                        labelSl: newNavLabel.trim(),
                        targetScreenId: "screen-main",
                      })
                    );
                    setNewNavLabel("");
                  }}
                >
                  + {locale === "en" ? "Add" : "Dodaj"}
                </button>
              </div>
              <ul className="uvd-alerts-list">
                {navItems.map((item) => (
                  <li key={item.id} className="uvd-alert-item" style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                    <span style={{ opacity: item.visible ? 1 : 0.45 }}>
                      {locale === "en" ? item.labelEn : item.labelSl} ({item.targetScreenId})
                    </span>
                    <div className="uvd-controls">
                      <button type="button" className="uvd-btn" onClick={() => setNavItems((p) => moveMenuItem(p, item.id, "up"))}>↑</button>
                      <button type="button" className="uvd-btn" onClick={() => setNavItems((p) => moveMenuItem(p, item.id, "down"))}>↓</button>
                      <button type="button" className="uvd-btn" onClick={() => setNavItems((p) => toggleMenuItemVisibility(p, item.id))}>
                        {item.visible ? "Skrij" : "Prikaži"}
                      </button>
                    </div>
                  </li>
                ))}
              </ul>
            </div>
          )}

          {activeTab === "forms" && (
            <div className="uvd-node-card">
              <h2 className="uvd-panel-title">{locale === "en" ? formSchema.titleEn : formSchema.titleSl}</h2>
              <div className="uvd-controls" style={{ marginBottom: 10 }}>
                <input
                  className="uvd-input"
                  placeholder={locale === "en" ? "Field name..." : "Ime novega polja..."}
                  value={newFieldName}
                  onChange={(e) => setNewFieldName(e.target.value)}
                />
                <button
                  type="button"
                  className="uvd-btn primary"
                  onClick={() => {
                    if (!newFieldName.trim()) return;
                    setFormSchema((prev) =>
                      addFormField(prev, {
                        name: newFieldName.trim().toLowerCase().replace(/[^a-z0-9_]/g, "_"),
                        labelSl: newFieldName.trim(),
                        type: "text",
                      })
                    );
                    setNewFieldName("");
                  }}
                >
                  + {locale === "en" ? "Add field" : "Dodaj polje"}
                </button>
              </div>
              <div className="uvd-geom-grid">
                {formSchema.fields.map((f) => (
                  <div key={f.id} className="uvd-field">
                    <label>{locale === "en" ? f.labelEn : f.labelSl} ({f.type})</label>
                    <input className="uvd-input" type={f.type === "number" ? "number" : f.type === "date" ? "date" : "text"} placeholder={f.name} />
                  </div>
                ))}
              </div>
            </div>
          )}

          {activeTab === "screens" && (
            <div className="uvd-node-card">
              <h2 className="uvd-panel-title">{locale === "en" ? "Screen Designer" : "Oblikovalnik zaslonov"}</h2>
              <div className="uvd-controls" style={{ marginBottom: 10 }}>
                <input
                  className="uvd-input"
                  placeholder={locale === "en" ? "New screen title..." : "Naslov novega zaslona..."}
                  value={newScreenTitle}
                  onChange={(e) => setNewScreenTitle(e.target.value)}
                />
                <button
                  type="button"
                  className="uvd-btn primary"
                  onClick={() => {
                    if (!newScreenTitle.trim()) return;
                    const id = `screen-${screens.length + 1}`;
                    setScreens((prev) => createScreen(prev, { id, titleSl: newScreenTitle.trim(), containerType: "flex" }));
                    setActiveScreenId(id);
                    setNewScreenTitle("");
                  }}
                >
                  + {locale === "en" ? "Create screen" : "Nov zaslon"}
                </button>
              </div>
              <div className="uvd-controls">
                {screens.map((s) => (
                  <button
                    key={s.id}
                    type="button"
                    className={`uvd-btn ${activeScreenId === s.id ? "active" : ""}`}
                    onClick={() => setActiveScreenId(s.id)}
                  >
                    {locale === "en" ? s.titleEn : s.titleSl} ({s.containerType})
                  </button>
                ))}
              </div>
            </div>
          )}

          {activeTab === "analyst" && (
            <div className="uvd-node-card" data-uvd-analyst-view>
              <h2 className="uvd-panel-title">{locale === "en" ? "Analyst Mode — Synthetic Invoice Pivot" : "Analyst način — Pivot sintetičnih računov"}</h2>
              <table className="uvd-table">
                <thead>
                  <tr>
                    <th>Status</th>
                    <th>{locale === "en" ? "Count" : "Število"}</th>
                    <th>{locale === "en" ? "Total (EUR)" : "Skupaj (EUR)"}</th>
                  </tr>
                </thead>
                <tbody>
                  {pivotRows.map((row) => (
                    <tr key={row.key}>
                      <td>{row.key}</td>
                      <td>{row.count}</td>
                      <td>{row.total.toLocaleString("sl-SI", { minimumFractionDigits: 2 })} €</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}

          {activeTab === "discovery" && (
            <div className="uvd-node-card" data-uvd-discovery-view>
              <h2 className="uvd-panel-title">Web Component Discovery Engine (explicit approval only)</h2>
              <ul className="uvd-alerts-list" style={{ marginBottom: 10 }}>
                {(discoveryResult?.proposals ?? []).map((p) => (
                  <li key={p.id} className="uvd-alert-item ok">
                    PREDLOG: <strong>{p.id}</strong> ({p.category}) — {p.title} [{p.status}]
                  </li>
                ))}
                {(discoveryResult?.rejected ?? []).map((r, idx) => (
                  <li key={idx} className="uvd-alert-item danger">
                    ZAVRNJENO: <strong>{r.id || "—"}</strong> ({r.reason})
                  </li>
                ))}
              </ul>
            </div>
          )}

          {activeTab === "diff" && (
            <div className="uvd-node-card" data-uvd-diff-view>
              <h2 className="uvd-panel-title">{locale === "en" ? "Visual Diff (3×2 vs 4×3)" : "Vizualna primerjava (3×2 vs 4×3)"}</h2>
              <ul className="uvd-alerts-list">
                {visualDiff.map((c, idx) => (
                  <li key={idx} className="uvd-alert-item warn">
                    <strong>{c.type.toUpperCase()}</strong> <code>{c.path}</code>: {JSON.stringify(c.before)} → {JSON.stringify(c.after)}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </main>
      </div>

      {paletteOpen && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label="Command Palette"
          data-uvd-cmd-palette
          style={{
            position: "fixed",
            inset: 0,
            background: "rgba(0,0,0,0.55)",
            display: "flex",
            alignItems: "flex-start",
            justifyContent: "center",
            paddingTop: 90,
            zIndex: 1000,
          }}
          onClick={() => setPaletteOpen(false)}
        >
          <div className="uvd-node-card" style={{ width: "min(480px, 92vw)" }} onClick={(e) => e.stopPropagation()}>
            <input
              autoFocus
              className="uvd-input"
              placeholder={locale === "en" ? "Type a command..." : "Vpišite ukaz..."}
              value={paletteQuery}
              onChange={(e) => setPaletteQuery(e.target.value)}
            />
            <ul className="uvd-tree-list" style={{ marginTop: 8 }}>
              {filteredCommands.map((cmd) => (
                <li key={cmd.id}>
                  <button
                    type="button"
                    className="uvd-tree-btn"
                    onClick={() => {
                      cmd.run();
                      setPaletteOpen(false);
                    }}
                  >
                    <span>{cmd.label}</span>
                  </button>
                </li>
              ))}
            </ul>
          </div>
        </div>
      )}
    </div>
  );
}
