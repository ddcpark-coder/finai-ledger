// Strictly synthetic/demo data adapter for UVD V4.1 VD-SP01.
// Never labels synthetic records as live production data.

const SYNTHETIC_KPI = Object.freeze([
  { id: "revenue", labelSl: "Prihodki (demo)", labelEn: "Revenue (demo)", value: "148.240 €", delta: "+12,4 %" },
  { id: "open_invoices", labelSl: "Odprti računi (demo)", labelEn: "Open invoices (demo)", value: "18", delta: "−3" },
  { id: "cash_balance", labelSl: "Denarno stanje (demo)", labelEn: "Cash balance (demo)", value: "62.910 €", delta: "+5,1 %" },
  { id: "overdue", labelSl: "Zapadli računi (demo)", labelEn: "Overdue (demo)", value: "4.120 €", delta: "+2" },
]);

const PARTNERS = [
  "Alpina Demo d.o.o.",
  "Sava Test d.d.",
  "Triglav Vzorčni s.p.",
  "Kras Primer d.o.o.",
  "Drava Sintetika d.o.o.",
  "Soča Demo Studio",
  "Pohorje Test d.o.o.",
  "Mura Primer d.d.",
];

const CITIES = ["Ljubljana", "Maribor", "Celje", "Koper", "Kranj", "Novo mesto", "Nova Gorica", "Ptuj"];
const STATUSES = ["plačano", "odprto", "zapadlo", "osnutek"];
const CATEGORIES = ["storitve", "blago", "licenca", "svetovanje"];

function buildSyntheticInvoices(count = 35) {
  const rows = [];
  for (let i = 1; i <= count; i += 1) {
    const day = String(((i * 3) % 28) + 1).padStart(2, "0");
    const month = String(((i % 6) + 7)).padStart(2, "0");
    const dueMonth = String(Math.min(12, ((i % 6) + 8))).padStart(2, "0");
    const baseAmount = 320 + ((i * 197) % 4800);
    const vat = Math.round(baseAmount * 0.22 * 100) / 100;
    rows.push({
      id: `inv-demo-${i}`,
      number: `RAC-2026-${String(i).padStart(4, "0")}`,
      partner: PARTNERS[i % PARTNERS.length],
      date: `2026-${month}-${day}`,
      dueDate: `2026-${dueMonth}-${day}`,
      amount: Math.round((baseAmount + vat) * 100) / 100,
      vat,
      status: STATUSES[i % STATUSES.length],
      category: CATEGORIES[i % CATEGORIES.length],
      currency: "EUR",
    });
  }
  return rows;
}

function buildSyntheticPartners(count = 12) {
  return Array.from({ length: count }, (_, idx) => ({
    id: `prt-demo-${idx + 1}`,
    code: `PAR-${String(idx + 1).padStart(3, "0")}`,
    name: PARTNERS[idx % PARTNERS.length] + (idx >= PARTNERS.length ? ` #${idx + 1}` : ""),
    city: CITIES[idx % CITIES.length],
    taxId: `SI${String(10000000 + idx * 13579).slice(0, 8)}`,
    status: idx % 3 === 0 ? "aktivno" : idx % 3 === 1 ? "pregled" : "demo",
    balance: Math.round((850 + ((idx * 733) % 9500)) * 100) / 100,
  }));
}

const SYNTHETIC_INVOICES = Object.freeze(buildSyntheticInvoices(35));
const SYNTHETIC_PARTNERS = Object.freeze(buildSyntheticPartners(12));

const SYNTHETIC_CASHFLOW = Object.freeze([
  { month: "Jul", inflow: 22400, outflow: 17100 },
  { month: "Avg", inflow: 19800, outflow: 15900 },
  { month: "Sep", inflow: 27300, outflow: 18400 },
  { month: "Okt", inflow: 25100, outflow: 19200 },
  { month: "Nov", inflow: 28900, outflow: 21050 },
  { month: "Dec", inflow: 31400, outflow: 22800 },
]);

const SYNTHETIC_ALERTS = Object.freeze([
  { id: "al-1", severity: "warn", textSl: "3 sintetični računi zapadejo v naslednjih 7 dneh.", textEn: "3 synthetic invoices are due in the next 7 days." },
  { id: "al-2", severity: "danger", textSl: "1 vzorčni dobavitelj čaka na potrditev (demo).", textEn: "1 sample supplier awaits approval (demo)." },
  { id: "al-3", severity: "ok", textSl: "Lokalna validacija sheme deluje brez napak.", textEn: "Local schema validation is healthy." },
  { id: "al-4", severity: "info", textSl: "Prikazani podatki so izključno sintetični (demo).", textEn: "Displayed data is strictly synthetic (demo)." },
  { id: "al-5", severity: "warn", textSl: "Osnutek postavitve je shranjen lokalno v brskalniku.", textEn: "Layout draft is stored locally in the browser." },
]);

export function createMockDataAdapter() {
  return Object.freeze({
    id: "uvd.adapter.mock",
    syntheticOnly: true,
    query(dataSourceId, options = {}) {
      const limit = Number.isInteger(options.limit) && options.limit > 0 ? options.limit : 10;
      const sortBy = typeof options.sortBy === "string" ? options.sortBy : null;
      const sortDir = options.sortDir === "asc" ? 1 : -1;

      if (dataSourceId === "finai.demo.kpi.summary") {
        return { synthetic: true, items: SYNTHETIC_KPI.slice(0, limit), total: SYNTHETIC_KPI.length };
      }

      if (dataSourceId === "finai.demo.invoices" || dataSourceId === "finai.demo.partners") {
        const source = dataSourceId === "finai.demo.invoices" ? SYNTHETIC_INVOICES : SYNTHETIC_PARTNERS;
        let items = [...source];
        if (sortBy) {
          items.sort((a, b) => {
            const av = a[sortBy];
            const bv = b[sortBy];
            if (typeof av === "number" && typeof bv === "number") return (av - bv) * sortDir;
            return String(av ?? "").localeCompare(String(bv ?? ""), "sl") * sortDir;
          });
        }
        return {
          synthetic: true,
          items: items.slice(0, Math.min(limit, items.length)),
          total: source.length,
        };
      }

      if (dataSourceId === "finai.demo.cashflow.chart") {
        return { synthetic: true, items: SYNTHETIC_CASHFLOW.slice(0, limit), total: SYNTHETIC_CASHFLOW.length };
      }

      if (dataSourceId === "finai.demo.alerts") {
        return { synthetic: true, items: SYNTHETIC_ALERTS.slice(0, limit), total: SYNTHETIC_ALERTS.length };
      }

      throw new Error(`Neznan podatkovni vir v MockDataAdapter: '${String(dataSourceId)}'`);
    },
  });
}
