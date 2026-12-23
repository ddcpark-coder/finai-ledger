// FinAI Phase D — Synthetic Bank Statement Import & Reconciliation Engine.
// Builds strictly on app/banking/bankMatching.mjs.
// Guarantees:
//   - Synthetic/offline data only (no real SEPA/PSD2/bank connections).
//   - Exact integer minor units (cents); rejects floating-point amounts.
//   - Tenant isolation (companyId enforced on every import and match).
//   - Duplicate statement / transaction idempotency via deterministic SHA-256 fingerprint.
//   - Full, partial, overpayment and unmatched classification with human-review flag.
//   - CWE-1236 formula-safe CSV export.

import crypto from "node:crypto";
import { assertBankCompany, referenceKey, suggestBankMatches } from "./bankMatching.mjs";

function sha256Hex(input) {
  return crypto.createHash("sha256").update(String(input), "utf8").digest("hex");
}

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

export function normalizeSi12Reference(raw) {
  const cleaned = referenceKey(raw);
  if (!cleaned) return "";
  return cleaned.startsWith("SI12") ? cleaned : cleaned;
}

export function computeTransactionFingerprint({ companyId, bookingDate, amountCents, currency, reference, counterpartyIban, externalId }) {
  assertBankCompany(companyId);
  const canonical = JSON.stringify([
    companyId,
    String(bookingDate || "").trim(),
    amountCents,
    String(currency || "EUR").trim().toUpperCase(),
    normalizeSi12Reference(reference),
    referenceKey(counterpartyIban),
    String(externalId || "").trim(),
  ]);
  return sha256Hex(canonical);
}

function parseAmountToCents(raw) {
  if (typeof raw === "number" && Number.isSafeInteger(raw)) return raw;
  const text = String(raw ?? "").trim().replace(/\s+/g, "");
  if (!/^-?\d+([.,]\d{1,2})?$/.test(text)) {
    throw new Error(`INVALID_STATEMENT_AMOUNT: '${raw}'`);
  }
  const normalized = text.replace(",", ".");
  const negative = normalized.startsWith("-");
  const unsigned = negative ? normalized.slice(1) : normalized;
  const [whole, frac = ""] = unsigned.split(".");
  const cents = Number(whole) * 100 + Number(frac.padEnd(2, "0"));
  if (!Number.isSafeInteger(cents) || cents === 0) {
    throw new Error(`INVALID_STATEMENT_AMOUNT: '${raw}'`);
  }
  return negative ? -cents : cents;
}

/**
 * Imports a synthetic bank statement JSON payload into an isolated, deduplicated ledger.
 * Returns { ok, imported, duplicates, rejected, statementDigest, mode }.
 */
export function importSyntheticBankStatement({ companyId, statementId, iban, currency = "EUR", rows, existingFingerprints = new Set() }) {
  assertBankCompany(companyId);
  if (typeof statementId !== "string" || !statementId.trim()) {
    throw new Error("INVALID_STATEMENT_ID");
  }
  if (currency !== "EUR") {
    throw new Error(`UNSUPPORTED_CURRENCY: '${currency}'`);
  }
  if (!Array.isArray(rows)) {
    throw new Error("INVALID_STATEMENT_ROWS");
  }

  const seen = new Set(existingFingerprints);
  const imported = [];
  const duplicates = [];
  const rejected = [];

  for (let i = 0; i < rows.length; i++) {
    const row = rows[i];
    try {
      if (!row || typeof row !== "object") throw new Error("ROW_NOT_OBJECT");
      const bookingDate = String(row.bookingDate ?? "").trim();
      if (!/^\d{4}-\d{2}-\d{2}$/.test(bookingDate)) {
        throw new Error(`INVALID_BOOKING_DATE: '${bookingDate}'`);
      }
      const amountCents = row.amountCents !== undefined
        ? (Number.isSafeInteger(row.amountCents) && row.amountCents !== 0 ? row.amountCents : (() => { throw new Error("INVALID_AMOUNT_CENTS"); })())
        : parseAmountToCents(row.amount);
      const rowCurrency = String(row.currency ?? currency).trim().toUpperCase();
      if (rowCurrency !== "EUR") throw new Error(`UNSUPPORTED_CURRENCY: '${rowCurrency}'`);
      const rowCompany = row.companyId ?? companyId;
      if (rowCompany !== companyId) throw new Error("TENANT_MISMATCH_IN_STATEMENT");

      const fingerprint = computeTransactionFingerprint({
        companyId,
        bookingDate,
        amountCents,
        currency: rowCurrency,
        reference: row.reference,
        counterpartyIban: row.counterpartyIban,
        externalId: row.id ?? row.externalId ?? `${statementId}:${i + 1}`,
      });

      if (seen.has(fingerprint)) {
        duplicates.push(deepFreeze({ rowIndex: i, externalId: row.id ?? `${statementId}:${i + 1}`, fingerprint }));
        continue;
      }
      seen.add(fingerprint);

      imported.push(deepFreeze({
        id: String(row.id ?? row.externalId ?? `${statementId}-${i + 1}`),
        companyId,
        statementId: statementId.trim(),
        iban: referenceKey(iban),
        bookingDate,
        amountCents,
        currency: rowCurrency,
        reference: String(row.reference ?? "").trim(),
        normalizedReference: normalizeSi12Reference(row.reference),
        counterpartyName: String(row.counterpartyName ?? "").trim(),
        counterpartyIban: referenceKey(row.counterpartyIban),
        purpose: String(row.purpose ?? "").trim(),
        fingerprint,
        synthetic: true,
      }));
    } catch (err) {
      rejected.push(deepFreeze({ rowIndex: i, reason: String(err?.message || err) }));
    }
  }

  const statementDigest = sha256Hex(JSON.stringify(imported.map((x) => x.fingerprint)));
  return deepFreeze({
    ok: true,
    mode: "synthetic-offline-only",
    companyId,
    statementId: statementId.trim(),
    imported,
    duplicates,
    rejected,
    statementDigest,
    nextFingerprints: [...seen],
  });
}

