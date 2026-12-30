"use client";
import { useMemo, useState } from "react";
import { createModuleLicenseGate } from "../lib/moduleLicenseGate.mjs";
import { sha256SyncHex } from "../lib/sha256Sync.mjs";
import { searchAcademy } from "../lib/finaiAcademyCatalog.mjs";
import { createAiSuggestionAdapter } from "../lib/aiSuggestionAdapter.mjs";
import { analyzeFinancialAnomalies } from "../lib/aiAnalyticsEngine.mjs";

const DEMO_KEY = "synthetic-ui-demo-key";

function makeDemoLicense(tenantId) {
  const payload = {
    licenseId: `LIC-${tenantId}-2026`,
    tenantId,
    notBefore: "2026-01-01T00:00:00Z",
    expiresAt: "2027-12-31T23:59:59Z",
    maxUsers: 10,
    modules: ["core_ledger", "inventory_bom", "vat_ddv", "banking", "dms_archive", "crm_partners"],
    issuerKeyId: "demo-issuer-1",
  };
  const keys = Object.keys(payload).sort();
  const canonical = `{${keys.map((k) => `${JSON.stringify(k)}:${JSON.stringify(payload[k])}`).join(",")}}`;
  return { payload, signature: sha256SyncHex(`${DEMO_KEY}:${canonical}`) };
}

