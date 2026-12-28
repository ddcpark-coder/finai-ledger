"use client";
import { useEffect, useState } from "react";
import { euro } from "../issued/demoInvoice.mjs";
import { createBomMrpEngine } from "./bomMrpEngine.mjs";

export default function BomMrpPanel({ companyId = 1 }) {
  const [demandQty, setDemandQty] = useState(3);
  const [plan, setPlan] = useState(null);
  const [cycleCheck, setCycleCheck] = useState("");

  useEffect(() => {
    setPlan(null);
    setCycleCheck("");
  }, [companyId]);

  const runMrp = () => {
    const tenantId = `demo-co-${companyId}`;
    const mrp = createBomMrpEngine();
    mrp.registerBom({
      tenantId,
      parentSku: "FRAME-SUB",
      components: [
        { componentSku: "BOLT-M6", qtyMilliPerUnit: 4000, unit: "kos", unitCostCents: 200 },
        { componentSku: "STEEL-BAR", qtyMilliPerUnit: 2000, unit: "m", unitCostCents: 500 },
      ],
    });
    mrp.registerBom({
      tenantId,
      parentSku: "UNIT-PRO",
      components: [
        { componentSku: "FRAME-SUB", qtyMilliPerUnit: 1000, unit: "kos", unitCostCents: 0 },
        { componentSku: "MANUAL", qtyMilliPerUnit: 1000, unit: "kos", unitCostCents: 100 },
      ],
    });
    const cycleRes = mrp.registerBom({
      tenantId,
      parentSku: "STEEL-BAR",
      components: [{ componentSku: "UNIT-PRO", qtyMilliPerUnit: 1000 }],
    });
    setCycleCheck(cycleRes.ok ? "NAPAKA" : `Zavrnjen cikel: ${cycleRes.reason}`);

    const qtyMilli = Math.max(1, Math.round(demandQty)) * 1000;
    const res = mrp.computeMrpRequirements({
      tenantId,
      parentSku: "UNIT-PRO",
      demandQtyMilli: qtyMilli,
      inventory: {
        "BOLT-M6": { onHandMilli: 2000, onOrderMilli: 3000 },
        "STEEL-BAR": { onHandMilli: 6000, onOrderMilli: 0 },
        MANUAL: { onHandMilli: 3000, onOrderMilli: 0 },
      },
    });
    setPlan(res);
  };

  return (
    <article className="icard" data-testid="bom-mrp-panel" style={{ marginTop: 10, padding: 14 }}>
      <div className="ihead" style={{ padding: "0 0 10px", marginBottom: 8 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>Večnivojski BOM in MRP predlogi nabave (SP07 B03)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Podjetje {companyId} · natančne količine (qtyMilli) in centi · brez samodejnega naročanja
          </small>
        </div>
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
          <label style={{ fontSize: 10 }}>
            Količina (kos):{" "}
            <input
              type="number"
              min="1"
              max="500"
              value={demandQty}
              onChange={(e) => setDemandQty(Math.max(1, Number(e.target.value) || 1))}
              style={{ width: 64, padding: 5, borderRadius: 7, border: "1px solid var(--line)", background: "var(--bg2)", color: "var(--text)" }}
            />
          </label>
          <button type="button" className="primary" onClick={runMrp}>
            Izračunaj MRP
          </button>
        </div>
      </div>

      {cycleCheck && (
        <p role="status" style={{ fontSize: 10, padding: 7, border: "1px solid var(--line)", borderRadius: 8, margin: "0 0 8px" }}>
          Kontrola ciklov BOM: <b>{cycleCheck}</b>
        </p>
      )}

      {plan?.ok && (
        <div style={{ display: "grid", gap: 6, fontSize: 10 }}>
          {plan.requirements.map((r) => (
            <div key={r.sku} className="line">
              <span>
                <b>{r.sku}</b> · bruto {(r.grossQtyMilli / 1000).toFixed(3)} {r.unit} · zaloga {(r.onHandMilli / 1000).toFixed(3)} · naročeno {(r.onOrderMilli / 1000).toFixed(3)}
              </span>
              <b style={{ color: r.netShortageMilli > 0 ? "var(--warn)" : "var(--ok)" }}>
                {r.netShortageMilli > 0
                  ? `Manko ${(r.netShortageMilli / 1000).toFixed(3)} ${r.unit} (${euro(r.estimatedCostCents)})`
                  : "Zadostuje"}
              </b>
            </div>
          ))}
          <div className="line" style={{ borderTop: "1px solid var(--line)", paddingTop: 6 }}>
            <span>Ocenjena nabava (predlogi: {plan.proposals.length}, samodejno naročeno: NE)</span>
            <b>{euro(plan.totalEstimatedPurchaseCents)}</b>
          </div>
        </div>
      )}
    </article>
  );
}
