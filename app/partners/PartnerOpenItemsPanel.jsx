"use client";
import { useEffect, useMemo, useState } from "react";
import { euro } from "../issued/demoInvoice.mjs";
import { createPartnerDirectory } from "./partnerDirectory.mjs";
import { summarizePartnerOpenItems, exportPartnerOpenItemsCsv } from "./partnerOpenItems.mjs";

const SAMPLE_OPEN_ITEMS = [
  { tenantId: "demo-co-1", docId: "IR-2026-0054", partnerId: "P-ABC", partnerName: "ABC d.o.o.", dueDate: "2026-12-30", grossCents: 122000, paidCents: 0 },
  { tenantId: "demo-co-1", docId: "IR-2026-0053", partnerId: "P-ABC", partnerName: "ABC d.o.o.", dueDate: "2026-11-15", grossCents: 244000, paidCents: 100000 },
  { tenantId: "demo-co-1", docId: "=IR-RISK-01", partnerId: "P-ABC", partnerName: "ABC d.o.o.", dueDate: "2026-09-01", grossCents: 91500, paidCents: 0 },
  { tenantId: "demo-co-2", docId: "IR-B-001", partnerId: "P-B1", partnerName: "Partner B", dueDate: "2026-12-10", grossCents: 8500, paidCents: 0 },
  { tenantId: "demo-co-3", docId: "IR-C-001", partnerId: "P-C1", partnerName: "Partner C", dueDate: "2026-12-20", grossCents: 15000, paidCents: 0 },
];

export default function PartnerOpenItemsPanel({ companyId = 1 }) {
  const tenantId = `demo-co-${companyId}`;
  const [creditLimitEur, setCreditLimitEur] = useState(3000);
  const [csvPreview, setCsvPreview] = useState("");

  useEffect(() => {
    setCsvPreview("");
  }, [companyId]);

  const directory = useMemo(() => {
    const dir = createPartnerDirectory();
    dir.upsertPartner({
      tenantId,
      partnerId: `P-CO-${companyId}`,
      name: companyId === 1 ? "ABC d.o.o." : `Sintetični partner ${companyId}`,
      role: "customer",
      creditLimitCents: creditLimitEur * 100,
      contacts: [{ name: "Kontakt prodaja", email: `demo${companyId}@example.invalid` }],
      linkedDocs: [
        { type: "quote", id: `PON-${companyId}-001` },
        { type: "order", id: `NAR-${companyId}-001` },
        { type: "delivery", id: `DOB-${companyId}-0048` },
        { type: "invoice", id: `IR-${companyId}-0054` },
      ],
    });
    return dir;
  }, [tenantId, companyId, creditLimitEur]);

  const partner = directory.getPartner({ tenantId, partnerId: `P-CO-${companyId}` });
  const summary = useMemo(
    () =>
      summarizePartnerOpenItems(SAMPLE_OPEN_ITEMS, {
        tenantId,
        asOfDate: "2026-12-28",
        creditLimitCents: creditLimitEur * 100,
      }),
    [tenantId, creditLimitEur]
  );

  return (
    <article
      className="partnerCard"
      data-testid="partner-open-items-panel"
      style={{ marginTop: 10, padding: 14 }}
    >
      <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", justifyContent: "space-between", gap: 8, marginBottom: 10 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>Odprte postavke, starostna analiza in kreditni limit (SP07 / B01)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Podjetje {companyId} · sintetični podatki · CWE-1236 varni CSV izvoz · brez VIES/AJPES
          </small>
        </div>
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
          <label style={{ fontSize: 10 }}>
            Kreditni limit (€):{" "}
            <input
              type="number"
              min="0"
              step="100"
              value={creditLimitEur}
              onChange={(e) => setCreditLimitEur(Math.max(0, Number(e.target.value) || 0))}
              style={{ width: 90, padding: 5, borderRadius: 7, border: "1px solid var(--line)", background: "var(--bg2)", color: "var(--text)" }}
            />
          </label>
          <button
            type="button"
            className="secondary"
            onClick={() => setCsvPreview(exportPartnerOpenItemsCsv(SAMPLE_OPEN_ITEMS, { tenantId }))}
          >
            Izvozi varni CSV
          </button>
        </div>
      </div>

      <div style={{ display: "grid", gridTemplateColumns: "repeat(auto-fit,minmax(120px,1fr))", gap: 7, fontSize: 10 }}>
        <div style={{ border: "1px solid var(--line)", borderRadius: 9, padding: 8, background: "var(--bg2)" }}>
          <small style={{ color: "var(--muted)", display: "block" }}>Skupaj odprto</small>
          <b>{euro(summary.totalOpenCents)}</b>
        </div>
        <div style={{ border: "1px solid var(--line)", borderRadius: 9, padding: 8, background: "var(--bg2)" }}>
          <small style={{ color: "var(--muted)", display: "block" }}>Nezapadlo</small>
          <b>{euro(summary.buckets.current)}</b>
        </div>
        <div style={{ border: "1px solid var(--line)", borderRadius: 9, padding: 8, background: "var(--bg2)" }}>
          <small style={{ color: "var(--muted)", display: "block" }}>1–30 / 31–60 dni</small>
          <b>{euro(summary.buckets.d1_30)} / {euro(summary.buckets.d31_60)}</b>
        </div>
        <div style={{ border: "1px solid var(--line)", borderRadius: 9, padding: 8, background: "var(--bg2)" }}>
          <small style={{ color: "var(--muted)", display: "block" }}>61–90 / 90+ dni</small>
          <b>{euro(summary.buckets.d61_90)} / {euro(summary.buckets.d90_plus)}</b>
        </div>
        <div style={{ border: "1px solid var(--line)", borderRadius: 9, padding: 8, background: "var(--bg2)" }}>
          <small style={{ color: "var(--muted)", display: "block" }}>Kreditni limit</small>
          <b style={{ color: summary.creditLimitExceeded ? "var(--danger)" : "var(--ok)" }}>
            {summary.creditLimitExceeded ? "PRESEŽEN" : "V mejah"}
          </b>
        </div>
      </div>

      {partner && (
        <p style={{ fontSize: 10, color: "var(--muted)", margin: "10px 0 0" }}>
          Povezana veriga dokumentov ({partner.name}):{" "}
          {partner.linkedDocs.map((d) => `${d.type}:${d.id}`).join(" → ")}
        </p>
      )}

      {csvPreview && (
        <pre style={{ marginTop: 8, padding: 8, borderRadius: 8, border: "1px solid var(--line)", fontSize: 9, overflowX: "auto" }}>
          {csvPreview}
        </pre>
      )}
    </article>
  );
}
