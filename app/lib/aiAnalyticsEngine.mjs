// FinAI Cycle VII-A (A10) — Deterministic Local Financial Anomaly & Explanation Engine.
// Zero external API calls, zero paid providers (DeepSeek remains inactive/on hold).
// All outputs are strictly advisory: proposalOnly: true, requiresHumanReview: true, autoPostForbidden: true.

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

/**
 * Analyzes read-only trial balance, overdue open items, and VAT draft counts.
 * Returns structured anomalies and SL/EN human-readable explanations in integer cents.
 */
export function analyzeFinancialAnomalies({
  trialBalance,
  overdueOpenCents = 0,
  totalOpenCents = 0,
  vatDraftCount = 0,
  lang = "sl",
} = {}) {
  const isEn = lang === "en";
  const anomalies = [];

  if (trialBalance && trialBalance.balanced === false) {
    const diff = (trialBalance.totalDebitCents ?? 0) - (trialBalance.totalCreditCents ?? 0);
    anomalies.push({
      code: "UNBALANCED_TRIAL_BALANCE",
      severity: "critical",
      differenceCents: diff,
      message: isEn
        ? `Trial balance is out of balance by ${(Math.abs(diff) / 100).toFixed(2)} EUR.`
        : `Bruto bilanca ni uravnotežena za ${(Math.abs(diff) / 100).toFixed(2)} EUR.`,
    });
  }

  for (const row of trialBalance?.rows || []) {
    if (row.accountCode === "1100" && row.balanceCents < 0) {
      anomalies.push({
        code: "NEGATIVE_BANK_BALANCE",
        severity: "warning",
        accountCode: row.accountCode,
        balanceCents: row.balanceCents,
        message: isEn
          ? "Bank control account (1100) has a negative balance — review bank statements."
          : "Bančni konto (1100) ima negativno stanje — preverite bančne izpiske.",
      });
    }
    if (row.accountCode === "1200" && row.balanceCents < 0) {
      anomalies.push({
        code: "CREDIT_RECEIVABLES_BALANCE",
        severity: "info",
        accountCode: row.accountCode,
        balanceCents: row.balanceCents,
        message: isEn
          ? "Receivables account (1200) is negative — possible overpayment or unapplied advance."
          : "Konto terjatev (1200) je negativen — možno preplačilo ali neusklajen avans.",
      });
    }
  }

  if (totalOpenCents > 0 && overdueOpenCents > 0 && overdueOpenCents * 100 >= totalOpenCents * 40) {
    anomalies.push({
      code: "HIGH_OVERDUE_SHARE",
      severity: "warning",
      overdueSharePct: Math.round((overdueOpenCents * 100) / totalOpenCents),
      message: isEn
        ? "Overdue receivables represent 40% or more of total open items."
        : "Zapadle terjatve predstavljajo 40 % ali več vseh odprtih postavk.",
    });
  }

  if (Number.isSafeInteger(vatDraftCount) && vatDraftCount > 0) {
    anomalies.push({
      code: "VAT_DRAFT_BACKLOG",
      severity: "info",
      vatDraftCount,
      message: isEn
        ? `${vatDraftCount} draft invoice(s) are excluded from DDV-O until posted.`
        : `${vatDraftCount} osnutkov računov ni vključenih v DDV-O do knjiženja.`,
    });
  }

  return deepFreeze({
    providerId: "deterministic_local",
    externalTransfer: false,
    synthetic: true,
    anomalyCount: anomalies.length,
    anomalies,
    proposalOnly: true,
    requiresHumanReview: true,
    autoPostForbidden: true,
    summary: isEn
      ? anomalies.length === 0
        ? "No anomalies detected in the supplied snapshot (advisory only)."
        : `${anomalies.length} advisory finding(s) detected — human review required.`
      : anomalies.length === 0
        ? "V posredovanem posnetku ni zaznanih nepravilnosti (informativno)."
        : `Zaznanih ${anomalies.length} predlogov/opozoril — potreben je ročni pregled.`,
  });
}
