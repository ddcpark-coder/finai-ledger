// FinAI B02 — DMS Digital Archive Engine (synthetic/offline core).
// Security & accounting invariants:
//   - Tenant isolation & deny-by-default permissions (dms.read, dms.write, dms.post).
//   - Real cryptographic SHA-256 checksum over UTF-8 document payload.
//   - Immutable append-only version history (deep-frozen snapshots).
//   - Posted documents (linked to journalEntryId) CANNOT be edited or deleted.
//   - OCR results ALWAYS require explicit human review before any business action.

const UTF8_ENCODER = new TextEncoder();

export const DOCUMENT_CLASSES = Object.freeze([
  "incoming_invoice",
  "outgoing_invoice",
  "delivery_note",
  "sales_order",
  "purchase_order",
  "contract",
  "bank_statement",
  "storno",
  "other",
]);

function deepFreeze(value, seen = new WeakSet()) {
  if (value === null || typeof value !== "object") return value;
  if (seen.has(value)) return value;
  seen.add(value);
  for (const key of Object.keys(value)) deepFreeze(value[key], seen);
  return Object.freeze(value);
}

async function computeSha256Hex(input) {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle || typeof subtle.digest !== "function") {
    throw new Error("SHA256_UNAVAILABLE: Web Crypto API ni na voljo.");
  }
  const buf = await subtle.digest("SHA-256", UTF8_ENCODER.encode(String(input)));
  return Array.from(new Uint8Array(buf))
    .map((b) => b.toString(16).padStart(2, "0"))
    .join("");
}

function assertAuth(ctx, requiredPerm) {
  if (!ctx || typeof ctx.tenantId !== "string" || !ctx.tenantId.trim()) {
    throw new Error("UNVERIFIED_TENANT");
  }
  if (!ctx || typeof ctx.userId !== "string" || !ctx.userId.trim()) {
    throw new Error("UNVERIFIED_USER");
  }
  const perms = new Set(Array.isArray(ctx.permissions) ? ctx.permissions : []);
  if (requiredPerm && !perms.has(requiredPerm)) {
    throw new Error(`PERMISSION_DENIED: manjka dovoljenje '${requiredPerm}'.`);
  }
}

