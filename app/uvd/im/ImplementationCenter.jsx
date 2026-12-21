"use client";

import { useEffect, useMemo, useRef, useState } from "react";
import "../../finai-design-tokens.css";
import "../uvd-studio.css";
import { createDefaultRegistries } from "../core/registries.mjs";
import { createVerifiedHostContext } from "../sp02/profiles.mjs";
import { createProfileManager } from "../pm/profileManager.mjs";
import { createImplementationEngine, IMPLEMENTATION_TARGETS } from "./implementationEngine.mjs";
import { getFinaiTrustedLocks } from "./systemLocks.mjs";

export default function ImplementationCenter() {
  const registries = useMemo(() => createDefaultRegistries(), []);
  const hostContext = useMemo(
    () =>
      createVerifiedHostContext({
        tenantId: "demo-company-1",
        userId: "demo-user",
        role: "admin",
        permissions: ["uvd.read", "uvd.customize", "uvd.publish", "uvd.rollback", "uvd.audit.read"],
      }),
    []
  );

  const pmRef = useRef(null);
  const imRef = useRef(null);
  if (!pmRef.current) pmRef.current = createProfileManager({ registries });
  if (!imRef.current) imRef.current = createImplementationEngine({ registries, trustedLocks: getFinaiTrustedLocks() });

  const [theme, setTheme] = useState("dark");
  const [locale, setLocale] = useState("sl");
  const [target, setTarget] = useState("WEB");
  const [screenId, setScreenId] = useState("finai.screen.issued_invoices");
  const [mode, setMode] = useState("A");
  const [selectedProfileId, setSelectedProfileId] = useState("");
  const [targetPath, setTargetPath] = useState("app/uvd/releases/issued-invoices.uvdprofile");
  const [baseCommit] = useState("5f8834de8a5cb80ee4681da8a0cb6b63b8a1a015");
  const [status, setStatus] = useState("");
  const [lastResult, setLastResult] = useState(null);
  const [tick, setTick] = useState(0);

  useEffect(() => {
    if (typeof window === "undefined") return;
    pmRef.current = createProfileManager({ storage: window.localStorage, registries });
    imRef.current = createImplementationEngine({
      storage: window.localStorage,
      registries,
      trustedLocks: getFinaiTrustedLocks(),
    });
    const active = pmRef.current.getActiveProfile({ hostContext });
    setSelectedProfileId(active.id);
    setTick((t) => t + 1);
  }, [registries, hostContext]);

  const isEn = locale === "en";
  const profiles = useMemo(() => {
    void tick;
    return pmRef.current.listProfiles({ hostContext });
  }, [hostContext, tick]);

  const selectedProfile = useMemo(() => {
    void tick;
    if (!selectedProfileId) return null;
    try {
      return pmRef.current.getProfile({ hostContext, profileId: selectedProfileId });
    } catch {
      return null;
    }
  }, [hostContext, selectedProfileId, tick]);

  const screens = useMemo(() => imRef.current.listScreens(), []);
  const compat = useMemo(() => {
    if (!selectedProfile) return null;
    return imRef.current.checkCompatibility({
      projectId: "finai-ledger",
      target,
      screenId,
      profilePayload: selectedProfile.payload,
    });
  }, [target, screenId, selectedProfile]);

  const history = useMemo(() => {
    void tick;
    if (mode === "C") return [];
    return imRef.current.listHistory({
      hostContext,
      projectId: "finai-ledger",
      target,
      screenId,
      mode,
    });
  }, [hostContext, target, screenId, mode, tick]);

  const currentRevision = useMemo(() => {
    if (history.length === 0) return 0;
    return history[history.length - 1].revision ?? 0;
  }, [history]);

  const runImplementation = async () => {
    if (!selectedProfile) return;
    let res;
    if (mode === "A") {
      res = imRef.current.applyPersonalImplementation({ hostContext, projectId: "finai-ledger", screenId, profile: selectedProfile, target });
      setStatus(res.ok ? (isEn ? "Personal profile (A) activated locally." : "Osebni profil (A) aktiviran lokalno.") : `Napaka: ${res.reason}`);
    } else if (mode === "B") {
      res = imRef.current.applySystemImplementation({ hostContext, projectId: "finai-ledger", screenId, profile: selectedProfile, target });
      setStatus(res.ok ? (isEn ? "System profile (B) activated atomically." : "Sistemski profil (B) atomsko aktiviran.") : `Napaka: ${res.reason}`);
    } else {
      try {
        res = await imRef.current.prepareDevelopmentImplementation({
          hostContext,
          projectId: "finai-ledger",
          baseCommit,
          targetPath,
          profile: selectedProfile,
          writeTokenPresent: false,
        });
        setStatus(
          res.ok
            ? isEn
              ? `Mode C bundle ready (SHA-256 ${res.digest.slice(0, 12)}…). GitHub write: ${res.githubWriteStatus}.`
              : `Paket C pripravljen (SHA-256 ${res.digest.slice(0, 12)}…). GitHub zapis: ${res.githubWriteStatus}.`
            : `Napaka: ${res.reason}`
        );
      } catch (err) {
        res = { ok: false, mode: "C", reason: err.message };
        setStatus(`Napaka: ${err.message}`);
      }
    }
    setLastResult(res);
    setTick((t) => t + 1);
  };

  const handleConvert = (targetMode) => {
    if (!selectedProfile) return;
    const conv = imRef.current.convertProfileMode({ hostContext, profile: selectedProfile, targetMode });
    if (conv.ok) {
      const saved = pmRef.current.createProfile({
        hostContext,
        name: conv.convertedProfile.name,
        layout: conv.convertedProfile.payload.layout,
        extras: conv.convertedProfile.payload,
        layer: conv.convertedProfile.layer,
      });
      if (saved.ok) {
        setSelectedProfileId(saved.profile.id);
        setStatus(isEn ? `Converted to mode ${targetMode} (no extra permissions granted).` : `Pretvorjeno v način ${targetMode} (brez dodatnih dovoljenj).`);
        setTick((t) => t + 1);
      }
    } else {
      setStatus(`Napaka: ${conv.reason}`);
    }
  };

  const handleRollback = (implId) => {
    const res = imRef.current.rollbackImplementation({
      hostContext,
      projectId: "finai-ledger",
      target,
      screenId,
      mode: mode === "C" ? "A" : mode,
      implementationId: implId,
      expectedRevision: currentRevision,
    });
    setStatus(res.ok ? (isEn ? "Rollback completed." : "Povrnitev uspešno izvedena.") : `Napaka: ${res.reason}`);
    setTick((t) => t + 1);
  };

  return (
    <div className={`app uvd-shell ${theme === "light" ? "light" : ""}`} data-uvd-theme={theme}>
      <header className="uvd-toolbar">
        <div className="uvd-brand">
          <div className="uvd-brand-row">
            <h1>FinAI UVD RC03 — Implementation Center</h1>
            <span className="uvd-badge">IM01–IM16 · DEMO</span>
          </div>
          <div className="uvd-subtitle">
            {isEn
              ? "Personal (A) · System (B) · Development (C) · Real FinAI Integration · Rollback Center"
              : "Osebno (A) · Sistemsko (B) · Razvojno (C) · Dejanska integracija FinAI · Center za povrnitev"}
          </div>
        </div>
        <div className="uvd-controls">
          <button type="button" className="uvd-btn" onClick={() => setTheme((t) => (t === "dark" ? "light" : "dark"))}>
            {theme === "dark" ? (isEn ? "Light" : "Svetla") : (isEn ? "Dark" : "Temna")}
          </button>
          <button type="button" className="uvd-btn" onClick={() => setLocale((l) => (l === "sl" ? "en" : "sl"))}>
            {locale === "sl" ? "EN" : "SL"}
          </button>
        </div>
      </header>

      <main className="uvd-canvas-area" style={{ alignItems: "stretch", maxWidth: 1120, margin: "0 auto", width: "100%" }}>
        <div className="uvd-node-card" style={{ gap: 10 }}>
          <h2 className="uvd-panel-title">{isEn ? "1. Select Target, Screen, Profile & Mode" : "1. Izbira cilja, zaslona, profila in načina"}</h2>
          <div className="uvd-geom-grid" style={{ gridTemplateColumns: "repeat(auto-fit, minmax(210px, 1fr))", gap: 10 }}>
            <div className="uvd-field">
              <label>{isEn ? "Project" : "Projekt"}</label>
              <input className="uvd-input" value="ddcpark-coder/finai-ledger" readOnly />
            </div>
            <div className="uvd-field">
              <label htmlFor="ic-target">{isEn ? "Target platform" : "Ciljna izvedenka"}</label>
              <select id="ic-target" className="uvd-select" value={target} onChange={(e) => setTarget(e.target.value)}>
                {IMPLEMENTATION_TARGETS.map((tgt) => <option key={tgt} value={tgt}>{tgt}</option>)}
              </select>
            </div>
            <div className="uvd-field">
              <label htmlFor="ic-screen">{isEn ? "Screen / Module" : "Zaslon / Modul"}</label>
              <select id="ic-screen" className="uvd-select" value={screenId} onChange={(e) => setScreenId(e.target.value)}>
                {screens.map((s) => (
                  <option key={s.id} value={s.id}>{isEn ? s.labelEn : s.labelSl} ({s.target})</option>
                ))}
              </select>
            </div>
            <div className="uvd-field">
              <label htmlFor="ic-profile">{isEn ? "Saved Profile" : "Shranjen profil"}</label>
              <select id="ic-profile" className="uvd-select" value={selectedProfileId} onChange={(e) => setSelectedProfileId(e.target.value)}>
                {profiles.map((p) => (
                  <option key={p.id} value={p.id}>{p.name} ({p.cols}×{p.rows})</option>
                ))}
              </select>
            </div>
          </div>

          <div className="uvd-controls">
            {[
              ["A", isEn ? "Mode A — Personal" : "Način A — Osebno"],
              ["B", isEn ? "Mode B — System" : "Način B — Sistemsko"],
              ["C", isEn ? "Mode C — Development" : "Način C — Razvojno (PR)"],
            ].map(([m, label]) => (
              <button key={m} type="button" data-uvd-im-mode={m} className={`uvd-btn ${mode === m ? "active" : ""}`} onClick={() => setMode(m)}>
                {label}
              </button>
            ))}
          </div>

          {mode === "C" && (
            <div className="uvd-field">
              <label htmlFor="ic-path">{isEn ? "Allowlisted target path" : "Dovoljena ciljna pot v repozitoriju"}</label>
              <input id="ic-path" className="uvd-input" value={targetPath} onChange={(e) => setTargetPath(e.target.value)} />
            </div>
          )}

          {compat && (
            <div className={`uvd-alert-item ${compat.compatible ? "ok" : "danger"}`}>
              <strong>{compat.compatible ? (isEn ? "Compatible" : "Združljivo") : (isEn ? "Incompatible" : "Nezdružljivo")}</strong>
              {compat.screen && ` · ${compat.screen.sourceFile}`}
              {compat.affectedComponents.length > 0 && ` · Komponente: ${compat.affectedComponents.join(", ")}`}
              {compat.errors.length > 0 && ` · ${compat.errors.join(" ")}`}
              {compat.warnings.length > 0 && ` · ${compat.warnings.join(" ")}`}
            </div>
          )}

          <div className="uvd-controls">
            <button type="button" className="uvd-btn primary" data-uvd-im-apply onClick={runImplementation}>
              {mode === "C" ? (isEn ? "Prepare Mode C bundle" : "Pripravi razvojni paket (C)") : (isEn ? `Activate Mode ${mode}` : `Aktiviraj način ${mode}`)}
            </button>
            <button type="button" className="uvd-btn" onClick={() => handleConvert("A")}>→ A</button>
            <button type="button" className="uvd-btn" onClick={() => handleConvert("B")}>→ B</button>
            <button type="button" className="uvd-btn" onClick={() => handleConvert("C")}>→ C</button>
          </div>

          {status && <div className="uvd-alert-item ok" data-uvd-im-status>{status}</div>}

          {lastResult?.mode === "C" && lastResult.ok && (
            <div className="uvd-alert-item warn" data-uvd-im-mode-c-info>
              <div><strong>Branch:</strong> <code>{lastResult.suggestedBranch}</code> · <strong>{lastResult.digestAlgorithm}:</strong> <code>{lastResult.digest}</code></div>
              <div><strong>baseCommit verification:</strong> <code>{lastResult.baseCommitVerification}</code> · <strong>GitHub write status:</strong> <code>{lastResult.githubWriteStatus}</code></div>
            </div>
          )}
        </div>

        <div className="uvd-node-card" style={{ gap: 8 }}>
          <h2 className="uvd-panel-title">{isEn ? "2. Implementation History & Rollback Center" : "2. Zgodovina implementacij in Rollback Center"}</h2>
          {history.length === 0 ? (
            <div className="uvd-subtitle">{isEn ? "No implementations yet." : "Še ni izvedenih implementacij."}</div>
          ) : (
            <ul className="uvd-alerts-list">
              {[...history].reverse().map((h) => (
                <li key={h.id} className="uvd-alert-item" style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                  <span>
                    <strong>{h.id}</strong> · Mode {h.mode} · {h.screenId} · {h.profileName}
                  </span>
                  <button type="button" className="uvd-btn" onClick={() => handleRollback(h.id)}>
                    {isEn ? "Rollback" : "Povrni"}
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>

        <div className="uvd-node-card" style={{ gap: 8 }}>
          <h2 className="uvd-panel-title">{isEn ? "3. Connected Designer Modules & Platform Support" : "3. Povezani moduli in podpora platform"}</h2>
          <div className="uvd-controls" style={{ flexWrap: "wrap" }}>
            <a className="uvd-btn" href="/uvd/">{isEn ? "Studio & Profiles" : "Studio in profili"}</a>
            <a className="uvd-btn" href="/uvd/designer/">{isEn ? "Advanced Designer / Diff" : "Napredni Designer / Diff"}</a>
            <a className="uvd-btn" href="/uvd/projects/">{isEn ? "Universal Projects (RC04)" : "Univerzalni projekti (RC04)"}</a>
            <a className="uvd-btn" href="/?module=issued_invoices">{isEn ? "Real Issued Invoices" : "Dejanski Izdani računi"}</a>
          </div>
          <div className="uvd-subtitle">
            {isEn
              ? "WEB: Grid/Stack/Flex/Split/Dock/Tabs/Absolute + Locks · Windows: 13 allowlisted WinForms controls + DPI + Scoped JSON + Last-valid · Mode C: SHA-256 bundle (auto-PR blocked without scoped token)."
              : "WEB: Grid/Stack/Flex/Split/Dock/Tabs/Absolute + zaklepi · Windows: 13 dovoljenih WinForms kontrol + DPI + izoliran JSON + :last-valid · Način C: SHA-256 paket (samodejni PR blokiran brez omejenega žetona)."}
          </div>
        </div>
      </main>
    </div>
  );
}
