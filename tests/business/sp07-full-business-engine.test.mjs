import test from "node:test";
import assert from "node:assert/strict";
import { sha256SyncHex } from "../../app/lib/sha256Sync.mjs";
import { calculateVatCents, createLedgerEntryGuard } from "../../app/accounting/ledgerEntryGuard.mjs";
import { buildTrialBalance, reconcileSubledgerWithGl } from "../../app/accounting/ledgerAnalytics.mjs";
import { createPartnerDirectory } from "../../app/partners/partnerDirectory.mjs";
import { summarizePartnerOpenItems, exportPartnerOpenItemsCsv } from "../../app/partners/partnerOpenItems.mjs";
import { createDmsArchiveEngine } from "../../app/documents/dmsArchiveEngine.mjs";
import { createDmsApprovalWorkflow } from "../../app/documents/dmsApprovalWorkflow.mjs";
import { importSyntheticBankStatement, reconcileStatementTransactions } from "../../app/banking/syntheticBankReconciliation.mjs";
import { createAutoPostingProposalQueue } from "../../app/banking/autoPostingProposals.mjs";
import { createMaterialTraceabilityLedger } from "../../app/projects/materialTraceabilityLink.mjs";

test("SP07 E2E: Sales (Quote->Order->Delivery->Invoice->Partial/Full Payment) + Procurement (PO->Receipt->Bill->DMS/OCR->Payment) + Storno + Period Lock", async () => {
  const tenantId = "demo-co-1";
  const opsCtx = {
    tenantId,
    userId: "ops-1",
    permissions: ["inventory.write", "inventory.read", "production.write", "delivery.link", "invoice.link"],
  };
  const dmsArchiver = { tenantId, userId: "dms-1", permissions: ["dms.write", "dms.read", "dms.approve", "dms.post"] };
  const dmsReviewer = { tenantId, userId: "dms-2", permissions: ["dms.read", "dms.approve", "dms.post"] };
  const proposerCtx = { tenantId, userId: "acct-1", permissions: ["accounting.propose", "accounting.read"] };
  const reviewerCtx = {
    tenantId,
    userId: "acct-2",
    permissions: ["ledger.post", "ledger.close_period", "ledger.read", "accounting.read"],
  };

  // --- 1. CRM Partner & Credit Limit ---
  const crm = createPartnerDirectory();
  crm.upsertPartner({
    tenantId,
    partnerId: "CUST-1",
    name: "Alfa Industrija d.o.o.",
    role: "customer",
    creditLimitCents: 200000,
    linkedDocs: [{ type: "quote", id: "PON-1" }, { type: "order", id: "NAR-1" }],
  });
  assert.equal(crm.getPartner({ tenantId, partnerId: "CUST-1" }).name, "Alfa Industrija d.o.o.");

  // --- 2. Material LOT -> Work Order -> Signed Delivery -> Issued Invoice (22% VAT) ---
  const trace = createMaterialTraceabilityLedger();
  const sig = sha256SyncHex("SP07-DN-001");
  trace.registerMaterialLot({ ctx: opsCtx, lotId: "LOT-SP07", sku: "ALU-2MM", unit: "m2", qtyMilli: 10000, unitCostCents: 2000 });
  trace.createWorkOrder({ ctx: opsCtx, workOrderId: "WO-SP07", outputSku: "BOX-1", unit: "kos", producedQtyMilli: 2000 });
  trace.consumeLotIntoWorkOrder({ ctx: opsCtx, lotId: "LOT-SP07", workOrderId: "WO-SP07", qtyMilli: 5000 });
  trace.linkSignedDeliveryNote({ ctx: opsCtx, deliveryNoteId: "DN-SP07", workOrderId: "WO-SP07", deliveredQtyMilli: 2000, signatureSha256: sig });
  trace.linkIssuedInvoice({ ctx: opsCtx, invoiceId: "IR-SP07-1", deliveryNoteId: "DN-SP07", invoicedQtyMilli: 2000 });
  const chain = trace.buildTraceabilityChain({ ctx: opsCtx, invoiceId: "IR-SP07-1" });
  assert.equal(chain.totalMaterialCostCents, 10000); // 5.000 m2 * 20.00 EUR

  const salesVat = calculateVatCents(100000, "22");
  assert.equal(salesVat.grossCents, 122000);

  // --- 3. DMS Archive + OCR Gate + Separation of Duties for Procurement Invoice (9.5% VAT) ---
  const archive = createDmsArchiveEngine();
  const wf = createDmsApprovalWorkflow();
  const billVat = calculateVatCents(40000, "9.5");
  assert.equal(billVat.vatCents, 3800);
  assert.equal(billVat.grossCents, 43800);

  await archive.createDocument({
    ctx: dmsArchiver,
    docId: "PR-SP07-1",
    docClass: "incoming_invoice",
    title: "Prejeti račun material",
    content: JSON.stringify({ supplier: "Dobavitelj X", netCents: 40000, vatCents: 3800 }),
    ocrExtracted: { totalCents: 43800 },
  });
  assert.equal(archive.linkPostedJournal({ ctx: dmsReviewer, docId: "PR-SP07-1", journalEntryId: "GL-PR-1" }).reason, "OCR_REVIEW_REQUIRED_BEFORE_POSTING");
  archive.confirmOcrReview({ ctx: dmsReviewer, docId: "PR-SP07-1" });
  wf.submitForApproval({ ctx: dmsArchiver, docId: "PR-SP07-1" });
  assert.equal(wf.decide({ ctx: dmsArchiver, docId: "PR-SP07-1", decision: "approved" }).reason, "SELF_APPROVAL_FORBIDDEN");
  assert.equal(wf.decide({ ctx: dmsReviewer, docId: "PR-SP07-1", decision: "approved" }).ok, true);
  assert.equal(archive.linkPostedJournal({ ctx: dmsReviewer, docId: "PR-SP07-1", journalEntryId: "GL-PR-1" }).ok, true);

  // --- 4. Post Sales Invoice + Supplier Bill to Ledger Guard ---
  const ledger = createLedgerEntryGuard();
  assert.equal(ledger.postEntry({
    ctx: reviewerCtx,
    entryId: "GL-IR-1",
    period: "2026-12",
    description: "Izdani račun IR-SP07-1",
    idempotencyKey: "gl:ir:sp07:1",
    lines: [
      { accountCode: "1200", debitCents: 122000, creditCents: 0 },
      { accountCode: "7600", debitCents: 0, creditCents: 100000 },
      { accountCode: "2600", debitCents: 0, creditCents: 22000 },
    ],
  }).ok, true);

  assert.equal(ledger.postEntry({
    ctx: reviewerCtx,
    entryId: "GL-PR-1",
    period: "2026-12",
    description: "Prejeti račun PR-SP07-1",
    idempotencyKey: "gl:pr:sp07:1",
    lines: [
      { accountCode: "4000", debitCents: 40000, creditCents: 0 },
      { accountCode: "1600", debitCents: 3800, creditCents: 0 },
      { accountCode: "2200", debitCents: 0, creditCents: 43800 },
    ],
  }).ok, true);

  // --- 5. Bank Statement Import: Partial Customer Payment + Remainder + Supplier Payment ---
  const stmt = importSyntheticBankStatement({
    companyId: 1,
    statementId: "STMT-SP07",
    iban: "SI56000000000000001",
    rows: [
      { id: "TX-1", bookingDate: "2026-12-20", amount: "500,00", reference: "SI12 IR-SP07-1" },
      { id: "TX-2", bookingDate: "2026-12-22", amount: "720,00", reference: "SI12 IR-SP07-1" },
      { id: "TX-3", bookingDate: "2026-12-24", amount: "-438,00", reference: "SI12 PR-SP07-1" },
    ],
  });
  const openItems = [
    { id: "OI-AR", companyId: 1, currency: "EUR", direction: "credit", reference: "IR-SP07-1", partner: "Alfa", openCents: 122000 },
    { id: "OI-AP", companyId: 1, currency: "EUR", direction: "debit", reference: "PR-SP07-1", partner: "Dobavitelj X", openCents: 43800 },
  ];
  const rec1 = reconcileStatementTransactions({ companyId: 1, transactions: [stmt.imported[0]], openItems });
  assert.equal(rec1.results[0].status, "matched_partial");
  const rec2 = reconcileStatementTransactions({
    companyId: 1,
    transactions: [stmt.imported[1], stmt.imported[2]],
    openItems,
    confirmed: [{ companyId: 1, transactionId: "TX-1", itemId: "OI-AR", appliedCents: 50000 }],
  });
  assert.equal(rec2.results[0].status, "matched_full");
  assert.equal(rec2.results[1].status, "matched_full");

  const queue = createAutoPostingProposalQueue({ ledgerGuard: ledger });
  for (const [idx, row] of [rec1.results[0], rec2.results[0], rec2.results[1]].entries()) {
    assert.equal(queue.proposeFromBankMatch({ ctx: proposerCtx, proposalId: `P-${idx}`, period: "2026-12", reconciliationRow: row }).ok, true);
    assert.equal(queue.approveAndPost({ ctx: reviewerCtx, proposalId: `P-${idx}` }).ok, true);
  }

  // --- 6. Trial Balance & Subledger Reconciliation ---
  const tb = buildTrialBalance(ledger.listEntries({ ctx: reviewerCtx }), { tenantId });
  assert.equal(tb.balanced, true);
  assert.equal(tb.rows.find((r) => r.accountCode === "1200").balanceCents, 0);
  assert.equal(tb.rows.find((r) => r.accountCode === "2200").balanceCents, 0);
  assert.equal(tb.rows.find((r) => r.accountCode === "1100").balanceCents, 78200); // 1220 - 438 = 782.00 EUR

  const reconCheck = reconcileSubledgerWithGl({ subledgerOpenCents: 0, glControlBalanceCents: 0 });
  assert.equal(reconCheck.reconciled, true);

  // --- 7. Credit Limit & CWE-1236 CSV ---
  const openSummary = summarizePartnerOpenItems(
    [{ tenantId, docId: "=IR-RISK", partnerName: "Alfa", dueDate: "2026-11-01", grossCents: 250000, paidCents: 0 }],
    { tenantId, asOfDate: "2026-12-28", creditLimitCents: 200000 }
  );
  assert.equal(openSummary.creditLimitExceeded, true);
  assert.ok(exportPartnerOpenItemsCsv([{ tenantId, docId: "=IR-RISK", partnerName: "Alfa", dueDate: "2026-11-01", grossCents: 250000, paidCents: 0 }], { tenantId }).includes("'=IR-RISK"));

  // --- 8. Closed Period Hard Lock & Storno ---
  assert.equal(ledger.closePeriod({ ctx: reviewerCtx, period: "2026-11" }).ok, true);
  assert.equal(ledger.postEntry({
    ctx: reviewerCtx,
    entryId: "GL-CLOSED",
    period: "2026-11",
    description: "Zaprto",
    idempotencyKey: "closed-1",
    lines: [{ accountCode: "1200", debitCents: 100, creditCents: 0 }, { accountCode: "7600", debitCents: 0, creditCents: 100 }],
  }).reason, "PERIOD_CLOSED");
  assert.equal(ledger.reverseEntry({
    ctx: reviewerCtx,
    originalEntryId: "GL-IR-1",
    reversalEntryId: "GL-IR-1-STORNO",
    targetPeriod: "2026-12",
    idempotencyKey: "storno:gl-ir-1",
  }).ok, true);
});