export function createDmsArchiveEngine() {
  const docs = new Map();
  const audit = [];

  function logAudit(ctx, action, docId, details = {}) {
    audit.push(
      deepFreeze({
        id: `dms-aud-${audit.length + 1}`,
        tenantId: ctx.tenantId,
        actor: ctx.userId,
        action,
        docId,
        details,
        timestamp: new Date().toISOString(),
      })
    );
  }

  return Object.freeze({
    async createDocument({ ctx, docId, docClass, title, content, metadata = {}, ocrExtracted = null }) {
      assertAuth(ctx, "dms.write");
      if (!DOCUMENT_CLASSES.includes(docClass)) {
        return { ok: false, reason: "INVALID_DOCUMENT_CLASS" };
      }
      const key = `${ctx.tenantId}:${String(docId || "").trim()}`;
      if (!docId || docs.has(key)) {
        return { ok: false, reason: "INVALID_OR_DUPLICATE_DOC_ID" };
      }
      const payloadStr = typeof content === "string" ? content : JSON.stringify(content ?? "");
      const sha256 = await computeSha256Hex(payloadStr);
      const now = new Date().toISOString();
      const v1 = deepFreeze({
        version: 1,
        title: String(title || docId),
        sha256,
        metadata: { ...metadata },
        createdBy: ctx.userId,
        createdAt: now,
      });
      const entry = {
        key,
        tenantId: ctx.tenantId,
        docId: String(docId).trim(),
        docClass,
        status: "draft",
        journalEntryId: null,
        ocrStatus: ocrExtracted ? "requires_human_review" : "none",
        autoPostedByOcr: false,
        versions: [v1],
      };
      docs.set(key, entry);
      logAudit(ctx, "dms.create", entry.docId, { docClass, sha256, ocrStatus: entry.ocrStatus });
      return { ok: true, document: deepFreeze({ ...entry, versions: [...entry.versions] }) };
    },

    async addVersion({ ctx, docId, title, content, metadata = {} }) {
      assertAuth(ctx, "dms.write");
      const key = `${ctx.tenantId}:${String(docId || "").trim()}`;
      const entry = docs.get(key);
      if (!entry) return { ok: false, reason: "DOCUMENT_NOT_FOUND" };
      if (entry.status === "posted") {
        return { ok: false, reason: "POSTED_DOCUMENT_IMMUTABLE" };
      }
      const payloadStr = typeof content === "string" ? content : JSON.stringify(content ?? "");
      const sha256 = await computeSha256Hex(payloadStr);
      const next = deepFreeze({
        version: entry.versions.length + 1,
        title: String(title || entry.versions[entry.versions.length - 1].title),
        sha256,
        metadata: { ...metadata },
        createdBy: ctx.userId,
        createdAt: new Date().toISOString(),
      });
      entry.versions.push(next);
      logAudit(ctx, "dms.addVersion", entry.docId, { version: next.version, sha256 });
      return { ok: true, version: next.version, sha256 };
    },

    linkPostedJournal({ ctx, docId, journalEntryId }) {
      assertAuth(ctx, "dms.post");
      const key = `${ctx.tenantId}:${String(docId || "").trim()}`;
      const entry = docs.get(key);
      if (!entry) return { ok: false, reason: "DOCUMENT_NOT_FOUND" };
      if (entry.status === "posted") return { ok: false, reason: "ALREADY_POSTED" };
      if (entry.ocrStatus === "requires_human_review") {
        return { ok: false, reason: "OCR_REVIEW_REQUIRED_BEFORE_POSTING" };
      }
      if (!journalEntryId || typeof journalEntryId !== "string") {
        return { ok: false, reason: "INVALID_JOURNAL_ENTRY_ID" };
      }
      entry.status = "posted";
      entry.journalEntryId = journalEntryId;
      logAudit(ctx, "dms.linkPostedJournal", entry.docId, { journalEntryId });
      return { ok: true, status: "posted", journalEntryId };
    },

    confirmOcrReview({ ctx, docId }) {
      assertAuth(ctx, "dms.post");
      const key = `${ctx.tenantId}:${String(docId || "").trim()}`;
      const entry = docs.get(key);
      if (!entry) return { ok: false, reason: "DOCUMENT_NOT_FOUND" };
      if (entry.ocrStatus !== "requires_human_review") return { ok: false, reason: "NO_PENDING_OCR_REVIEW" };
      entry.ocrStatus = "reviewed";
      logAudit(ctx, "dms.confirmOcrReview", entry.docId);
      return { ok: true, ocrStatus: "reviewed" };
    },

    deleteDocument({ ctx, docId }) {
      assertAuth(ctx, "dms.write");
      const key = `${ctx.tenantId}:${String(docId || "").trim()}`;
      const entry = docs.get(key);
      if (!entry) return { ok: false, reason: "DOCUMENT_NOT_FOUND" };
      if (entry.status === "posted") {
        return { ok: false, reason: "POSTED_DOCUMENT_IMMUTABLE" };
      }
      docs.delete(key);
      logAudit(ctx, "dms.delete", entry.docId);
      return { ok: true };
    },

    search({ ctx, docClass = null, status = null, query = "" }) {
      assertAuth(ctx, "dms.read");
      const q = String(query || "").toLowerCase();
      return [...docs.values()]
        .filter((d) => d.tenantId === ctx.tenantId)
        .filter((d) => !docClass || d.docClass === docClass)
        .filter((d) => !status || d.status === status)
        .filter((d) => {
          if (!q) return true;
          const latest = d.versions[d.versions.length - 1];
          return d.docId.toLowerCase().includes(q) || latest.title.toLowerCase().includes(q);
        })
        .map((d) => deepFreeze({ ...d, versions: [...d.versions] }));
    },

    getAuditTrail({ ctx }) {
      assertAuth(ctx, "dms.read");
      return audit.filter((a) => a.tenantId === ctx.tenantId);
    },
  });
}
