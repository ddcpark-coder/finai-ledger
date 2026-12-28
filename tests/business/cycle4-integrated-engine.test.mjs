import test from "node:test";
import assert from "node:assert/strict";
import crypto from "node:crypto";
import { sha256SyncHex } from "../../app/lib/sha256Sync.mjs";
import { calculateVatCents, createLedgerEntryGuard } from "../../app/accounting/ledgerEntryGuard.mjs";
import { buildTrialBalance } from "../../app/accounting/ledgerAnalytics.mjs";
import {
  importSyntheticBankStatement,
  reconcileStatementTransactions,
} from "../../app/banking/syntheticBankReconciliation.mjs";
import { createAutoPostingProposalQueue } from "../../app/banking/autoPostingProposals.mjs";
import { createMaterialTraceabilityLedger } from "../../app/projects/materialTraceabilityLink.mjs";

test("Cycle IV: isomorphic sha256SyncHex matches Node crypto FIPS 180-4 exactly", () => {
  for (const sample of ["", "abc", "FinAI čšž ČŠŽ 123,45 €", "a".repeat(1000)]) {
    const expected = crypto.createHash("sha256").update(sample, "utf8").digest("hex");
    assert.equal(sha256SyncHex(sample), expected);
  }
});

test("Cycle IV golden scenario: Traceability -> VAT -> Invoice GL -> Bank Reconciliation -> Reviewed Proposal -> Trial Balance", () => {
  const tenantId = "demo-co-1";
  const opsCtx = {
    tenantId,
    userId: "ops-1",
    permissions: ["inventory.write", "inventory.read", "production.write", "delivery.link", "invoice.link"],
  };
  const proposerCtx = {
    tenantId,
    userId: "acct-proposer",
    permissions: ["accounting.propose", "accounting.read"],
  };
  const reviewerCtx = {
    tenantId,
    userId: "acct-reviewer",
    permissions: ["ledger.post", "ledger.close_period", "ledger.read", "accounting.read"],
  };

  // 1. Material LOT -> WorkOrder -> Signed Delivery Note -> Issued Invoice
  const trace = createMaterialTraceabilityLedger();
  const sig = sha256SyncHex("signed-dn-cycle4-001");
  assert.equal(trace.registerMaterialLot({ ctx: opsCtx, lotId: "LOT-C4", sku: "STEEL-01", unit: "kg", qtyMilli: 50000, unitCostCents: 400 }).ok, true);
  assert.equal(trace.createWorkOrder({ ctx: opsCtx, workOrderId: "WO-C4", outputSku: "FRAME-01", unit: "kos", producedQtyMilli: 10000 }).ok, true);
  assert.equal(trace.consumeLotIntoWorkOrder({ ctx: opsCtx, lotId: "LOT-C4", workOrderId: "WO-C4", qtyMilli: 25000 }).ok, true);
  assert.equal(trace.linkSignedDeliveryNote({ ctx: opsCtx, deliveryNoteId: "DN-C4", workOrderId: "WO-C4", deliveredQtyMilli: 10000, signatureSha256: sig }).ok, true);
  assert.equal(trace.linkIssuedInvoice({ ctx: opsCtx, invoiceId: "IR-C4-001", deliveryNoteId: "DN-C4", invoicedQtyMilli: 10000 }).ok, true);

  const chain = trace.buildTraceabilityChain({ ctx: opsCtx, invoiceId: "IR-C4-001" });
  assert.equal(chain.totalMaterialCostCents, 10000); // 25.000 kg * 4.00 EUR

  // 2. Exact Slovenian VAT 22% on issued invoice (1000.00 EUR net -> 220.00 EUR VAT -> 1220.00 EUR gross)
  const vat = calculateVatCents(100000, "22");
  assert.equal(vat.vatCents, 22000);
  assert.equal(vat.grossCents, 122000);

  // 3. Post issued invoice to ledgerEntryGuard
  const ledger = createLedgerEntryGuard();
  const invPost = ledger.postEntry({
    ctx: reviewerCtx,
    entryId: "INV-GL-1",
    period: "2026-12",
    description: "Izdani račun IR-C4-001",
    idempotencyKey: "inv:IR-C4-001",
    lines: [
      { accountCode: "1200", debitCents: 122000, creditCents: 0 },
      { accountCode: "7600", debitCents: 0, creditCents: 100000 },
      { accountCode: "2600", debitCents: 0, creditCents: 22000 },
    ],
  });
  assert.equal(invPost.ok, true);

  // 4. Import synthetic bank statement & reconcile full payment
  const bankImp = importSyntheticBankStatement({
    companyId: 1,
    statementId: "STMT-C4-01",
    iban: "SI56000000000000001",
    rows: [{ id: "TX-C4-1", bookingDate: "2026-12-28", amount: "1220,00", reference: "SI12 IR-C4-001" }],
  });
  const openItems = [
    { id: "OPEN-C4-1", companyId: 1, currency: "EUR", direction: "credit", reference: "IR-C4-001", partner: "Alfa", openCents: 122000 },
  ];
  const rec = reconcileStatementTransactions({ companyId: 1, transactions: bankImp.imported, openItems });
  assert.equal(rec.results[0].status, "matched_full");

  // 5. Auto-posting proposal requires independent reviewer
  const queue = createAutoPostingProposalQueue({ ledgerGuard: ledger });
  const prop = queue.proposeFromBankMatch({ ctx: proposerCtx, proposalId: "P-C4-1", period: "2026-12", reconciliationRow: rec.results[0] });
  assert.equal(prop.ok, true);
  assert.equal(
    queue.approveAndPost({ ctx: { ...proposerCtx, permissions: [...proposerCtx.permissions, "ledger.post"] }, proposalId: "P-C4-1" }).reason,
    "SELF_APPROVAL_FORBIDDEN"
  );
  const posted = queue.approveAndPost({ ctx: reviewerCtx, proposalId: "P-C4-1", entryId: "BANK-GL-1" });
  assert.equal(posted.ok, true);

  // 6. Trial balance is balanced and receivables (1200) are settled to 0!
  const tb = buildTrialBalance(ledger.listEntries({ ctx: reviewerCtx }), { tenantId });
  assert.equal(tb.balanced, true);
  const ar = tb.rows.find((r) => r.accountCode === "1200");
  assert.equal(ar.balanceCents, 0);
  const bank = tb.rows.find((r) => r.accountCode === "1100");
  assert.equal(bank.balanceCents, 122000);
});
