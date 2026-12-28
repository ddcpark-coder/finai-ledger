"use client";
import { useEffect, useMemo, useState } from "react";
import { euro } from "../issued/demoInvoice.mjs";
import {
  importSyntheticBankStatement,
  reconcileStatementTransactions,
  exportReconciliationCsv,
} from "./syntheticBankReconciliation.mjs";
import { createLedgerEntryGuard } from "../accounting/ledgerEntryGuard.mjs";
import { createAutoPostingProposalQueue } from "./autoPostingProposals.mjs";

const SAMPLE_ROWS_BY_COMPANY = {
  1: [
    { id: "SYN-IMP-101", bookingDate: "2026-12-20", amount: "1220,00", reference: "SI12 2026-0054", counterpartyName: "ABC d.o.o." },
    { id: "SYN-IMP-102", bookingDate: "2026-12-21", amount: "1000,00", reference: "SI12 2026-0053", counterpartyName: "Gamma d.o.o." },
    { id: "SYN-IMP-103", bookingDate: "2026-12-22", amount: "350,00", reference: "SI12 P-2026-88021", counterpartyName: "Petrol d.d." },
    { id: "=SYN-IMP-104", bookingDate: "2026-12-23", amount: "-150,00", reference: "NEZNAN", counterpartyName: "Neznano" },
  ],
  2: [
    { id: "SYN-IMP-B01", bookingDate: "2026-12-20", amount: "-85,00", reference: "SI12 TEST-B-001", counterpartyName: "Dobavitelj B" },
  ],
  3: [
    { id: "SYN-IMP-C01", bookingDate: "2026-12-20", amount: "150,00", reference: "SI12 TEST-C-001", counterpartyName: "Kupec C" },
  ],
};

