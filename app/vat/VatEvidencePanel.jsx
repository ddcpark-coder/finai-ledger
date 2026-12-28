"use client";
import { useEffect, useMemo, useState } from "react";
import { euro } from "../issued/demoInvoice.mjs";
import { buildVatEvidenceSummary } from "../accounting/vatEvidenceLedger.mjs";

const SAMPLE_VAT_RECORDS = [
  { tenantId: "demo-co-1", period: "2026-12", status: "posted", direction: "output", netCents: 100000, vatRateKey: "22" },
  { tenantId: "demo-co-1", period: "2026-12", status: "posted", direction: "output", netCents: 20000, vatRateKey: "9.5" },
  { tenantId: "demo-co-1", period: "2026-12", status: "posted", direction: "output", netCents: 10000, vatRateKey: "5" },
  { tenantId: "demo-co-1", period: "2026-12", status: "posted", direction: "input", netCents: 50000, vatRateKey: "22" },
  { tenantId: "demo-co-1", period: "2026-12", status: "posted", direction: "input", netCents: 10000, vatRateKey: "0" },
  { tenantId: "demo-co-1", period: "2026-12", status: "draft", direction: "output", netCents: 50000, vatRateKey: "22" },
  { tenantId: "demo-co-2", period: "2026-12", status: "posted", direction: "output", netCents: 40000, vatRateKey: "22" },
  { tenantId: "demo-co-3", period: "2026-12", status: "posted", direction: "output", netCents: 15000, vatRateKey: "22" },
];

export default function VatEvidencePanel({ companyId = 1 }) {
  const [period, setPeriod] = useState("2026-12");
  const tenantId = `demo-co-${companyId}`;

  useEffect(() => {
    setPeriod("2026-12");
  }, [companyId]);

  const summary = useMemo(
    () => buildVatEvidenceSummary(SAMPLE_VAT_RECORDS, { tenantId, period }),
    [tenantId, period]
  );

  return (
    <article
      className="vatCard"
      data-testid="vat-evidence-panel"
      style={{ marginTop: 10, padding: 14, border: "1px solid var(--line)", borderRadius: 14, background: "linear-gradient(155deg,var(--panel),var(--panel2))" }}
    >
      <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", justifyContent: "space-between", gap: 8, marginBottom: 10 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>DDV-O evidenca po stopnjah (SP07 B01 · sintetično)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Podjetje {companyId} · vključeno: {summary.includedCount} · preskočenih osnutkov: {summary.skippedUnpostedCount} · brez oddaje na eDavke
          </small>
        </div>
        <select
          aria-label="Obdobje DDV-O"
          value={period}
          onChange={(e) => setPeriod(e.target.value)}
          style={{ padding: 6, borderRadius: 8, border: "1px solid var(--line)", background: "var(--bg2)", color: "var(--text)", fontSize: 10 }}
        >
          <option value="2026-12">2026-12</option>
          <option value="2026-11">2026-11</option>
        </select>
      </div>

      <div style={{ display: "grid", gap: 6, fontSize: 10 }}>
        {Object.values(summary.byRate).map((row) => (
          <div key={row.rateKey} style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 6 }}>
            <span>Stopnja <b>{row.rateKey} %</b></span>
            <span>
              Izhodni: {euro(row.outputVatCents)} (osnova {euro(row.outputNetCents)}) · Vstopni: {euro(row.inputVatCents)}
            </span>
          </div>
        ))}
        <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 8 }}>
          <b>Neto DDV ({summary.totals.position === "payable" ? "obveznost" : summary.totals.position === "refundable" ? "presežek" : "izravnano"})</b>
          <b>{euro(summary.totals.netVatPayableCents)}</b>
        </div>
      </div>
    </article>
  );
}
