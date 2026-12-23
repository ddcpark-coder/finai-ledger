// FinAI B05 — Double-Entry & Period-Lock Accounting Guard Engine (synthetic/offline core).
// Uses STRICT integer minor units (cents) — zero floating-point rounding drift.
// Enforces:
//   - Balanced double-entry postings: SUM(debitCents) === SUM(creditCents) > 0.
//   - Exact Slovenian VAT rates (22%, 9.5%, 5%, 0%) with integer half-away-from-zero rounding.
//   - Idempotency key to prevent duplicate postings.
//   - Closed fiscal period hard lock (corrections via reversing/storno entry in an open period).
//   - Deep-frozen immutable posted journal entries & append-only audit log.

export const SLOVENIAN_VAT_BPS = Object.freeze({
  "22": 2200,
  "9.5": 950,
  "5": 500,
  "0": 0,
});

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

// Exact integer rounding (half away from zero) using basis points (10000 bps = 100%).
export function calculateVatCents(netCents, vatRateKey) {
  if (!Number.isSafeInteger(netCents)) throw new Error("INVALID_NET_CENTS: mora biti celo število centov.");
  const bps = SLOVENIAN_VAT_BPS[String(vatRateKey)];
  if (bps === undefined) throw new Error(`UNSUPPORTED_VAT_RATE: '${vatRateKey}'`);
  const sign = netCents < 0 ? -1 : 1;
  const absNet = Math.abs(netCents);
  const vatAbs = Math.floor((absNet * bps + 5000) / 10000);
  const vatCents = sign * vatAbs;
  return Object.freeze({
    netCents,
    vatCents,
    grossCents: netCents + vatCents,
    vatRateKey: String(vatRateKey),
  });
}

function assertAuth(ctx, requiredPerm) {
  if (!ctx || typeof ctx.tenantId !== "string" || !ctx.tenantId.trim()) throw new Error("UNVERIFIED_TENANT");
  if (!ctx || typeof ctx.userId !== "string" || !ctx.userId.trim()) throw new Error("UNVERIFIED_USER");
  const perms = new Set(Array.isArray(ctx.permissions) ? ctx.permissions : []);
  if (requiredPerm && !perms.has(requiredPerm)) {
    throw new Error(`PERMISSION_DENIED: manjka dovoljenje '${requiredPerm}'.`);
  }
}

