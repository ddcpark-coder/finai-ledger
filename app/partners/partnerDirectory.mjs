// FinAI B01 — CRM Partner Directory (tenant-isolated registry of partners, contacts,
// branches, and commercial chain links: quote -> order -> delivery -> invoice -> payment).

export function createPartnerDirectory() {
  const partners = new Map();

  function keyOf(tenantId, partnerId) {
    return `${tenantId}:${String(partnerId).trim()}`;
  }

  return Object.freeze({
    upsertPartner({ tenantId, partnerId, name, role = "customer", taxNumber = "", creditLimitCents = 0, paymentTermsDays = 15, contacts = [], branches = [], linkedDocs = [] }) {
      if (!tenantId || !partnerId || !name) return { ok: false, reason: "MISSING_REQUIRED_FIELDS" };
      if (!["customer", "supplier", "both"].includes(role)) return { ok: false, reason: "INVALID_ROLE" };
      const record = Object.freeze({
        tenantId,
        partnerId: String(partnerId).trim(),
        name: String(name).trim(),
        role,
        taxNumber: String(taxNumber || "").trim(),
        creditLimitCents: Number.isSafeInteger(creditLimitCents) && creditLimitCents >= 0 ? creditLimitCents : 0,
        paymentTermsDays: Number.isInteger(paymentTermsDays) && paymentTermsDays >= 0 ? paymentTermsDays : 15,
        contacts: Object.freeze(contacts.map((c) => Object.freeze({ ...c }))),
        branches: Object.freeze(branches.map((b) => Object.freeze({ ...b }))),
        linkedDocs: Object.freeze(linkedDocs.map((d) => Object.freeze({ ...d }))),
      });
      partners.set(keyOf(tenantId, partnerId), record);
      return { ok: true, partner: record };
    },

    getPartner({ tenantId, partnerId }) {
      if (!tenantId || !partnerId) return null;
      return partners.get(keyOf(tenantId, partnerId)) ?? null;
    },

    search({ tenantId, query = "", role = null }) {
      if (!tenantId) throw new Error("TENANT_ID_REQUIRED");
      const q = String(query || "").toLowerCase();
      return [...partners.values()]
        .filter((p) => p.tenantId === tenantId)
        .filter((p) => !role || p.role === role || p.role === "both")
        .filter((p) => !q || p.name.toLowerCase().includes(q) || p.partnerId.toLowerCase().includes(q) || p.taxNumber.toLowerCase().includes(q));
    },
  });
}
