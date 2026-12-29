// FinAI SP09 (P20) — FinAI Academy Contextual Help & Procedures Catalog (SL/EN).
// Supports adaptive complexity levels: Osnovno, Običajno, Napredno.

const ENTRIES = Object.freeze([
  Object.freeze({
    id: "acc-double-entry",
    module: "accounting",
    level: "Osnovno",
    title: { sl: "Dvostavno knjiženje in ravnovesje", en: "Double-entry booking and balance" },
    summary: {
      sl: "Vsaka temeljnica mora imeti vsoto breme (D) enako vsoti dobro (K) v celih centih; zaprta obdobja so zaklenjena, popravki se izvedejo s stornom.",
      en: "Every journal entry must have total debit equal to total credit in integer cents; closed periods are locked and corrected via reversal.",
    },
  }),
  Object.freeze({
    id: "vat-ddv-o",
    module: "vat",
    level: "Običajno",
    title: { sl: "DDV-O evidenca in slovenske stopnje", en: "DDV-O evidence and Slovenian VAT rates" },
    summary: {
      sl: "Podprte stopnje so 22 %, 9,5 %, 5 % in 0 %. Osnutki niso vključeni v obračun; izračun uporablja zaokroževanje na najbližji cent.",
      en: "Supported rates are 22%, 9.5%, 5% and 0%. Unposted drafts are excluded; rounding uses exact integer cents.",
    },
  }),
  Object.freeze({
    id: "bank-recon-proposals",
    module: "banking",
    level: "Običajno",
    title: { sl: "Bančno usklajevanje in neodvisni pregled", en: "Bank reconciliation and independent review" },
    summary: {
      sl: "Uvoženi izpiski se razvrstijo po prstnem odtisu SHA-256. Predlagane temeljnice zahtevajo potrditev drugega uporabnika (samopotrjevanje je prepovedano).",
      en: "Imported statements are deduplicated by SHA-256 fingerprint. Posting proposals require an independent reviewer (self-approval is forbidden).",
    },
  }),
  Object.freeze({
    id: "inv-bom-mrp",
    module: "inventory",
    level: "Napredno",
    title: { sl: "Večnivojski BOM, MRP in sledljivost LOT", en: "Multi-level BOM, MRP and LOT traceability" },
    summary: {
      sl: "Kosovnice preprečujejo krožne odvisnosti. MRP izračuna neto manko brez samodejnega naročanja; sledljivost povezuje LOT, delovni nalog, podpisano dobavnico in račun.",
      en: "BOMs reject circular references. MRP computes net shortages without auto-ordering; traceability links LOT, work order, signed delivery note and invoice.",
    },
  }),
  Object.freeze({
    id: "dms-ocr-gate",
    module: "documents",
    level: "Osnovno",
    title: { sl: "DMS arhiv in obvezna potrditev OCR", en: "DMS archive and mandatory OCR review" },
    summary: {
      sl: "Dokumenta z OCR ni mogoče knjižiti pred človeškim pregledom. Po knjiženju je dokument nespremenljiv.",
      en: "OCR-extracted documents cannot be posted before human review. Once posted, documents are immutable.",
    },
  }),
  Object.freeze({
    id: "uvd-profiles",
    module: "uvd",
    level: "Običajno",
    title: { sl: "Universal Visual Designer profili in varnost", en: "Universal Visual Designer profiles and safety" },
    summary: {
      sl: "UVD prilagaja izključno predstavitev (mreže, teme, vidnost). Ne more spreminjati računovodske logike ali zaobiti sistemskih zaklepov.",
      en: "UVD customizes presentation only (grids, themes, visibility). It cannot alter accounting logic or bypass system locks.",
    },
  }),
]);

export function searchAcademy({ query = "", module = null, lang = "sl", level = null } = {}) {
  const l = lang === "en" ? "en" : "sl";
  const q = String(query || "").trim().toLowerCase();
  return Object.freeze(
    ENTRIES
      .filter((e) => !module || e.module === module)
      .filter((e) => !level || e.level === level)
      .map((e) => Object.freeze({
        id: e.id,
        module: e.module,
        level: e.level,
        title: e.title[l],
        summary: e.summary[l],
      }))
      .filter((e) => !q || e.title.toLowerCase().includes(q) || e.summary.toLowerCase().includes(q))
  );
}