/**
 * Reconciles imported synthetic bank transactions against open items.
 * Handles full, partial, overpayment (flagged for review), ambiguous, and unmatched rows.
 */
export function reconcileStatementTransactions({ companyId, transactions, openItems, confirmed = [] }) {
  assertBankCompany(companyId);
  const results = [];
  let totalCreditCents = 0;
  let totalDebitCents = 0;
  let matchedCount = 0;
  let partialCount = 0;
  let overpaymentCount = 0;
  let unmatchedCount = 0;
  let ambiguousCount = 0;

  for (const tx of transactions) {
    if (tx.companyId !== companyId) throw new Error("TENANT_MISMATCH_IN_RECONCILIATION");
    if (tx.amountCents > 0) totalCreditCents += tx.amountCents;
    else totalDebitCents += Math.abs(tx.amountCents);

    const suggestions = suggestBankMatches(tx, openItems, confirmed, companyId);
    if (suggestions.length === 1) {
      const match = suggestions[0];
      matchedCount++;
      if (match.kind === "partial") partialCount++;
      results.push(deepFreeze({
        transactionId: tx.id,
        fingerprint: tx.fingerprint,
        amountCents: tx.amountCents,
        status: match.kind === "full" ? "matched_full" : "matched_partial",
        itemId: match.itemId,
        reference: match.reference,
        partner: match.partner,
        appliedCents: match.appliedCents,
        remainingAfterCents: match.remainingCents - match.appliedCents,
        needsHumanConfirmation: true,
      }));
      continue;
    }

    if (suggestions.length > 1) {
      ambiguousCount++;
      results.push(deepFreeze({
        transactionId: tx.id,
        fingerprint: tx.fingerprint,
        amountCents: tx.amountCents,
        status: "ambiguous",
        candidates: suggestions.map((s) => s.itemId),
        needsHumanConfirmation: true,
      }));
      continue;
    }

    // Check overpayment scenario (same ref/currency/direction, amount exceeds remaining).
    const bankRef = normalizeSi12Reference(tx.reference);
    const txDir = tx.amountCents > 0 ? "credit" : "debit";
    const overpaid = openItems.find((item) => {
      if (item.companyId !== companyId || item.currency !== tx.currency || item.direction !== txDir) return false;
      const ref = normalizeSi12Reference(item.reference);
      if (ref.length < 5 || !bankRef.includes(ref)) return false;
      const used = confirmed
        .filter((r) => r.companyId === companyId && r.itemId === item.id)
        .reduce((acc, r) => acc + r.appliedCents, 0);
      const remaining = item.openCents - used;
      return remaining > 0 && Math.abs(tx.amountCents) > remaining;
    });

    if (overpaid) {
      const used = confirmed
        .filter((r) => r.companyId === companyId && r.itemId === overpaid.id)
        .reduce((acc, r) => acc + r.appliedCents, 0);
      const remaining = overpaid.openCents - used;
      overpaymentCount++;
      results.push(deepFreeze({
        transactionId: tx.id,
        fingerprint: tx.fingerprint,
        amountCents: tx.amountCents,
        status: "overpayment_review_required",
        itemId: overpaid.id,
        reference: overpaid.reference,
        remainingCents: remaining,
        overpaymentCents: Math.abs(tx.amountCents) - remaining,
        needsHumanConfirmation: true,
      }));
      continue;
    }

    unmatchedCount++;
    results.push(deepFreeze({
      transactionId: tx.id,
      fingerprint: tx.fingerprint,
      amountCents: tx.amountCents,
      status: "unmatched",
      needsHumanConfirmation: true,
    }));
  }

  return deepFreeze({
    companyId,
    summary: {
      totalTransactions: transactions.length,
      totalCreditCents,
      totalDebitCents,
      matchedCount,
      partialCount,
      overpaymentCount,
      ambiguousCount,
      unmatchedCount,
    },
    results,
  });
}

function escapeCsvCell(value) {
  let str = String(value ?? "");
  // CWE-1236 formula injection neutralization.
  if (/^[=+\-@\t\r]/.test(str)) {
    str = `'${str}`;
  }
  return `"${str.replace(/"/g, '""')}"`;
}

export function exportReconciliationCsv(reconciliation) {
  const header = ["transactionId", "status", "itemId", "reference", "amountEur", "needsHumanConfirmation"];
  const lines = [header.join(",")];
  for (const r of reconciliation.results) {
    const eur = (r.amountCents / 100).toFixed(2);
    lines.push([
      escapeCsvCell(r.transactionId),
      escapeCsvCell(r.status),
      escapeCsvCell(r.itemId ?? ""),
      escapeCsvCell(r.reference ?? ""),
      escapeCsvCell(eur),
      escapeCsvCell(r.needsHumanConfirmation ? "YES" : "NO"),
    ].join(","));
  }
  return lines.join("\n");
}
