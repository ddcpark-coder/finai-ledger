// FinAI SP07 (B01) — Complementary Slovenian VAT Evidence / DDV-O Summary Helper.
// NOT a second authoritative ledger: strictly aggregates read-only invoice VAT snapshots
// per Slovenian rate (22%, 9.5%, 5%, 0%) in exact integer cents using calculateVatCents().

import { calculateVatCents, SLOVENIAN_VAT_BPS } from "./ledgerEntryGuard.mjs";

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

/**
 * Aggregates Slovenian VAT evidence (DDV-O) for a single tenant and period (YYYY-MM).
 * Separates output VAT (issued invoices -> obveznost) and input VAT (received invoices -> vstopni DDV).
 * Never mutates source entries or posts to the ledger.
 */
export function buildVatEvidenceSummary(records, { tenantId, period }) {
  if (typeof tenantId !== "string" || !tenantId.trim()) {
    throw new Error("TENANT_ID_REQUIRED");
  }
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(period || ""))) {
    throw new Error("INVALID_PERIOD_FORMAT");
  }

  const rateKeys = Object.keys(SLOVENIAN_VAT_BPS);
  const byRate = {};
  for (const r of rateKeys) {
    byRate[r] = {
      rateKey: r,
      outputNetCents: 0,
      outputVatCents: 0,
      inputNetCents: 0,
      inputVatCents: 0,
    };
  }

  let totalOutputNetCents = 0;
  let totalOutputVatCents = 0;
  let totalInputNetCents = 0;
  let totalInputVatCents = 0;
  let skippedUnpostedCount = 0;
  let includedCount = 0;

  for (const rec of Array.isArray(records) ? records : []) {
    if (!rec || rec.tenantId !== tenantId || rec.period !== period) continue;
    if (rec.status !== "posted") {
      skippedUnpostedCount++;
      continue;
    }
    if (!["output", "input"].includes(rec.direction)) {
      throw new Error(`INVALID_VAT_DIRECTION: '${rec.direction}'`);
    }
    const calc = calculateVatCents(rec.netCents, rec.vatRateKey);
    const bucket = byRate[calc.vatRateKey];
    includedCount++;

    if (rec.direction === "output") {
      bucket.outputNetCents += calc.netCents;
      bucket.outputVatCents += calc.vatCents;
      totalOutputNetCents += calc.netCents;
      totalOutputVatCents += calc.vatCents;
    } else {
      bucket.inputNetCents += calc.netCents;
      bucket.inputVatCents += calc.vatCents;
      totalInputNetCents += calc.netCents;
      totalInputVatCents += calc.vatCents;
    }
  }

  // Positive => VAT payable to FURS; negative => VAT refund/credit.
  const netVatPayableCents = totalOutputVatCents - totalInputVatCents;

  return deepFreeze({
    tenantId,
    period,
    synthetic: true,
    includedCount,
    skippedUnpostedCount,
    byRate,
    totals: {
      totalOutputNetCents,
      totalOutputVatCents,
      totalInputNetCents,
      totalInputVatCents,
      netVatPayableCents,
      position: netVatPayableCents > 0 ? "payable" : netVatPayableCents < 0 ? "refundable" : "balanced",
    },
  });
}
