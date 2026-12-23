"use client";

import { useEffect, useRef, useState } from "react";
import "../../finai-design-tokens.css";
import "../uvd-studio.css";
import { createUniversalProjectManager } from "./projectManager.mjs";
import { analyzeReactSource, proposeContractsFromAnalysis } from "./componentDiscovery.mjs";
import { SUPPORTED_PLATFORMS } from "./projectRegistry.mjs";

const SAMPLE_SNIPPET = `export function SyntheticOrdersCard({ title, dense }) {
  return <section data-uvd-screen="syn.orders"><div data-uvd-slot="syn.orders.table" /></section>;
}`;

export default function ProjectManagerPanel() {
  const pmRef = useRef(null);
  if (!pmRef.current) pmRef.current = createUniversalProjectManager();

  const [theme, setTheme] = useState("dark");
  const [locale, setLocale] = useState("sl");
  const [projects, setProjects] = useState([]);
  const [selectedId, setSelectedId] = useState("finai-ledger");
  const [newId, setNewId] = useState("");
  const [newName, setNewName] = useState("");
  const [newPlatform, setNewPlatform] = useState("WEB");
  const [sourceCode, setSourceCode] = useState(SAMPLE_SNIPPET);
  const [proposals, setProposals] = useState(null);
  const [bundleJson, setBundleJson] = useState("");
  const [status, setStatus] = useState("");

  const isEn = locale === "en";

  useEffect(() => {
    if (typeof window !== "undefined") {
      pmRef.current = createUniversalProjectManager({ storage: window.localStorage });
    }
    setProjects(pmRef.current.listProjects());
  }, []);

  const refresh = () => setProjects(pmRef.current.listProjects());
  const selected = projects.find((p) => p.id === selectedId) ?? projects[0] ?? null;

  const handleRegister = () => {
    const res = pmRef.current.registerSyntheticProject({
      id: newId,
      name: newName || newId,
      platforms: [newPlatform],
      adapterId: newPlatform === "Windows" ? "adapter.synthetic.winforms.v1" : "adapter.synthetic.web.v1",
    });
    if (res.ok) {
      setSelectedId(res.project.id);
      setNewId("");
      setNewName("");
      refresh();
      setStatus(isEn ? `Registered synthetic project '${res.project.id}'.` : `Registriran sintetični projekt '${res.project.id}'.`);
    } else {
      setStatus(`Napaka: ${res.reason}`);
    }
  };

  const handleAnalyze = () => {
    const analysis = analyzeReactSource(sourceCode, { platform: newPlatform, filePath: "Sample.jsx" });
    const contracts = proposeContractsFromAnalysis(analysis);
    setProposals({ analysis, contracts });
    setStatus(
      isEn
        ? `Analyzed ${analysis.components.length} component(s), proposed ${contracts.length} contract(s).`
        : `Analiziranih komponent: ${analysis.components.length}, predlaganih pogodb: ${contracts.length}.`
    );
  };

  const handleExport = () => {
    if (!selected) return;
    const res = pmRef.current.exportProjectBundle(selected.id);
    if (res.ok) {
      setBundleJson(res.bundleJson);
      setStatus(isEn ? `Exported bundle for '${selected.id}'.` : `Izvožen projektni paket za '${selected.id}'.`);
    }
  };

  return (
    <div className={`app uvd-shell ${theme === "light" ? "light" : ""}`} data-uvd-theme={theme}>
      <header className="uvd-toolbar">
        <div className="uvd-brand">
          <div className="uvd-brand-row">
            <h1>FinAI UVD RC04 — Universal Project Manager</h1>
            <span className="uvd-badge">MULTI-PROJECT · SANDBOX</span>
          </div>
          <div className="uvd-subtitle">
            {isEn
              ? "Universal Project Registry · Adapter SDK · Read-Only React/TS Discovery · Isolated Project Profiles"
              : "Univerzalni register projektov · Adapter SDK · Read-only React/TS analiza · Izolirani projektni profili"}
          </div>
        </div>
        <div className="uvd-controls">
          <a className="uvd-btn" href="/uvd/implementation/">{isEn ? "Implementation Center" : "Center implementacije"}</a>
          <a className="uvd-btn" href="/uvd/">{isEn ? "Studio" : "Studio"}</a>
          <button type="button" className="uvd-btn" onClick={() => setTheme((t) => (t === "dark" ? "light" : "dark"))}>
            {theme === "dark" ? (isEn ? "Light" : "Svetla") : (isEn ? "Dark" : "Temna")}
          </button>
          <button type="button" className="uvd-btn" onClick={() => setLocale((l) => (l === "sl" ? "en" : "sl"))}>
            {locale === "sl" ? "EN" : "SL"}
          </button>
        </div>
      </header>

      <main className="uvd-canvas-area" style={{ alignItems: "stretch", maxWidth: 1120, margin: "0 auto", width: "100%", boxSizing: "border-box" }}>
        {status && <div className="uvd-alert-item ok" data-uvd-rc04-status style={{ flexShrink: 0 }}>{status}</div>}

        <div className="uvd-node-card" style={{ gap: 10, flexShrink: 0, cursor: "default", boxSizing: "border-box", width: "100%" }}>
          <h2 className="uvd-panel-title">{isEn ? "1. Registered Projects (Isolated Sandboxes)" : "1. Registrirani projekti (izolirani peskovniki)"}</h2>
          <div className="uvd-controls" style={{ flexWrap: "wrap" }}>
            {projects.map((p) => (
              <button
                key={p.id}
                type="button"
                data-uvd-project-item={p.id}
                className={`uvd-btn ${p.id === selectedId ? "active" : ""}`}
                onClick={() => setSelectedId(p.id)}
              >
                {p.name} ({p.platforms.join("/")})
              </button>
            ))}
          </div>
          {selected && (
            <div className="uvd-alert-item">
              <strong>{selected.id}</strong> · {isEn ? "Schema" : "Shema"}: <code>{selected.configSchemaVersion}</code> · Adapter: <code>{selected.adapterId}</code> · Auto-deploy: <code>{String(selected.allowAutoDeploy)}</code>
            </div>
          )}
          <div className="uvd-geom-grid" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(180px, 1fr))", gap: 8 }}>
            <input className="uvd-input" aria-label={isEn ? "New synthetic project ID" : "ID novega sintetičnega projekta"} data-uvd-rc04-new-id placeholder="synthetic-nova-app" value={newId} onChange={(e) => setNewId(e.target.value)} />
            <input className="uvd-input" aria-label={isEn ? "Display name" : "Ime projekta"} data-uvd-rc04-new-name placeholder={isEn ? "Display name" : "Ime projekta"} value={newName} onChange={(e) => setNewName(e.target.value)} />
            <select className="uvd-select" aria-label={isEn ? "Target platform" : "Ciljna platforma"} value={newPlatform} onChange={(e) => setNewPlatform(e.target.value)}>
              {SUPPORTED_PLATFORMS.map((pl) => <option key={pl} value={pl}>{pl}</option>)}
            </select>
            <button type="button" className="uvd-btn primary" data-uvd-rc04-register onClick={handleRegister}>
              {isEn ? "Register synthetic project" : "Registriraj sintetični projekt"}
            </button>
          </div>
        </div>

        <div className="uvd-node-card" style={{ gap: 12, flexShrink: 0, cursor: "default", boxSizing: "border-box", width: "100%" }}>
          <h2 className="uvd-panel-title">{isEn ? "2. Read-Only React/TS Discovery & Contract Proposals" : "2. Read-only React/TS odkrivanje in predlogi pogodb"}</h2>
          <textarea
            className="uvd-input"
            aria-label={isEn ? "React/TS source snippet for read-only analysis" : "Izvorna koda React/TS za read-only analizo"}
            rows={4}
            value={sourceCode}
            onChange={(e) => setSourceCode(e.target.value)}
            style={{ fontFamily: "monospace", width: "100%", display: "block", boxSizing: "border-box", minHeight: 92, flexShrink: 0, resize: "vertical" }}
          />
          <div className="uvd-controls" style={{ position: "relative", zIndex: 1, flexShrink: 0, marginTop: 4 }}>
            <button type="button" className="uvd-btn primary" data-uvd-rc04-analyze onClick={handleAnalyze}>
              {isEn ? "Analyze & propose contracts" : "Analiziraj in predlagaj pogodbe"}
            </button>
            <button type="button" className="uvd-btn" onClick={handleExport}>
              {isEn ? "Export project bundle" : "Izvozi projektni paket"}
            </button>
          </div>
          {proposals && (
            <div className="uvd-alert-item ok" data-uvd-rc04-proposals style={{ flexShrink: 0 }}>
              {isEn ? "Detected slots" : "Odkrite reže"}: <code>{proposals.analysis.slots.join(", ") || "—"}</code> · {isEn ? "Contracts" : "Pogodbe"}: <strong>{proposals.contracts.length}</strong>
            </div>
          )}
          {bundleJson && (
            <textarea
              className="uvd-input"
              aria-label={isEn ? "Exported project bundle JSON" : "Izvoženi projektni paket JSON"}
              rows={6}
              readOnly
              value={bundleJson}
              style={{ fontFamily: "monospace", width: "100%", display: "block", boxSizing: "border-box", minHeight: 120, flexShrink: 0, resize: "vertical" }}
            />
          )}
        </div>
      </main>
    </div>
  );
}
