"use client";
import { useEffect, useState } from "react";
import { createDmsArchiveEngine } from "./dmsArchiveEngine.mjs";
import { createDmsApprovalWorkflow } from "./dmsApprovalWorkflow.mjs";

export default function DmsArchiveGuardPanel({ companyId = 1 }) {
  const [status, setStatus] = useState("");
  const [busy, setBusy] = useState(false);
  const [result, setResult] = useState(null);

  useEffect(() => {
    setStatus("");
    setResult(null);
  }, [companyId]);

  const runVerification = async () => {
    setBusy(true);
    try {
      const tenantId = `demo-co-${companyId}`;
      const archiver = { tenantId, userId: "dms-operator", permissions: ["dms.write", "dms.read", "dms.approve", "dms.post"] };
      const reviewer = { tenantId, userId: "dms-reviewer", permissions: ["dms.read", "dms.approve", "dms.post"] };

      const archive = createDmsArchiveEngine();
      const workflow = createDmsApprovalWorkflow();
      const docId = `DOC-${companyId}-2026-01`;

      const created = await archive.createDocument({
        ctx: archiver,
        docId,
        docClass: "incoming_invoice",
        title: `Sintetični prejeti račun (${companyId})`,
        content: JSON.stringify({ docId, netCents: 10000, vatRate: "9.5" }),
        ocrExtracted: { totalCents: 10950, supplier: "Dobavitelj X" },
      });

      const blockedOcr = archive.linkPostedJournal({ ctx: reviewer, docId, journalEntryId: "GL-PR-1" });
      archive.confirmOcrReview({ ctx: reviewer, docId });

      workflow.submitForApproval({ ctx: archiver, docId, note: "Za pregled" });
      const selfApprove = workflow.decide({ ctx: archiver, docId, decision: "approved" });
      const independentApprove = workflow.decide({ ctx: reviewer, docId, decision: "approved" });
      const posted = archive.linkPostedJournal({ ctx: reviewer, docId, journalEntryId: "GL-PR-1" });
      const mutateAfterPost = await archive.addVersion({
        ctx: archiver,
        docId,
        title: "Poskus spremembe knjiženega",
        content: "{}",
      });

      setResult({
        docId,
        sha256: created.document.sha256,
        blockedOcrReason: blockedOcr.reason,
        selfApproveReason: selfApprove.reason,
        independentApproved: independentApprove.ok,
        postedOk: posted.ok,
        immutableReason: mutateAfterPost.reason,
      });
      setStatus("Preverjanje DMS arhiva, OCR vrata, neodvisne odobritve in nespremenljivosti uspešno zaključeno (sintetično).");
    } catch (err) {
      setStatus(`Napaka DMS preverjanja: ${String(err?.message || err)}`);
    } finally {
      setBusy(false);
    }
  };

  return (
    <article
      className="docCard"
      data-testid="dms-archive-guard-panel"
      style={{ marginTop: 10, padding: 14 }}
    >
      <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", justifyContent: "space-between", gap: 8 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>DMS digitalni arhiv, OCR vrata in ločitev dolžnosti (SP07 / B02)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Podjetje {companyId} · SHA-256 integriteta · blokada knjiženja pred OCR pregledom · zaščita knjiženih dokumentov
          </small>
        </div>
        <button type="button" className="primary" disabled={busy} onClick={runVerification}>
          {busy ? "Preverjam …" : "Preveri DMS varnostne kontrole"}
        </button>
      </div>
      {status && (
        <p role="status" style={{ fontSize: 10, padding: 8, marginTop: 8, border: "1px solid var(--line)", borderRadius: 8 }}>
          {status}
        </p>
      )}
      {result && (
        <div style={{ display: "grid", gap: 5, marginTop: 8, fontSize: 10 }}>
          <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 5 }}>
            <span>Dokument / SHA-256</span><b>{result.docId} · {result.sha256?.slice(0, 16)}…</b>
          </div>
          <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 5 }}>
            <span>Knjiženje pred OCR pregledom</span><b>{result.blockedOcrReason}</b>
          </div>
          <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 5 }}>
            <span>Samoodobritev</span><b>{result.selfApproveReason}</b>
          </div>
          <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 5 }}>
            <span>Neodvisna odobritev / knjiženje</span><b>{result.independentApproved && result.postedOk ? "OK" : "NAPAKA"}</b>
          </div>
          <div style={{ display: "flex", justifyContent: "space-between", borderTop: "1px solid var(--line)", paddingTop: 5 }}>
            <span>Sprememba po knjiženju</span><b>{result.immutableReason}</b>
          </div>
        </div>
      )}
    </article>
  );
}
