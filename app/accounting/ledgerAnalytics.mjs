// FinAI B05 — Complementary Read-Only Accounting Analytics & Reconciliation Layer.
// NOT a second authoritative general ledger: operates strictly on read-only snapshots
// supplied by the primary accounting core, using exact integer minor units (cents).

export function buildTrialBalance(entries, { tenantId, upToPeriod = null } = {}) {
  if (!tenantId) throw new Error("TENANT_ID_REQUIRED");
  const accounts = new Map();
  let totalDebitCents = 0;
  let totalCreditCents = 0;

  for (const entry of Array.isArray(entries) ? entries : []) {
    if (entry.tenantId !== tenantId) continue;
    if (upToPeriod && String(entry.period) > String(upToPeriod)) continue;
    for (const line of entry.lines || []) {
      const code = String(line.accountCode);
      const prev = accounts.get(code) ?? { accountCode: code, debitCents: 0, creditCents: 0, balanceCents: 0 };
      const d = Number.isSafeInteger(line.debitCents) ? line.debitCents : 0;
      const c = Number.isSafeInteger(line.creditCents) ? line.creditCents : 0;
      prev.debitCents += d;
      prev.creditCents += c;
      prev.balanceCents = prev.debitCents - prev.creditCents;
      accounts.set(code, prev);
      totalDebitCents += d;
      totalCreditCents += c;
    }
  }

  const rows = [...accounts.values()]
    .sort((a, b) => a.accountCode.localeCompare(b.accountCode))
    .map((r) => Object.freeze(r));

  return Object.freeze({
    tenantId,
    upToPeriod,
    rows: Object.freeze(rows),
    totalDebitCents,
    totalCreditCents,
    balanced: totalDebitCents === totalCreditCents,
  });
}

// Reconciles subledger open items (AR/AP) against GL control account balance in exact cents.
export function reconcileSubledgerWithGl({ subledgerOpenCents, glControlBalanceCents, accountCode = "1200" }) {
  if (!Number.isSafeInteger(subledgerOpenCents) || !Number.isSafeInteger(glControlBalanceCents)) {
    throw new Error("INVALID_MINOR_UNIT_AMOUNT");
  }
  const differenceCents = subledgerOpenCents - glControlBalanceCents;
  return Object.freeze({
    accountCode,
    subledgerOpenCents,
    glControlBalanceCents,
    differenceCents,
    reconciled: differenceCents === 0,
  });
}

export function buildFinancialSummary(trialBalance) {
  let revenueCents = 0;
  let expenseCents = 0;
  let assetCents = 0;
  let liabilityCents = 0;

  for (const row of trialBalance?.rows || []) {
    const first = row.accountCode[0];
    if (first === "7") revenueCents += row.creditCents - row.debitCents;
    else if (first === "4") expenseCents += row.debitCents - row.creditCents;
    else if (first === "0" || first === "1" || first === "3") assetCents += row.balanceCents;
    else if (first === "2") liabilityCents += row.creditCents - row.debitCents;
  }

  return Object.freeze({
    revenueCents,
    expenseCents,
    operatingResultCents: revenueCents - expenseCents,
    assetCents,
    liabilityCents,
  });
}
