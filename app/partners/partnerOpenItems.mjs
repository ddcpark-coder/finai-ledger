// FinAI B01 — CRM Partner Open-Items, Aging Buckets & Formula-Safe CSV Export (integer cents).

const FORMULA_PREFIX_RE = /^[=+\-@\t\r]/;

export function escapeCsvCell(value) {
  const raw = String(value ?? "");
  // Prevent CSV formula injection (CWE-1236) in spreadsheet tools.
  const safe = FORMULA_PREFIX_RE.test(raw) ? `'${raw}` : raw;
  if (/[",\n\r]/.test(safe)) return `"${safe.replace(/"/g, '""')}"`;
  return safe;
}

export function summarizePartnerOpenItems(items, { tenantId, asOfDate = new Date(), creditLimitCents = null } = {}) {
  if (!tenantId) throw new Error("TENANT_ID_REQUIRED");
  const refMs = asOfDate instanceof Date ? asOfDate.getTime() : Date.parse(asOfDate);
  const buckets = { current: 0, d1_30: 0, d31_60: 0, d61_90: 0, d90_plus: 0 };
  let totalOpenCents = 0;

  for (const item of Array.isArray(items) ? items : []) {
    if (item.tenantId !== tenantId) continue;
    const open = (item.grossCents ?? 0) - (item.paidCents ?? 0);
    if (!Number.isSafeInteger(open) || open <= 0) continue;
    totalOpenCents += open;
    const dueMs = Date.parse(item.dueDate);
    const daysPastDue = Number.isFinite(dueMs) ? Math.floor((refMs - dueMs) / 86_400_000) : 0;
    if (daysPastDue <= 0) buckets.current += open;
    else if (daysPastDue <= 30) buckets.d1_30 += open;
    else if (daysPastDue <= 60) buckets.d31_60 += open;
    else if (daysPastDue <= 90) buckets.d61_90 += open;
    else buckets.d90_plus += open;
  }

  return Object.freeze({
    tenantId,
    totalOpenCents,
    buckets: Object.freeze(buckets),
    creditLimitExceeded: Number.isSafeInteger(creditLimitCents) && totalOpenCents > creditLimitCents,
  });
}

export function exportPartnerOpenItemsCsv(items, { tenantId }) {
  if (!tenantId) throw new Error("TENANT_ID_REQUIRED");
  const rows = [["docId", "partnerName", "dueDate", "openCents"].join(",")];
  for (const item of Array.isArray(items) ? items : []) {
    if (item.tenantId !== tenantId) continue;
    const open = (item.grossCents ?? 0) - (item.paidCents ?? 0);
    if (open <= 0) continue;
    rows.push([item.docId, item.partnerName, item.dueDate, open].map(escapeCsvCell).join(","));
  }
  return rows.join("\n");
}