export default function PlatformAdminAcademyPanel({ companyId = 1 }) {
  const tenantId = `demo-co-${companyId}`;
  const [tab, setTab] = useState("modules");
  const [lang, setLang] = useState("sl");
  const [level, setLevel] = useState("Običajno");
  const [academyQuery, setAcademyQuery] = useState("");
  const [docTitle, setDocTitle] = useState("Podpisana dobavnica #48");
  const [gateMsg, setGateMsg] = useState("");
  const [activeModules, setActiveModules] = useState(["core_ledger"]);

  const gate = useMemo(() => {
    const g = createModuleLicenseGate({
      verifySignature: (data, sig) => sig === sha256SyncHex(`${DEMO_KEY}:${data}`),
    });
    const lic = makeDemoLicense(tenantId);
    g.activateLicensedModule({ tenantId, moduleId: "core_ledger", license: lic });
    return { g, lic };
  }, [tenantId]);

  const academyResults = useMemo(
    () =>
      searchAcademy({
        query: academyQuery,
        lang,
        level: level === "Napredno" ? null : level === "Osnovno" ? "Osnovno" : null,
      }),
    [academyQuery, lang, level]
  );

  const aiDraft = useMemo(() => {
    const ai = createAiSuggestionAdapter({ providerId: "deterministic_local" });
    return ai.classifyDocumentDraft({ title: docTitle });
  }, [docTitle]);

  const anomalyReport = useMemo(
    () =>
      analyzeFinancialAnomalies({
        trialBalance: {
          balanced: true,
          totalDebitCents: 122000,
          totalCreditCents: 122000,
          rows: [
            { accountCode: "1100", balanceCents: 78200 },
            { accountCode: "1200", balanceCents: -5000 },
          ],
        },
        overdueOpenCents: 45000,
        totalOpenCents: 100000,
        vatDraftCount: 1,
        lang,
      }),
    [lang]
  );

  const toggleModule = (moduleId) => {
    const isOn = activeModules.includes(moduleId);
    if (isOn) {
      const res = gate.g.deactivatePreservingData({ tenantId, moduleId });
      setGateMsg(
        res.ok
          ? (lang === "en" ? `${moduleId} deactivated (data preserved).` : `Modul ${moduleId} deaktiviran (podatki ohranjeni).`)
          : `${lang === "en" ? "Blocked" : "Blokirano"}: ${res.reason}`
      );
      if (res.ok) setActiveModules(res.activeModules);
    } else {
      const res = gate.g.activateLicensedModule({ tenantId, moduleId, license: gate.lic });
      setGateMsg(
        res.ok
          ? (lang === "en" ? `${moduleId} activated (licensed & verified).` : `Modul ${moduleId} aktiviran (licenca preverjena).`)
          : `${lang === "en" ? "Blocked" : "Blokirano"}: ${res.reason}`
      );
      if (res.ok) setActiveModules(res.activeModules);
    }
  };

  return (
    <article
      data-testid="platform-admin-academy-panel"
      style={{
        marginTop: 12,
        padding: 14,
        border: "1px solid var(--line)",
        borderRadius: 14,
        background: "linear-gradient(155deg,var(--panel),var(--panel2))",
        fontSize: 11,
      }}
    >
      <div style={{ display: "flex", flexWrap: "wrap", justifyContent: "space-between", alignItems: "center", gap: 8, marginBottom: 10 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>
            {lang === "en" ? "Modules, Licenses, Academy & Local AI (Cycle VII-A)" : "Moduli, licence, Academy in lokalni AI (Cycle VII-A)"}
          </h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            {lang === "en" ? "Synthetic demo · DeepSeek inactive · no external transfer" : "Sintetični prikaz · DeepSeek neaktiven · brez zunanjega prenosa podatkov"}
          </small>
        </div>
        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          {["Osnovno", "Običajno", "Napredno"].map((lvl) => (
            <button
              key={lvl}
              type="button"
              className={level === lvl ? "primary" : "secondary"}
              onClick={() => setLevel(lvl)}
            >
              {lvl}
            </button>
          ))}
          <button type="button" className="secondary" onClick={() => setLang(lang === "sl" ? "en" : "sl")}>
            {lang === "sl" ? "EN" : "SL"}
          </button>
        </div>
      </div>

      <div style={{ display: "flex", gap: 6, flexWrap: "wrap", marginBottom: 10 }}>
        <button type="button" className={tab === "modules" ? "primary" : "secondary"} onClick={() => setTab("modules")}>
          {lang === "en" ? "P17/P18 Modules & Licenses" : "P17/P18 Moduli in licence"}
        </button>
        <button type="button" className={tab === "academy" ? "primary" : "secondary"} onClick={() => setTab("academy")}>
          {lang === "en" ? "P20 FinAI Academy" : "P20 FinAI Academy"}
        </button>
        <button type="button" className={tab === "ai" ? "primary" : "secondary"} onClick={() => setTab("ai")}>
          {lang === "en" ? "Local AI Assistant" : "Lokalni AI pomočnik"}
        </button>
      </div>

      {tab === "modules" && (
        <div style={{ display: "grid", gap: 6 }}>
          {gateMsg && <p role="status" style={{ margin: 0, padding: 8, border: "1px solid var(--line)", borderRadius: 8 }}>{gateMsg}</p>}
          {["core_ledger", "inventory_bom", "production_wo", "vat_ddv", "banking", "dms_archive", "uvd_studio"].map((mod) => {
            const on = activeModules.includes(mod);
            return (
              <div key={mod} style={{ display: "flex", justifyContent: "space-between", alignItems: "center", padding: 8, border: "1px solid var(--line)", borderRadius: 8 }}>
                <span><b>{mod}</b> · {on ? (lang === "en" ? "Active" : "Aktiven") : (lang === "en" ? "Inactive" : "Neaktiven")}</span>
                <button type="button" className={on ? "secondary" : "primary"} onClick={() => toggleModule(mod)}>
                  {on ? (lang === "en" ? "Deactivate" : "Deaktiviraj") : (lang === "en" ? "Activate" : "Aktiviraj")}
                </button>
              </div>
            );
          })}
        </div>
      )}

      {tab === "academy" && (
        <div style={{ display: "grid", gap: 8 }}>
          <input
            type="search"
            value={academyQuery}
            onChange={(e) => setAcademyQuery(e.target.value)}
            placeholder={lang === "en" ? "Search procedures (e.g. VAT, BOM, DMS)…" : "Išči postopke (npr. DDV, BOM, DMS) …"}
            style={{ padding: 7, borderRadius: 8, border: "1px solid var(--line)", background: "var(--bg2)", color: "var(--text)" }}
          />
          {academyResults.map((item) => (
            <div key={item.id} style={{ padding: 9, border: "1px solid var(--line)", borderRadius: 8 }}>
              <b>{item.title}</b> <small style={{ color: "var(--muted)" }}>({item.level})</small>
              <p style={{ margin: "4px 0 0", color: "var(--muted)", fontSize: 10 }}>{item.summary}</p>
            </div>
          ))}
        </div>
      )}

      {tab === "ai" && (
        <div style={{ display: "grid", gap: 8 }}>
          <label style={{ fontSize: 10 }}>
            {lang === "en" ? "Document draft title:" : "Naslov osnutka dokumenta:"}{" "}
            <input
              type="text"
              value={docTitle}
              onChange={(e) => setDocTitle(e.target.value)}
              style={{ width: "100%", marginTop: 4, padding: 7, borderRadius: 8, border: "1px solid var(--line)", background: "var(--bg2)", color: "var(--text)" }}
            />
          </label>
          <div style={{ padding: 9, border: "1px solid var(--line)", borderRadius: 8, fontSize: 10 }}>
            <b>{lang === "en" ? "Classification proposal" : "Predlog razvrstitve"}:</b> {aiDraft.suggestedClass} ({Math.round(aiDraft.confidence * 100)} %) — <i>proposalOnly / requiresHumanReview</i>
          </div>
          <div style={{ padding: 9, border: "1px solid var(--line)", borderRadius: 8, fontSize: 10 }}>
            <b>{anomalyReport.summary}</b>
            <ul style={{ margin: "6px 0 0", paddingLeft: 16 }}>
              {anomalyReport.anomalies.map((a) => (
                <li key={a.code}>{a.message}</li>
              ))}
            </ul>
          </div>
        </div>
      )}
    </article>
  );
}
