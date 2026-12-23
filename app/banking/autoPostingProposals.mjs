// FinAI Phase D — Deterministic Auto-Posting Proposal Engine with Mandatory Human Review.
// Produces balanced double-entry journal PROPOSALS from reconciled bank transactions.
// Does NOT bypass the authoritative ledger or auto-post without independent review.
// Uses ledgerEntryGuard.mjs for final balanced posting checks, closed-period lock, and idempotency.

import crypto from "node:crypto";

const DEFAULT_ACCOUNTS = Object.freeze({
  bank: "1100",
  receivables: "1200",
  payables: "2200",
});

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

function assertCtx(ctx, perm) {
  if (!ctx || typeof ctx.tenantId !== "string" || !ctx.tenantId.trim()) throw new Error("UNVERIFIED_TENANT");
  if (!ctx || typeof ctx.userId !== "string" || !ctx.userId.trim()) throw new Error("UNVERIFIED_USER");
  const perms = new Set(Array.isArray(ctx.permissions) ? ctx.permissions : []);
  if (perm && !perms.has(perm)) {
    throw new Error(`PERMISSION_DENIED: manjka dovoljenje '${perm}'.`);
  }
}

export function createAutoPostingProposalQueue({ ledgerGuard, accounts = DEFAULT_ACCOUNTS } = {}) {
  if (!ledgerGuard || typeof ledgerGuard.postEntry !== "function") {
    throw new Error("LEDGER_GUARD_REQUIRED");
  }
  const proposals = new Map();
  const audit = [];

  function key(tenantId, proposalId) {
    return `${tenantId}:${proposalId}`;
  }

  return Object.freeze({
    /**
     * Generates a balanced posting PROPOSAL from a matched bank reconciliation row.
     * Always enters state 'review_required' — never auto-posts!
     */
    proposeFromBankMatch({ ctx, proposalId, period, reconciliationRow }) {
      assertCtx(ctx, "accounting.propose");
      if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(String(period || ""))) {
        return { ok: false, reason: "INVALID_PERIOD_FORMAT" };
      }
      if (!reconciliationRow || !["matched_full", "matched_partial"].includes(reconciliationRow.status)) {
        return { ok: false, reason: "ONLY_MATCHED_ROWS_ELIGIBLE" };
      }
      const id = String(proposalId || "").trim();
      if (!id || proposals.has(key(ctx.tenantId, id))) {
        return { ok: false, reason: "INVALID_OR_DUPLICATE_PROPOSAL_ID" };
      }
      const absCents = Math.abs(reconciliationRow.amountCents);
      if (!Number.isSafeInteger(absCents) || absCents <= 0) {
        return { ok: false, reason: "INVALID_MINOR_UNIT_AMOUNT" };
      }

      const isIncoming = reconciliationRow.amountCents > 0;
      const lines = isIncoming
        ? [
            { accountCode: accounts.bank, debitCents: absCents, creditCents: 0 },
            { accountCode: accounts.receivables, debitCents: 0, creditCents: absCents },
          ]
        : [
            { accountCode: accounts.payables, debitCents: absCents, creditCents: 0 },
            { accountCode: accounts.bank, debitCents: 0, creditCents: absCents },
          ];

      const idempotencyKey = `bank-prop:${crypto.createHash("sha256").update(`${ctx.tenantId}:${reconciliationRow.fingerprint}:${reconciliationRow.itemId}`).digest("hex").slice(0, 24)}`;

      const proposal = deepFreeze({
        proposalId: id,
        tenantId: ctx.tenantId,
        period,
        status: "review_required",
        synthetic: true,
        source: "bank_reconciliation_deterministic",
        transactionId: reconciliationRow.transactionId,
        fingerprint: reconciliationRow.fingerprint,
        itemId: reconciliationRow.itemId,
        reference: reconciliationRow.reference,
        amountCents: reconciliationRow.amountCents,
        lines,
        idempotencyKey,
        proposedBy: ctx.userId,
        reviewedBy: null,
        postedEntryId: null,
      });

      proposals.set(key(ctx.tenantId, id), proposal);
      audit.push(deepFreeze({
        id: `prop-aud-${audit.length + 1}`,
        tenantId: ctx.tenantId,
        actor: ctx.userId,
        action: "proposal.created",
        proposalId: id,
        timestamp: new Date().toISOString(),
      }));
      return { ok: true, proposal };
    },

    /**
     * Approves and forwards a reviewed proposal to ledgerEntryGuard.postEntry().
     * Enforces independent reviewer (SELF_APPROVAL_FORBIDDEN).
     */
    approveAndPost({ ctx, proposalId, entryId }) {
      assertCtx(ctx, "ledger.post");
      const k = key(ctx.tenantId, String(proposalId || "").trim());
      const current = proposals.get(k);
      if (!current) return { ok: false, reason: "PROPOSAL_NOT_FOUND" };
      if (current.status !== "review_required") {
        return { ok: false, reason: `INVALID_STATUS:${current.status}` };
      }
      if (current.proposedBy === ctx.userId) {
        return { ok: false, reason: "SELF_APPROVAL_FORBIDDEN" };
      }

      const posted = ledgerGuard.postEntry({
        ctx,
        entryId: entryId ?? `bank-${current.proposalId}`,
        period: current.period,
        description: `Bančno plačilo ${current.reference || current.transactionId} (${current.itemId})`,
        lines: current.lines,
        idempotencyKey: current.idempotencyKey,
      });
      if (!posted.ok) return posted;

      const updated = deepFreeze({
        ...current,
        status: "posted",
        reviewedBy: ctx.userId,
        postedEntryId: posted.entry.entryId,
      });
      proposals.set(k, updated);
      audit.push(deepFreeze({
        id: `prop-aud-${audit.length + 1}`,
        tenantId: ctx.tenantId,
        actor: ctx.userId,
        action: "proposal.approved_and_posted",
        proposalId: current.proposalId,
        entryId: posted.entry.entryId,
        timestamp: new Date().toISOString(),
      }));
      return { ok: true, proposal: updated, entry: posted.entry };
    },

    getProposal({ ctx, proposalId }) {
      assertCtx(ctx, "accounting.read");
      return proposals.get(key(ctx.tenantId, String(proposalId || "").trim())) ?? null;
    },

    getAudit({ ctx }) {
      assertCtx(ctx, "accounting.read");
      return deepFreeze(audit.filter((a) => a.tenantId === ctx.tenantId));
    },
  });
}
