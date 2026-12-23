import assert from "node:assert/strict";
import test from "node:test";
import { createDmsArchiveEngine } from "../../app/documents/dmsArchiveEngine.mjs";
import { calculateVatCents, createLedgerEntryGuard } from "../../app/accounting/ledgerEntryGuard.mjs";
import { exportPartnerOpenItemsCsv, summarizePartnerOpenItems } from "../../app/partners/partnerOpenItems.mjs";

const adminCtx = (tenantId = "company-1") => ({
  tenantId,
  userId: "acc-1",
  permissions: ["dms.read", "dms.write", "dms.post", "ledger.read", "ledger.post", "ledger.close_period"],
});

test("B05 Ledger Guard: exact integer-cent VAT, balance check, idempotency, closed period & storno", () => {
  // Exact Slovenian VAT rounding (half away from zero)
  assert.deepEqual(calculateVatCents(10000, "22"), { netCents: 10000, vatCents: 2200, grossCents: 12200, vatRateKey: "22" });
  assert.deepEqual(calculateVatCents(1000, "9.5"), { netCents: 1000, vatCents: 95, grossCents: 1095, vatRateKey: "9.5" });
  assert.deepEqual(calculateVatCents(100, "5"), { netCents: 100, vatCents: 5, grossCents: 105, vatRateKey: "5" });
  assert.deepEqual(calculateVatCents(101, "9.5"), { netCents: 101, vatCents: 10, grossCents: 111, vatRateKey: "9.5" }); // 9.595 -> 10 cents
  assert.throws(() => calculateVatCents(10.5, "22"));

  const ledger = createLedgerEntryGuard();
  const ctx = adminCtx();

  // Unbalanced rejected
  assert.equal(
    ledger.postEntry({
      ctx,
      entryId: "T-001",
      period: "2026-11",
      lines: [
        { accountCode: "1200", debitCents: 12200, creditCents: 0 },
        { accountCode: "7600", debitCents: 0, creditCents: 10000 },
      ],
      idempotencyKey: "k-unbal",
    }).reason,
    "UNBALANCED_JOURNAL_ENTRY"
  );

  // Balanced succeeds
  const posted = ledger.postEntry({
    ctx,
    entryId: "T-001",
    period: "2026-11",
    description: "Izdani račun",
    lines: [
      { accountCode: "1200", debitCents: 12200, creditCents: 0 },
      { accountCode: "7600", debitCents: 0, creditCents: 10000 },
      { accountCode: "2600", debitCents: 0, creditCents: 2200 },
    ],
    idempotencyKey: "k-001",
  });
  assert.equal(posted.ok, true);
  assert.equal(Object.isFrozen(posted.entry), true);

  // Duplicate idempotency key rejected
  assert.equal(
    ledger.postEntry({
      ctx,
      entryId: "T-002",
      period: "2026-11",
      lines: posted.entry.lines,
      idempotencyKey: "k-001",
    }).reason,
    "DUPLICATE_POSTING_REJECTED"
  );

  // Closing period blocks new postings in 2026-11
  assert.equal(ledger.closePeriod({ ctx, period: "2026-11" }).ok, true);
  assert.equal(
    ledger.postEntry({
      ctx,
      entryId: "T-003",
      period: "2026-11",
      lines: posted.entry.lines,
      idempotencyKey: "k-003",
    }).reason,
    "PERIOD_CLOSED"
  );

  // Reversal/storno in OPEN subsequent period succeeds
  const rev = ledger.reverseEntry({
    ctx,
    originalEntryId: "T-001",
    reversalEntryId: "T-001-STORNO",
    targetPeriod: "2026-12",
    idempotencyKey: "k-rev-001",
  });
  assert.equal(rev.ok, true);
  assert.equal(rev.reversalEntry.lines[0].creditCents, 12200);
});

test("B02 DMS Archive: SHA-256, versioning, OCR review gate, posted-doc immutability, tenant isolation", async () => {
  const dms = createDmsArchiveEngine();
  const c1 = adminCtx("company-1");
  const c2 = adminCtx("company-2");

  const created = await dms.createDocument({
    ctx: c1,
    docId: "DOC-001",
    docClass: "incoming_invoice",
    title: "Prejeti račun",
    content: "net=100;vat=22",
    ocrExtracted: { total: 122 },
  });
  assert.equal(created.ok, true);
  assert.equal(created.document.ocrStatus, "requires_human_review");
  assert.equal(created.document.versions[0].sha256.length, 64);

  // Cannot post while OCR review is pending
  assert.equal(
    dms.linkPostedJournal({ ctx: c1, docId: "DOC-001", journalEntryId: "T-001" }).reason,
    "OCR_REVIEW_REQUIRED_BEFORE_POSTING"
  );

  // Confirm OCR review, then link posted journal
  assert.equal(dms.confirmOcrReview({ ctx: c1, docId: "DOC-001" }).ok, true);
  assert.equal(dms.linkPostedJournal({ ctx: c1, docId: "DOC-001", journalEntryId: "T-001" }).ok, true);

  // Posted document CANNOT be modified or deleted
  assert.equal((await dms.addVersion({ ctx: c1, docId: "DOC-001", content: "tamper" })).reason, "POSTED_DOCUMENT_IMMUTABLE");
  assert.equal(dms.deleteDocument({ ctx: c1, docId: "DOC-001" }).reason, "POSTED_DOCUMENT_IMMUTABLE");

  // Tenant isolation
  assert.equal(dms.search({ ctx: c2 }).length, 0);
  assert.equal(dms.search({ ctx: c1 }).length, 1);
});

test("B01 Partner Open-Items: aging buckets, credit limit, formula-safe CSV export", () => {
  const items = [
    { tenantId: "c1", docId: "IR-1", partnerName: "ABC d.o.o.", dueDate: "2026-12-25", grossCents: 10000, paidCents: 2000 },
    { tenantId: "c1", docId: "IR-2", partnerName: "=CMD|' /C calc'!A0", dueDate: "2026-11-01", grossCents: 5000, paidCents: 0 },
    { tenantId: "c2", docId: "IR-X", partnerName: "Other", dueDate: "2026-10-01", grossCents: 99999, paidCents: 0 },
  ];
  const summary = summarizePartnerOpenItems(items, { tenantId: "c1", asOfDate: "2026-12-20", creditLimitCents: 10000 });
  assert.equal(summary.totalOpenCents, 13000);
  assert.equal(summary.buckets.current, 8000);
  assert.equal(summary.buckets.d31_60, 5000);
  assert.equal(summary.creditLimitExceeded, true);

  const csv = exportPartnerOpenItemsCsv(items, { tenantId: "c1" });
  assert.ok(csv.includes("'=CMD|' /C calc'!A0")); // CWE-1236 mitigated
  assert.ok(!csv.includes("IR-X")); // tenant isolated
});
