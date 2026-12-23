import test from "node:test";
import assert from "node:assert/strict";
import {
  importSyntheticBankStatement,
  reconcileStatementTransactions,
  exportReconciliationCsv,
} from "../../app/banking/syntheticBankReconciliation.mjs";
import { createLedgerEntryGuard } from "../../app/accounting/ledgerEntryGuard.mjs";
import { createAutoPostingProposalQueue } from "../../app/banking/autoPostingProposals.mjs";

const proposer = {
  tenantId: "demo-co-1",
  userId: "user-proposer",
  permissions: ["accounting.propose", "accounting.read"],
};
const reviewer = {
  tenantId: "demo-co-1",
  userId: "user-reviewer",
  permissions: ["ledger.post", "ledger.close_period", "accounting.read"],
};
const selfPoster = {
  tenantId: "demo-co-1",
  userId: "user-proposer",
  permissions: ["accounting.propose", "ledger.post", "accounting.read"],
};

test("Phase D: synthetic bank import deduplicates rows, enforces tenant isolation & integer cents", () => {
  const first = importSyntheticBankStatement({
    companyId: 1,
    statementId: "SYN-2026-12-01",
    iban: "SI56 0000 0000 0000 001",
    rows: [
      { id: "tx-1", bookingDate: "2026-12-20", amount: "122,00", reference: "SI12 202600015", counterpartyName: "Alfa d.o.o." },
      { id: "tx-1", bookingDate: "2026-12-20", amount: "122,00", reference: "SI12 202600015", counterpartyName: "Alfa d.o.o." },
      { id: "tx-bad-tenant", companyId: 2, bookingDate: "2026-12-20", amount: "50.00", reference: "SI12 99999" },
      { id: "tx-bad-amt", bookingDate: "2026-12-20", amount: "abc", reference: "SI12 12345" },
    ],
  });

  assert.equal(first.ok, true);
  assert.equal(first.imported.length, 1);
  assert.equal(first.imported[0].amountCents, 12200);
  assert.equal(first.duplicates.length, 1);
  assert.equal(first.rejected.length, 2);

  // Re-importing same statement with existingFingerprints yields zero new imports.
  const second = importSyntheticBankStatement({
    companyId: 1,
    statementId: "SYN-2026-12-01",
    iban: "SI56 0000 0000 0000 001",
    rows: [{ id: "tx-1", bookingDate: "2026-12-20", amountCents: 12200, reference: "SI12 202600015" }],
    existingFingerprints: new Set(first.nextFingerprints),
  });
  assert.equal(second.imported.length, 0);
  assert.equal(second.duplicates.length, 1);
});

test("Phase D: reconciliation classifies full, partial, overpayment & unmatched, with formula-safe CSV", () => {
  const imp = importSyntheticBankStatement({
    companyId: 1,
    statementId: "SYN-REC-01",
    iban: "SI56000000000000001",
    rows: [
      { id: "tx-full", bookingDate: "2026-12-20", amountCents: 12200, reference: "SI12 20260001" },
      { id: "tx-part", bookingDate: "2026-12-20", amountCents: 5000, reference: "SI12 20260002" },
      { id: "tx-over", bookingDate: "2026-12-20", amountCents: 15000, reference: "SI12 20260003" },
      { id: "=tx-unmatched", bookingDate: "2026-12-20", amountCents: -2500, reference: "UNKNOWN" },
    ],
  });

  const openItems = [
    { id: "inv-1", companyId: 1, currency: "EUR", direction: "credit", reference: "20260001", partner: "Alfa", openCents: 12200 },
    { id: "inv-2", companyId: 1, currency: "EUR", direction: "credit", reference: "20260002", partner: "Beta", openCents: 10000 },
    { id: "inv-3", companyId: 1, currency: "EUR", direction: "credit", reference: "20260003", partner: "Gama", openCents: 10000 },
  ];

  const rec = reconcileStatementTransactions({ companyId: 1, transactions: imp.imported, openItems });
  assert.equal(rec.summary.matchedCount, 2);
  assert.equal(rec.summary.partialCount, 1);
  assert.equal(rec.summary.overpaymentCount, 1);
  assert.equal(rec.summary.unmatchedCount, 1);
  assert.equal(rec.results[0].status, "matched_full");
  assert.equal(rec.results[1].status, "matched_partial");
  assert.equal(rec.results[2].status, "overpayment_review_required");
  assert.equal(rec.results[2].overpaymentCents, 5000);
  assert.equal(rec.results[3].status, "unmatched");

  const csv = exportReconciliationCsv(rec);
  assert.ok(csv.includes("\"'=tx-unmatched\""), "Formula injection must be neutralized");
});

test("Phase D: auto-posting proposal queue enforces review independence, idempotency & closed-period lock", () => {
  const imp = importSyntheticBankStatement({
    companyId: 1,
    statementId: "SYN-PROP-01",
    iban: "SI56000000000000001",
    rows: [
      { id: "tx-p1", bookingDate: "2026-12-20", amountCents: 12200, reference: "SI12 20260001" },
      { id: "tx-p2", bookingDate: "2026-12-20", amountCents: -4000, reference: "SI12 20260099" },
    ],
  });
  const openItems = [
    { id: "inv-p1", companyId: 1, currency: "EUR", direction: "credit", reference: "20260001", partner: "Alfa", openCents: 12200 },
    { id: "bill-p2", companyId: 1, currency: "EUR", direction: "debit", reference: "20260099", partner: "Dobavitelj", openCents: 4000 },
  ];
  const rec = reconcileStatementTransactions({ companyId: 1, transactions: imp.imported, openItems });

  const ledgerGuard = createLedgerEntryGuard();
  const queue = createAutoPostingProposalQueue({ ledgerGuard });

  const prop1 = queue.proposeFromBankMatch({ ctx: proposer, proposalId: "P-1", period: "2026-12", reconciliationRow: rec.results[0] });
  assert.equal(prop1.ok, true);
  assert.equal(prop1.proposal.status, "review_required");

  // Self-approval forbidden!
  const selfTry = queue.approveAndPost({ ctx: selfPoster, proposalId: "P-1" });
  assert.equal(selfTry.ok, false);
  assert.equal(selfTry.reason, "SELF_APPROVAL_FORBIDDEN");

  // Independent reviewer succeeds and posts balanced entry.
  const approved = queue.approveAndPost({ ctx: reviewer, proposalId: "P-1" });
  assert.equal(approved.ok, true);
  assert.equal(approved.proposal.status, "posted");
  assert.equal(approved.entry.totalDebitCents, 12200);
  assert.equal(approved.entry.totalCreditCents, 12200);

  // Double posting rejected.
  const replay = queue.approveAndPost({ ctx: reviewer, proposalId: "P-1" });
  assert.equal(replay.ok, false);

  // Closed period blocks approval & posting.
  const prop2 = queue.proposeFromBankMatch({ ctx: proposer, proposalId: "P-2", period: "2026-11", reconciliationRow: rec.results[1] });
  assert.equal(prop2.ok, true);
  ledgerGuard.closePeriod({ ctx: reviewer, period: "2026-11" });
  const closedTry = queue.approveAndPost({ ctx: reviewer, proposalId: "P-2" });
  assert.equal(closedTry.ok, false);
  assert.equal(closedTry.reason, "PERIOD_CLOSED");

  // Tenant isolation on audit log.
  const otherTenantAudit = queue.getAudit({ ctx: { tenantId: "other-co", userId: "u2", permissions: ["accounting.read"] } });
  assert.equal(otherTenantAudit.length, 0);
});
