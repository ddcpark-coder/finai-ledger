"use client";
import { useEffect, useState } from "react";
import { sha256SyncHex } from "../lib/sha256Sync.mjs";
import { createMaterialTraceabilityLedger } from "./materialTraceabilityLink.mjs";

export default function MaterialTraceabilityPanel({ companyId = 1 }) {
  const [chain, setChain] = useState(null);
  const [notice, setNotice] = useState("");

  useEffect(() => {
    setChain(null);
    setNotice("");
  }, [companyId]);

  const runDemoChain = () => {
    const tenantId = `demo-co-${companyId}`;
    const ctx = {
      tenantId,
      userId: "ops-user",
      permissions: ["inventory.write", "inventory.read", "production.write", "delivery.link", "invoice.link"],
    };
    const tr = createMaterialTraceabilityLedger();
    const sig = sha256SyncHex(`synthetic-signature-${companyId}-DN-2026-0048`);

    tr.registerMaterialLot({
      ctx,
      lotId: `LOT-${companyId}-ALU-01`,
      sku: "ALU-SHEET",
      unit: "m2",
      qtyMilli: 10000,
      unitCostCents: 2500,
    });
    tr.createWorkOrder({
      ctx,
      workOrderId: `WO-${companyId}-2026-0048`,
      outputSku: "PANEL-X",
      unit: "kos",
      producedQtyMilli: 5000,
    });
    tr.consumeLotIntoWorkOrder({
      ctx,
      lotId: `LOT-${companyId}-ALU-01`,
      workOrderId: `WO-${companyId}-2026-0048`,
      qtyMilli: 4000,
    });
    tr.linkSignedDeliveryNote({
      ctx,
      deliveryNoteId: `DN-${companyId}-2026-0048`,
      workOrderId: `WO-${companyId}-2026-0048`,
      deliveredQtyMilli: 3000,
      signatureSha256: sig,
    });
    const inv = tr.linkIssuedInvoice({
      ctx,
      invoiceId: `IR-${companyId}-2026-0054`,
      deliveryNoteId: `DN-${companyId}-2026-0048`,
      invoicedQtyMilli: 3000,
    });
    const built = tr.buildTraceabilityChain({ ctx, invoiceId: `IR-${companyId}-2026-0054` });
    setChain(built);
    setNotice(
      `Veriga sledljivosti preverjena (sintetično). Prstni odtis: ${inv.invoiceLink.sourceFingerprint.slice(0, 16)}…`
    );
  };

  return (
    <article
      className="pcard"
      data-testid="material-traceability-panel"
      style={{ marginTop: 10, padding: 14 }}
    >
      <div className="phead" style={{ padding: "0 0 10px", marginBottom: 8 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>Sledljivost materiala: LOT → DN → podpisana dobavnica → račun (Phase D.2)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Podjetje {companyId} · natančne količine v tisočinkah (milli-units) in centih · SHA-256 dokaz podpisa
          </small>
        </div>
        <button type="button" className="primary" onClick={runDemoChain}>
          Preveri verigo sledljivosti
        </button>
      </div>
      {notice && (
        <p role="status" style={{ fontSize: 10, padding: 8, border: "1px solid var(--line)", borderRadius: 8, margin: "0 0 8px" }}>
          {notice}
        </p>
      )}
      {chain && (
        <div style={{ display: "grid", gap: 6, fontSize: 10 }}>
          <div className="line">
            <span>Porabljeni LOT</span>
            <b>{chain.consumedLots[0]?.lotId} · {(chain.consumedLots[0]?.qtyMilli / 1000).toFixed(3)} {chain.consumedLots[0]?.unit}</b>
          </div>
          <div className="line">
            <span>Delovni nalog</span>
            <b>{chain.workOrder.workOrderId} · proizvedeno {(chain.workOrder.producedQtyMilli / 1000).toFixed(3)} {chain.workOrder.unit}</b>
          </div>
          <div className="line">
            <span>Podpisana dobavnica</span>
            <b>{chain.deliveryNote.deliveryNoteId} · SHA-256 {chain.deliveryNote.signatureSha256.slice(0, 16)}…</b>
          </div>
          <div className="line">
            <span>Povezani izdani račun</span>
            <b>{chain.invoice.invoiceId} · strošek materiala {(chain.totalMaterialCostCents / 100).toFixed(2)} €</b>
          </div>
        </div>
      )}
    </article>
  );
}
