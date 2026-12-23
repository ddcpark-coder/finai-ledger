"use client";

import { useEffect, useMemo, useState } from "react";

export default function ProfileManagerBar({
  manager,
  hostContext,
  activeProfile,
  isDirty,
  locale,
  autoSave,
  refreshSignal = 0,
  onToggleAutoSave,
  onSwitchProfile,
  onSaveCurrent,
  onProfilesChanged,
  onNotify,
}) {
  const [open, setOpen] = useState(false);
  const [tab, setTab] = useState("profiles"); // profiles | templates | history | io
  const [search, setSearch] = useState("");
  const [sortBy, setSortBy] = useState("updatedAt");
  const [newName, setNewName] = useState("");
  const [saveAsName, setSaveAsName] = useState("");
  const [renameValue, setRenameValue] = useState("");
  const [pendingSwitchId, setPendingSwitchId] = useState(null);
  const [importText, setImportText] = useState("");
  const [importPreview, setImportPreview] = useState(null);
  const [exportOutput, setExportOutput] = useState("");
  const [refreshTick, setRefreshTick] = useState(0);

  const isEn = locale === "en";
  const bump = () => {
    setRefreshTick((t) => t + 1);
    onProfilesChanged?.();
  };

  useEffect(() => {
    if (!open) return;
    const onKey = (e) => {
      if (e.key === "Escape") setOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [open]);

  const profiles = useMemo(() => {
    void refreshTick;
    void refreshSignal;
    return manager.listProfiles({ hostContext, search, sortBy, sortDir: sortBy === "name" ? "asc" : "desc" });
  }, [manager, hostContext, search, sortBy, refreshTick, refreshSignal]);

  const allProfiles = useMemo(() => {
    void refreshTick;
    void refreshSignal;
    return manager.listProfiles({ hostContext, sortBy: "name", sortDir: "asc" });
  }, [manager, hostContext, refreshTick, refreshSignal]);

  const templates = useMemo(() => manager.listTemplates(), [manager]);

  const history = useMemo(() => {
    void refreshTick;
    void refreshSignal;
    if (!activeProfile?.id) return [];
    return manager.getHistory({ hostContext, profileId: activeProfile.id });
  }, [manager, hostContext, activeProfile?.id, refreshTick, refreshSignal]);

  const diffPreview = useMemo(() => {
    void refreshTick;
    if (!activeProfile?.id || history.length < 2) return [];
    const latest = history[history.length - 1].revision;
    const prev = history[history.length - 2].revision;
    return manager.diffRevisions({ hostContext, profileId: activeProfile.id, fromRevision: prev, toRevision: latest }).changes ?? [];
  }, [manager, hostContext, activeProfile?.id, history, refreshTick]);

  const requestSwitch = (targetId) => {
    if (!targetId || targetId === activeProfile?.id) return;
    if (isDirty) {
      setPendingSwitchId(targetId);
      return;
    }
    onSwitchProfile(targetId);
  };

  const confirmSwitch = (saveFirst) => {
    if (saveFirst) onSaveCurrent();
    if (pendingSwitchId) onSwitchProfile(pendingSwitchId);
    setPendingSwitchId(null);
  };

  const handleCreate = () => {
    if (!newName.trim()) return;
    const res = manager.createProfile({ hostContext, name: newName.trim(), templateId: "tpl-default" });
    if (res.ok) {
      setNewName("");
      onSwitchProfile(res.profile.id);
      bump();
      onNotify?.(isEn ? `Profile '${res.profile.name}' created.` : `Profil '${res.profile.name}' ustvarjen.`);
    }
  };

  const handleCreateFromTemplate = (tpl) => {
    const label = isEn ? tpl.nameEn : tpl.nameSl;
    const res = manager.createProfile({
      hostContext,
      name: `${label} (${allProfiles.length + 1})`,
      description: isEn ? tpl.descriptionEn : tpl.descriptionSl,
      templateId: tpl.id,
    });
    if (res.ok) {
      onSwitchProfile(res.profile.id);
      bump();
      onNotify?.(isEn ? `Created from template '${label}'.` : `Ustvarjen iz predloge '${label}'.`);
    }
  };

  const handleSaveAs = () => {
    if (!saveAsName.trim() || !activeProfile?.payload?.layout) return;
    const res = manager.saveAsProfile({
      hostContext,
      name: saveAsName.trim(),
      layout: activeProfile.payload.layout,
    });
    if (res.ok) {
      setSaveAsName("");
      onSwitchProfile(res.profile.id);
      bump();
      onNotify?.(isEn ? `Saved as '${res.profile.name}'.` : `Shranjeno kot '${res.profile.name}'.`);
    }
  };

  const handleDuplicate = (id) => {
    const res = manager.duplicateProfile({ hostContext, profileId: id });
    if (res.ok) {
      onSwitchProfile(res.profile.id);
      bump();
      onNotify?.(isEn ? `Duplicated as '${res.profile.name}'.` : `Podvojeno kot '${res.profile.name}'.`);
    }
  };

  const handleRename = (id) => {
    if (!renameValue.trim()) return;
    const res = manager.renameProfile({ hostContext, profileId: id, newName: renameValue.trim() });
    if (res.ok) {
      setRenameValue("");
      bump();
      onNotify?.(isEn ? "Profile renamed." : "Profil preimenovan.");
    }
  };

  const handleDelete = (id) => {
    const res = manager.deleteProfile({ hostContext, profileId: id });
    if (res.ok) {
      if (res.activeProfileId) onSwitchProfile(res.activeProfileId);
      bump();
      onNotify?.(isEn ? "Profile deleted." : "Profil izbrisan.");
    } else {
      onNotify?.(isEn ? "Cannot delete last remaining profile." : "Zadnjega profila ni mogoče izbrisati.");
    }
  };

  const handleRestore = (targetRev) => {
    const res = manager.restoreRevision({
      hostContext,
      profileId: activeProfile.id,
      targetRevision: targetRev,
      expectedRevision: activeProfile.revision,
    });
    if (res.ok) {
      onSwitchProfile(activeProfile.id);
      bump();
      onNotify?.(isEn ? `Restored revision ${targetRev}.` : `Obnovljena revizija ${targetRev}.`);
    }
  };

  const handleExportSingle = (id) => {
    const res = manager.exportProfileFile({ hostContext, profileId: id });
    if (res.ok) {
      setExportOutput(res.json);
      setImportText(res.json);
      onNotify?.(isEn ? `Exported ${res.filename}` : `Izvoženo: ${res.filename}`);
    }
  };

  const handlePreviewImport = () => {
    const res = manager.previewImport(importText);
    setImportPreview(res);
  };

  const handleCommitImport = () => {
    const res = manager.importProfile({ hostContext, rawJson: importText });
    if (res.ok && res.profiles?.[0]) {
      onSwitchProfile(res.profiles[0].id);
      setImportPreview(null);
      bump();
      onNotify?.(isEn ? `Imported ${res.importedCount} profile(s).` : `Uvoženih profilov: ${res.importedCount}.`);
    } else {
      setImportPreview(res);
    }
  };

  return (
    <>
      <div className="uvd-control-group" data-uvd-pm-bar>
        <label htmlFor="uvd-pm-select">{isEn ? "Profile" : "Profil"}:</label>
        <select
          id="uvd-pm-select"
          className="uvd-select"
          value={activeProfile?.id ?? ""}
          onChange={(e) => requestSwitch(e.target.value)}
        >
          {allProfiles.map((p) => (
            <option key={p.id} value={p.id}>
              {p.isDefault ? "★ " : ""}{p.name} ({p.cols}×{p.rows})
            </option>
          ))}
        </select>
        {isDirty && (
          <span className="uvd-badge" data-uvd-pm-dirty>
            {isEn ? "Unsaved" : "Neshranjeno"}
          </span>
        )}
        <button
          type="button"
          className="uvd-btn"
          data-uvd-pm-open
          onClick={() => { setOpen(true); bump(); }}
        >
          {isEn ? "Profiles" : "Upravljaj profile"}
        </button>
      </div>

      {pendingSwitchId && (
        <div
          role="alertdialog"
          aria-modal="true"
          data-uvd-pm-unsaved-dialog
          style={{
            position: "fixed",
            inset: 0,
            background: "rgba(0,0,0,0.55)",
            display: "flex",
            alignItems: "center",
            justifyContent: "center",
            zIndex: 1100,
          }}
        >
          <div className="uvd-node-card" style={{ width: "min(420px, 92vw)" }}>
            <strong>{isEn ? "Unsaved changes" : "Neshranjene spremembe"}</strong>
            <div className="uvd-subtitle">
              {isEn
                ? "Save changes before switching profile?"
                : "Ali želite shraniti spremembe pred preklopom profila?"}
            </div>
            <div className="uvd-controls" style={{ marginTop: 10 }}>
              <button type="button" className="uvd-btn primary" onClick={() => confirmSwitch(true)}>
                {isEn ? "Save & switch" : "Shrani in preklopi"}
              </button>
              <button type="button" className="uvd-btn danger" onClick={() => confirmSwitch(false)}>
                {isEn ? "Discard" : "Zavrzi"}
              </button>
              <button type="button" className="uvd-btn" onClick={() => setPendingSwitchId(null)}>
                {isEn ? "Cancel" : "Prekliči"}
              </button>
            </div>
          </div>
        </div>
      )}

      {open && (
        <div
          role="dialog"
          aria-modal="true"
          aria-label="Profile Manager"
          data-uvd-pm-modal
          style={{
            position: "fixed",
            inset: 0,
            background: "rgba(0,0,0,0.6)",
            display: "flex",
            alignItems: "flex-start",
            justifyContent: "center",
            paddingTop: 48,
            zIndex: 1050,
            overflowY: "auto",
          }}
          onClick={() => setOpen(false)}
        >
          <div
            className="uvd-node-card"
            style={{ width: "min(860px, 95vw)", maxHeight: "85vh", overflowY: "auto", gap: 12 }}
            onClick={(e) => e.stopPropagation()}
          >
            <div className="uvd-node-header">
              <div>
                <h2 style={{ margin: 0, fontSize: 16 }}>
                  {isEn ? "Profile Manager (RC02 · PM01–PM07)" : "Upravljalnik profilov (RC02 · PM01–PM07)"}
                </h2>
                <div className="uvd-subtitle">
                  {isEn
                    ? "Hierarchy: SYSTEM → TENANT → ROLE → USER · Unlimited profiles · Portable .uvdprofile"
                    : "Hierarhija: SYSTEM → TENANT → ROLE → USER · Neomejeno profilov · Prenosljivi .uvdprofile"}
                </div>
              </div>
              <div className="uvd-controls">
                <label style={{ display: "inline-flex", alignItems: "center", gap: 4, fontSize: 12 }}>
                  <input type="checkbox" checked={autoSave} onChange={(e) => onToggleAutoSave?.(e.target.checked)} />
                  {isEn ? "Auto-save" : "Samodejno shranjevanje"}
                </label>
                <button type="button" className="uvd-btn" onClick={() => setOpen(false)}>
                  {isEn ? "Close" : "Zapri"}
                </button>
              </div>
            </div>

            <div className="uvd-controls">
              {[
                ["profiles", isEn ? "Profiles" : "Profili"],
                ["templates", isEn ? "Library (7)" : "Knjižnica predlog (7)"],
                ["history", isEn ? "History & Diff" : "Zgodovina in Diff"],
                ["io", isEn ? "Import / Export .uvdprofile" : "Uvoz / Izvoz .uvdprofile"],
              ].map(([id, label]) => (
                <button
                  key={id}
                  type="button"
                  data-uvd-pm-tab={id}
                  className={`uvd-btn ${tab === id ? "active" : ""}`}
                  onClick={() => setTab(id)}
                >
                  {label}
                </button>
              ))}
            </div>

            {tab === "profiles" && (
              <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                <div className="uvd-controls">
                  <input
                    className="uvd-input"
                    data-uvd-pm-new-name
                    placeholder={isEn ? "New profile name..." : "Ime novega profila..."}
                    value={newName}
                    onChange={(e) => setNewName(e.target.value)}
                  />
                  <button type="button" className="uvd-btn primary" data-uvd-pm-create onClick={handleCreate}>
                    + {isEn ? "New profile" : "Nov profil"}
                  </button>
                  <input
                    className="uvd-input"
                    placeholder={isEn ? "Save current as..." : "Shrani trenutnega kot..."}
                    value={saveAsName}
                    onChange={(e) => setSaveAsName(e.target.value)}
                  />
                  <button type="button" className="uvd-btn" onClick={handleSaveAs}>
                    {isEn ? "Save as" : "Shrani kot"}
                  </button>
                </div>

                <div className="uvd-controls">
                  <input
                    className="uvd-input"
                    placeholder={isEn ? "Search profiles..." : "Išči profile..."}
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                  />
                  <select className="uvd-select" value={sortBy} onChange={(e) => setSortBy(e.target.value)}>
                    <option value="updatedAt">{isEn ? "Sort: Updated" : "Razvrsti: posodobljeno"}</option>
                    <option value="name">{isEn ? "Sort: Name" : "Razvrsti: ime"}</option>
                    <option value="revision">{isEn ? "Sort: Revision" : "Razvrsti: revizija"}</option>
                  </select>
                </div>

                <ul className="uvd-alerts-list">
                  {profiles.map((p) => (
                    <li
                      key={p.id}
                      data-uvd-pm-item={p.name}
                      className={`uvd-alert-item ${p.isActive ? "ok" : ""}`}
                      style={{ display: "flex", flexWrap: "wrap", justifyContent: "space-between", gap: 8, alignItems: "center" }}
                    >
                      <div>
                        <strong>
                          {p.isDefault ? "★ " : ""}{p.name}
                        </strong>{" "}
                        <span className="uvd-tree-meta">
                          {p.cols}×{p.rows} · rev.{p.revision} · {p.layer.toUpperCase()} ({p.inheritedFrom})
                        </span>
                        {p.isActive && <span className="uvd-badge ok" style={{ marginLeft: 6 }}>{isEn ? "ACTIVE" : "AKTIVEN"}</span>}
                      </div>
                      <div className="uvd-controls">
                        {!p.isActive && (
                          <button type="button" className="uvd-btn" onClick={() => requestSwitch(p.id)}>
                            {isEn ? "Load" : "Naloži"}
                          </button>
                        )}
                        <button type="button" className="uvd-btn" onClick={() => handleDuplicate(p.id)}>
                          {isEn ? "Duplicate" : "Podvoji"}
                        </button>
                        <button type="button" className="uvd-btn" onClick={() => { manager.setDefaultProfile({ hostContext, profileId: p.id }); bump(); }}>
                          {isEn ? "Set default" : "Privzeti"}
                        </button>
                        <button type="button" className="uvd-btn" onClick={() => { handleExportSingle(p.id); setTab("io"); }}>
                          .uvdprofile
                        </button>
                        <button type="button" className="uvd-btn danger" onClick={() => handleDelete(p.id)}>
                          {isEn ? "Delete" : "Izbriši"}
                        </button>
                      </div>
                    </li>
                  ))}
                </ul>

                <div className="uvd-controls">
                  <input
                    className="uvd-input"
                    placeholder={isEn ? "Rename active profile..." : "Preimenuj aktivni profil..."}
                    value={renameValue}
                    onChange={(e) => setRenameValue(e.target.value)}
                  />
                  <button type="button" className="uvd-btn" onClick={() => activeProfile && handleRename(activeProfile.id)}>
                    {isEn ? "Rename" : "Preimenuj"}
                  </button>
                </div>
              </div>
            )}

            {tab === "templates" && (
              <div className="uvd-geom-grid" style={{ gridTemplateColumns: "repeat(auto-fill, minmax(220px, 1fr))", gap: 10 }}>
                {templates.map((tpl) => (
                  <div key={tpl.id} className="uvd-alert-item" style={{ display: "flex", flexDirection: "column", gap: 6 }}>
                    <strong>{isEn ? tpl.nameEn : tpl.nameSl}</strong>
                    <div className="uvd-subtitle">{isEn ? tpl.descriptionEn : tpl.descriptionSl}</div>
                    <button type="button" className="uvd-btn primary" onClick={() => handleCreateFromTemplate(tpl)}>
                      + {isEn ? "Use template" : "Uporabi predlogo"}
                    </button>
                  </div>
                ))}
              </div>
            )}

            {tab === "history" && (
              <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                <div className="uvd-subtitle">
                  {isEn ? "Active profile revisions" : "Revizije aktivnega profila"}: <strong>{activeProfile?.name}</strong>
                </div>
                <ul className="uvd-alerts-list">
                  {[...history].reverse().map((r) => (
                    <li key={r.revision} className="uvd-alert-item" style={{ display: "flex", justifyContent: "space-between", alignItems: "center" }}>
                      <span>
                        <strong>rev.{r.revision}</strong> · {r.cols}×{r.rows} · {r.author} · {r.note}
                      </span>
                      {r.revision !== activeProfile?.revision && (
                        <button type="button" className="uvd-btn" onClick={() => handleRestore(r.revision)}>
                          {isEn ? "Restore" : "Obnovi"}
                        </button>
                      )}
                    </li>
                  ))}
                </ul>
                {diffPreview.length > 0 && (
                  <div className="uvd-alert-item warn">
                    <strong>{isEn ? "Latest diff" : "Zadnje spremembe (Diff)"}:</strong> {diffPreview.length}
                  </div>
                )}
              </div>
            )}

            {tab === "io" && (
              <div style={{ display: "flex", flexDirection: "column", gap: 8 }}>
                <div className="uvd-controls">
                  <button type="button" className="uvd-btn" onClick={() => activeProfile && handleExportSingle(activeProfile.id)}>
                    {isEn ? "Export active (.uvdprofile)" : "Izvozi aktivnega (.uvdprofile)"}
                  </button>
                  <button
                    type="button"
                    className="uvd-btn"
                    onClick={() => {
                      const b = manager.exportProfileBundle({ hostContext });
                      if (b.ok) {
                        setExportOutput(b.json);
                        setImportText(b.json);
                        onNotify?.(isEn ? `Exported bundle (${b.count})` : `Izvožena zbirka (${b.count})`);
                      }
                    }}
                  >
                    {isEn ? "Export all bundle" : "Izvozi zbirko profilov"}
                  </button>
                </div>
                <textarea
                  className="uvd-input"
                  rows={8}
                  data-uvd-pm-io-text
                  placeholder={isEn ? "Paste .uvdprofile or RC01 JSON here..." : "Prilepite .uvdprofile ali RC01 JSON..."}
                  value={importText || exportOutput}
                  onChange={(e) => { setImportText(e.target.value); setImportPreview(null); }}
                  style={{ fontFamily: "monospace", width: "100%" }}
                />
                <div className="uvd-controls">
                  <button type="button" className="uvd-btn" onClick={handlePreviewImport}>
                    {isEn ? "Preview import" : "Predogled uvoza"}
                  </button>
                  <button type="button" className="uvd-btn primary" onClick={handleCommitImport}>
                    {isEn ? "Import profile(s)" : "Uvozi profil(e)"}
                  </button>
                </div>
                {importPreview && (
                  <div className={`uvd-alert-item ${importPreview.ok ? "ok" : "danger"}`}>
                    {importPreview.ok
                      ? `${isEn ? "Valid" : "Veljavno"}: ${importPreview.profiles.length} · ${importPreview.migratedFromRc01 ? "RC01 → RC02 migration" : ".uvdprofile v1"}`
                      : `${isEn ? "Rejected" : "Zavrnjeno"}: ${(importPreview.errors ?? [importPreview.reason]).join("; ")}`}
                  </div>
                )}
              </div>
            )}
          </div>
        </div>
      )}
    </>
  );
}
