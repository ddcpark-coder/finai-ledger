import assert from "node:assert/strict";
import test from "node:test";
import { buildFinancialSummary, buildTrialBalance, reconcileSubledgerWithGl } from "../../app/accounting/ledgerAnalytics.mjs";
import { createDmsApprovalWorkflow } from "../../app/documents/dmsApprovalWorkflow.mjs";
import { createPartnerDirectory } from "../../app/partners/partnerDirectory.mjs";

test("B05 Analytics: trial balance, financial KPIs, and subledger-to-GL reconciliation", () => {
  const entries = [
    {
      tenantId: "c1",
      period: "2026-11",
      lines: [
        { accountCode: "1200", debitCents: 12200, creditCents: 0 },
        { accountCode: "7600", debitCents: 0, creditCents: 10000 },
        { accountCode: "2600", debitCents: 0, creditCents: 2200 },
      ],
    },
    {
      tenantId: "c1",
      period: "2026-11",
      lines: [
        { accountCode: "4000", debitCents: 3000, creditCents: 0 },
        { accountCode: "2200", debitCents: 0, creditCents: 3000 },
      ],
    },
    {
      tenantId: "c2",
      period: "2026-11",
      lines: [
        { accountCode: "1200", debitCents: 99999, creditCents: 0 },
        { accountCode: "7600", debitCents: 0, creditCents: 99999 },
      ],
    },
  ];
  const tb = buildTrialBalance(entries, { tenantId: "c1" });
  assert.equal(tb.balanced, true);
  assert.equal(tb.totalDebitCents, 15200);
  assert.equal(tb.totalCreditCents, 15200);

  const summary = buildFinancialSummary(tb);
  assert.equal(summary.revenueCents, 10000);
  assert.equal(summary.expenseCents, 3000);
  assert.equal(summary.operatingResultCents, 7000);

  assert.equal(reconcileSubledgerWithGl({ subledgerOpenCents: 12200, glControlBalanceCents: 12200 }).reconciled, true);
  assert.equal(reconcileSubledgerWithGl({ subledgerOpenCents: 12000, glControlBalanceCents: 12200 }).differenceCents, -200);
});

test("B02 DMS Approval Workflow enforces separation of duties and tenant isolation", () => {
  const wf = createDmsApprovalWorkflow({ requireSeparationOfDuties: true });
  const submitter = { tenantId: "c1", userId: "u-submit", permissions: ["dms.read", "dms.write", "dms.approve"] };
  const approver = { tenantId: "c1", userId: "u-approver", permissions: ["dms.read", "dms.approve"] };
  const otherTenant = { tenantId: "c2", userId: "u-other", permissions: ["dms.read", "dms.approve"] };

  assert.equal(wf.submitForApproval({ ctx: submitter, docId: "DOC-10" }).ok, true);
  // Self-approval blocked
  assert.equal(wf.decide({ ctx: submitter, docId: "DOC-10", decision: "approved" }).reason, "SELF_APPROVAL_FORBIDDEN");
  // Other tenant cannot see or decide
  assert.equal(wf.getStatus({ ctx: otherTenant, docId: "DOC-10" }), null);
  // Independent approver succeeds
  const ok = wf.decide({ ctx: approver, docId: "DOC-10", decision: "approved", comment: "Potrjeno" });
  assert.equal(ok.ok, true);
  assert.equal(ok.request.status, "approved");
});

test("B01 Partner Directory: tenant isolation, contacts, branches, and commercial chain links", () => {
  const dir = createPartnerDirectory();
  dir.upsertPartner({
    tenantId: "c1",
    partnerId: "P-100",
    name: "ABC d.o.o.",
    role: "customer",
    taxNumber: "SI12345678",
    creditLimitCents: 500000,
    contacts: [{ name: "Ana Novak", email: "ana@example.invalid" }],
    branches: [{ code: "LJ", city: "Ljubljana" }],
    linkedDocs: [{ type: "invoice", id: "IR-2026-0054" }],
  });
  dir.upsertPartner({ tenantId: "c2", partnerId: "P-200", name: "Drugo podjetje", role: "supplier" });

  assert.equal(dir.search({ tenantId: "c1", query: "SI1234" }).length, 1);
  assert.equal(dir.getPartner({ tenantId: "c1", partnerId: "P-200" }), null);
  assert.equal(dir.getPartner({ tenantId: "c1", partnerId: "P-100" }).linkedDocs[0].id, "IR-2026-0054");
});