export default function SyntheticStatementProposalsPanel({ companyId = 1, openItems = [] }) {
  const tenantId = `demo-co-${companyId}`;
  const engine = useMemo(() => {
    const ledgerGuard = createLedgerEntryGuard();
    const queue = createAutoPostingProposalQueue({ ledgerGuard });
    return { ledgerGuard, queue };
  }, [companyId]);

  const [fingerprints, setFingerprints] = useState([]);
  const [imported, setImported] = useState([]);
  const [proposals, setProposals] = useState([]);
  const [lastCsv, setLastCsv] = useState("");
  const [statusMsg, setStatusMsg] = useState("");

  useEffect(() => {
    setFingerprints([]);
    setImported([]);
    setProposals([]);
    setLastCsv("");
    setStatusMsg("");
  }, [companyId]);

  const companyOpenItems = useMemo(
    () => openItems.filter((x) => x.companyId === companyId),
    [openItems, companyId]
  );

  const reconciliation = useMemo(() => {
    if (!imported.length) return null;
    return reconcileStatementTransactions({
      companyId,
      transactions: imported,
      openItems: companyOpenItems,
    });
  }, [companyId, imported, companyOpenItems]);

  const proposerCtx = { tenantId, userId: "operator-a", permissions: ["accounting.propose", "accounting.read"] };
  const reviewerCtx = { tenantId, userId: "reviewer-b", permissions: ["ledger.post", "accounting.read"] };
  const selfCtx = { tenantId, userId: "operator-a", permissions: ["accounting.propose", "ledger.post", "accounting.read"] };

  const handleImport = () => {
    const rows = SAMPLE_ROWS_BY_COMPANY[companyId] ?? SAMPLE_ROWS_BY_COMPANY[1];
    const result = importSyntheticBankStatement({
      companyId,
      statementId: `SYN-STMT-${companyId}-2026-12`,
      iban: `SI56 0000 0000 0000 00${companyId}`,
      rows,
      existingFingerprints: new Set(fingerprints),
    });
    setFingerprints(result.nextFingerprints);
    if (result.imported.length) {
      setImported((prev) => [...prev, ...result.imported]);
    }
    setStatusMsg(
      `Uvoz zaključen (sintetično): ${result.imported.length} novih, ${result.duplicates.length} podvojenih preskočenih, ${result.rejected.length} zavrnjenih. SHA-256: ${result.statementDigest.slice(0, 16)}…`
    );
  };

  const handleExportCsv = () => {
    if (!reconciliation) return;
    setLastCsv(exportReconciliationCsv(reconciliation));
    setStatusMsg("Pripravljen CWE-1236 varni CSV izvoz usklajevanja (sintetično).");
  };

  const handlePropose = (row) => {
    const id = `PROP-${row.transactionId}`;
    const res = engine.queue.proposeFromBankMatch({
      ctx: proposerCtx,
      proposalId: id,
      period: "2026-12",
      reconciliationRow: row,
    });
    if (!res.ok) {
      setStatusMsg(`Predlog zavrnjen: ${res.reason}`);
      return;
    }
    setProposals((prev) => [...prev, res.proposal]);
    setStatusMsg(`Ustvarjen predlog knjiženja ${id} (stanje: čaka neodvisni pregled).`);
  };

  const handleApprove = (proposalId, useSelf) => {
    const res = engine.queue.approveAndPost({
      ctx: useSelf ? selfCtx : reviewerCtx,
      proposalId,
    });
    if (!res.ok) {
      setStatusMsg(`Potrditev zavrnjena (${useSelf ? "samopotrjevanje" : "pregledovalec"}): ${res.reason}`);
      return;
    }
    setProposals((prev) => prev.map((p) => (p.proposalId === proposalId ? res.proposal : p)));
    setStatusMsg(
      `Neodvisni pregledovalec potrdil predlog ${proposalId} → uravnotežena temeljnica ${res.entry.entryId} (${euro(res.entry.totalDebitCents)}).`
    );
  };

  return (
    <article
      className="bankCard"
      data-testid="synthetic-bank-proposals-panel"
      style={{ marginTop: 10, padding: 14 }}
    >
      <div className="bankHead" style={{ padding: "0 0 10px", marginBottom: 10 }}>
        <div>
          <h3 style={{ margin: 0, fontSize: 12 }}>Sintetični uvoz izpiska in predlogi knjiženja (Phase D)</h3>
          <small style={{ color: "var(--muted)", fontSize: 10 }}>
            Lokalni sintetični modul · SHA-256 deduplikacija · obvezen neodvisni pregled · brez povezave z banko
          </small>
        </div>
        <div className="bankTools">
          <button type="button" className="primary" onClick={handleImport}>
            Uvozi sintetični izpisek
          </button>
          <button type="button" className="secondary" disabled={!reconciliation} onClick={handleExportCsv}>
            Pripravi varni CSV
          </button>
        </div>
      </div>

      {statusMsg && (
        <p role="status" style={{ fontSize: 10, padding: 8, border: "1px solid var(--line)", borderRadius: 8, margin: "0 0 10px" }}>
          {statusMsg}
        </p>
      )}

      {reconciliation && (
        <>
          <div className="accountStrip" style={{ padding: "0 0 10px" }}>
            <div><small>Usklajeno</small><b>{reconciliation.summary.matchedCount}</b></div>
            <div><small>Delno / preplačilo</small><b>{reconciliation.summary.partialCount} / {reconciliation.summary.overpaymentCount}</b></div>
            <div><small>Neusklajeno</small><b>{reconciliation.summary.unmatchedCount}</b></div>
          </div>
          <div style={{ display: "grid", gap: 6 }}>
            {reconciliation.results.map((row) => {
              const existing = proposals.find((p) => p.transactionId === row.transactionId);
              const eligible = row.status === "matched_full" || row.status === "matched_partial";
              return (
                <div
                  key={row.fingerprint}
                  style={{
                    display: "flex",
                    flexWrap: "wrap",
                    alignItems: "center",
                    justifyContent: "space-between",
                    gap: 8,
                    padding: 8,
                    border: "1px solid var(--line)",
                    borderRadius: 9,
                    fontSize: 10,
                  }}
                >
                  <div>
                    <b>{row.transactionId}</b> · {row.status} · {euro(row.amountCents)}
                    {row.reference ? ` · sklic ${row.reference}` : ""}
                  </div>
                  <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                    {eligible && !existing && (
                      <button type="button" className="secondary" onClick={() => handlePropose(row)}>
                        Pripravi predlog knjiženja
                      </button>
                    )}
                    {existing && existing.status === "review_required" && (
                      <>
                        <button type="button" className="secondary" onClick={() => handleApprove(existing.proposalId, true)}>
                          Preizkusi samopotrjevanje
                        </button>
                        <button type="button" className="primary" onClick={() => handleApprove(existing.proposalId, false)}>
                          Potrdi (neodvisni pregledovalec)
                        </button>
                      </>
                    )}
                    {existing && existing.status === "posted" && (
                      <span className="matchState good">Knjiženo (sintetično) · {existing.postedEntryId}</span>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        </>
      )}

      {lastCsv && (
        <pre style={{ marginTop: 10, padding: 8, borderRadius: 8, border: "1px solid var(--line)", fontSize: 9, overflowX: "auto" }}>
          {lastCsv}
        </pre>
      )}
    </article>
  );
}