export function createLedgerEntryGuard() {
  const entries = new Map();
  const idempotency = new Set();
  const closedPeriods = new Set();
  const audit = [];

  function periodKey(tenantId, period) {
    return `${tenantId}:${String(period).trim()}`;
  }

  function validateLines(lines) {
    if (!Array.isArray(lines) || lines.length < 2) {
      return { ok: false, reason: "MINIMUM_TWO_LINES_REQUIRED" };
    }
    let totalDebit = 0;
    let totalCredit = 0;
    for (const line of lines) {
      if (!line || typeof line.accountCode !== "string" || !/^\d{3,8}$/.test(line.accountCode)) {
        return { ok: false, reason: "INVALID_ACCOUNT_CODE" };
      }
      const d = line.debitCents ?? 0;
      const c = line.creditCents ?? 0;
      if (!Number.isSafeInteger(d) || !Number.isSafeInteger(c) || d < 0 || c < 0) {
        return { ok: false, reason: "INVALID_MINOR_UNIT_AMOUNT" };
      }
      if ((d > 0 && c > 0) || (d === 0 && c === 0)) {
        return { ok: false, reason: "LINE_MUST_BE_DEBIT_OR_CREDIT" };
      }
      totalDebit += d;
      totalCredit += c;
    }
    if (totalDebit <= 0 || totalDebit !== totalCredit) {
      return { ok: false, reason: "UNBALANCED_JOURNAL_ENTRY", totalDebit, totalCredit };
    }
    return { ok: true, totalDebit, totalCredit };
  }

  return Object.freeze({
    closePeriod({ ctx, period }) {
      assertAuth(ctx, "ledger.close_period");
      if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(period || ""))) {
        return { ok: false, reason: "INVALID_PERIOD_FORMAT" };
      }
      closedPeriods.add(periodKey(ctx.tenantId, period));
      audit.push(deepFreeze({ id: `led-aud-${audit.length + 1}`, tenantId: ctx.tenantId, actor: ctx.userId, action: "period.close", period, timestamp: new Date().toISOString() }));
      return { ok: true, period };
    },

    postEntry({ ctx, entryId, period, description, lines, idempotencyKey }) {
      assertAuth(ctx, "ledger.post");
      if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(period || ""))) {
        return { ok: false, reason: "INVALID_PERIOD_FORMAT" };
      }
      if (closedPeriods.has(periodKey(ctx.tenantId, period))) {
        return { ok: false, reason: "PERIOD_CLOSED" };
      }
      if (!idempotencyKey || typeof idempotencyKey !== "string") {
        return { ok: false, reason: "IDEMPOTENCY_KEY_REQUIRED" };
      }
      const idemKey = `${ctx.tenantId}:${idempotencyKey}`;
      if (idempotency.has(idemKey)) {
        return { ok: false, reason: "DUPLICATE_POSTING_REJECTED" };
      }
      const key = `${ctx.tenantId}:${String(entryId || "").trim()}`;
      if (!entryId || entries.has(key)) {
        return { ok: false, reason: "INVALID_OR_DUPLICATE_ENTRY_ID" };
      }

      const check = validateLines(lines);
      if (!check.ok) return check;

      const entry = deepFreeze({
        entryId: String(entryId).trim(),
        tenantId: ctx.tenantId,
        period,
        description: String(description || ""),
        lines: lines.map((l) => ({
          accountCode: l.accountCode,
          debitCents: l.debitCents ?? 0,
          creditCents: l.creditCents ?? 0,
          costCenter: l.costCenter ?? null,
        })),
        totalDebitCents: check.totalDebit,
        totalCreditCents: check.totalCredit,
        status: "posted",
        reversalOf: null,
        postedBy: ctx.userId,
        postedAt: new Date().toISOString(),
      });
      entries.set(key, entry);
      idempotency.add(idemKey);
      audit.push(deepFreeze({ id: `led-aud-${audit.length + 1}`, tenantId: ctx.tenantId, actor: ctx.userId, action: "ledger.post", entryId: entry.entryId, period, timestamp: entry.postedAt }));
      return { ok: true, entry };
    },

    // Storno/reversal creates a NEW balanced entry with swapped debit/credit in an OPEN period.
    reverseEntry({ ctx, originalEntryId, reversalEntryId, targetPeriod, idempotencyKey }) {
      assertAuth(ctx, "ledger.post");
      const orig = entries.get(`${ctx.tenantId}:${originalEntryId}`);
      if (!orig) return { ok: false, reason: "ORIGINAL_ENTRY_NOT_FOUND" };
      const reversedLines = orig.lines.map((l) => ({
        accountCode: l.accountCode,
        debitCents: l.creditCents,
        creditCents: l.debitCents,
        costCenter: l.costCenter,
      }));
      const res = this.postEntry({
        ctx,
        entryId: reversalEntryId,
        period: targetPeriod,
        description: `Storno ${orig.entryId}`,
        lines: reversedLines,
        idempotencyKey,
      });
      if (!res.ok) return res;
      return { ok: true, reversalEntry: res.entry, originalEntryId: orig.entryId };
    },

    listEntries({ ctx }) {
      assertAuth(ctx, "ledger.read");
      return [...entries.values()].filter((e) => e.tenantId === ctx.tenantId);
    },

    getAuditTrail({ ctx }) {
      assertAuth(ctx, "ledger.read");
      return audit.filter((a) => a.tenantId === ctx.tenantId);
    },
  });
}
