// FinAI B02 — DMS Document Approval Workflow with Separation-of-Duties (SoD).
// Prevents self-approval when requireSeparationOfDuties is enabled, enforces tenant isolation,
// and keeps an append-only immutable audit history.

function assertAuth(ctx, perm) {
  if (!ctx?.tenantId || !ctx?.userId) throw new Error("UNVERIFIED_IDENTITY");
  const perms = new Set(Array.isArray(ctx.permissions) ? ctx.permissions : []);
  if (perm && !perms.has(perm)) throw new Error(`PERMISSION_DENIED: '${perm}'`);
}

export function createDmsApprovalWorkflow({ requireSeparationOfDuties = true } = {}) {
  const requests = new Map();
  const audit = [];

  return Object.freeze({
    submitForApproval({ ctx, docId, note = "" }) {
      assertAuth(ctx, "dms.write");
      const key = `${ctx.tenantId}:${String(docId).trim()}`;
      if (requests.has(key) && requests.get(key).status === "pending") {
        return { ok: false, reason: "APPROVAL_ALREADY_PENDING" };
      }
      const req = {
        docId: String(docId).trim(),
        tenantId: ctx.tenantId,
        submittedBy: ctx.userId,
        status: "pending",
        reviewedBy: null,
        note: String(note || "").slice(0, 240),
        submittedAt: new Date().toISOString(),
      };
      requests.set(key, req);
      audit.push(Object.freeze({ action: "submit", tenantId: ctx.tenantId, docId: req.docId, actor: ctx.userId, timestamp: req.submittedAt }));
      return { ok: true, request: Object.freeze({ ...req }) };
    },

    decide({ ctx, docId, decision, comment = "" }) {
      assertAuth(ctx, "dms.approve");
      if (!["approved", "rejected"].includes(decision)) {
        return { ok: false, reason: "INVALID_DECISION" };
      }
      const key = `${ctx.tenantId}:${String(docId).trim()}`;
      const req = requests.get(key);
      if (!req) return { ok: false, reason: "REQUEST_NOT_FOUND" };
      if (req.status !== "pending") return { ok: false, reason: "ALREADY_DECIDED" };
      if (requireSeparationOfDuties && req.submittedBy === ctx.userId) {
        return { ok: false, reason: "SELF_APPROVAL_FORBIDDEN" };
      }
      req.status = decision;
      req.reviewedBy = ctx.userId;
      req.comment = String(comment || "").slice(0, 240);
      req.decidedAt = new Date().toISOString();
      audit.push(Object.freeze({ action: decision, tenantId: ctx.tenantId, docId: req.docId, actor: ctx.userId, timestamp: req.decidedAt }));
      return { ok: true, request: Object.freeze({ ...req }) };
    },

    getStatus({ ctx, docId }) {
      assertAuth(ctx, "dms.read");
      const req = requests.get(`${ctx.tenantId}:${String(docId).trim()}`);
      return req ? Object.freeze({ ...req }) : null;
    },

    getAuditTrail({ ctx }) {
      assertAuth(ctx, "dms.read");
      return audit.filter((a) => a.tenantId === ctx.tenantId);
    },
  });
}
