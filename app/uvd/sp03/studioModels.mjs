// VD-SP03 extended widget registry, menu/navigation model, form designer, and screen designer.

import { createDefaultRegistries } from "../core/registries.mjs";

export function createSp03Registries() {
  const base = createDefaultRegistries();
  // Create a fresh mutable registry clone by adding SP03 widget descriptors.
  const sp03Widgets = [
    { id: "uvd.pivot", category: "table", titleKey: "comp.pivot", supportedDataSources: ["finai.demo.invoices", "finai.demo.partners"], defaultProps: { groupBy: "status", metric: "amount" } },
    { id: "uvd.analytics", category: "chart", titleKey: "comp.analytics", supportedDataSources: ["finai.demo.cashflow.chart"], defaultProps: { mode: "summary" } },
    { id: "uvd.form", category: "container", titleKey: "comp.form", supportedDataSources: [], defaultProps: { formId: "default-form" } },
    { id: "uvd.summary", category: "kpi", titleKey: "comp.summary", supportedDataSources: [], defaultProps: { value: "0", subtitle: "demo" } },
    { id: "uvd.badge", category: "alerts", titleKey: "comp.badge", supportedDataSources: [], defaultProps: { text: "Status", tone: "ok" } },
  ];
  return Object.freeze({
    ...base,
    extendedComponents: Object.freeze(sp03Widgets),
  });
}

// Pivot/group-by analytical helper (pure, synthetic only).
export function computePivotSummary(rows, groupBy = "status", metric = "amount") {
  const groups = new Map();
  for (const row of Array.isArray(rows) ? rows : []) {
    const key = String(row?.[groupBy] ?? "drugo");
    const val = Number(row?.[metric] ?? 0);
    const cur = groups.get(key) ?? { key, count: 0, total: 0 };
    cur.count += 1;
    cur.total += Number.isFinite(val) ? val : 0;
    groups.set(key, cur);
  }
  return [...groups.values()]
    .map((g) => ({ ...g, total: Math.round(g.total * 100) / 100 }))
    .sort((a, b) => b.total - a.total);
}

// Menu & Navigation visual model.
export function createDefaultNavigation() {
  return [
    { id: "nav-dashboard", labelSl: "Nadzorna plošča", labelEn: "Dashboard", targetScreenId: "screen-main", visible: true },
    { id: "nav-analyst", labelSl: "Analitika (Analyst)", labelEn: "Analyst view", targetScreenId: "screen-analyst", visible: true },
    { id: "nav-form", labelSl: "Oblikovalnik obrazcev", labelEn: "Form designer", targetScreenId: "screen-form", visible: true },
  ];
}

export function addMenuItem(items, item) {
  if (!item?.id || !item?.labelSl) throw new Error("Menijski element zahteva id in labelSl.");
  if (items.some((i) => i.id === item.id)) throw new Error(`Dvojnik ID menija: '${item.id}'.`);
  return [...items, { visible: true, labelEn: item.labelEn || item.labelSl, ...item }];
}

export function toggleMenuItemVisibility(items, id) {
  return items.map((i) => (i.id === id ? { ...i, visible: !i.visible } : i));
}

export function moveMenuItem(items, id, direction) {
  const idx = items.findIndex((i) => i.id === id);
  if (idx === -1) return items;
  const target = direction === "up" ? idx - 1 : idx + 1;
  if (target < 0 || target >= items.length) return items;
  const next = [...items];
  const [moved] = next.splice(idx, 1);
  next.splice(target, 0, moved);
  return next;
}

// Form Designer model.
export const SUPPORTED_FIELD_TYPES = Object.freeze(["text", "number", "date", "select", "checkbox"]);

export function createDefaultFormSchema() {
  return {
    id: "form-demo-invoice",
    titleSl: "Vzorčni obrazec (demo)",
    titleEn: "Sample form (demo)",
    fields: [
      { id: "f-number", name: "number", labelSl: "Številka računa", labelEn: "Invoice number", type: "text", required: true },
      { id: "f-partner", name: "partner", labelSl: "Partner", labelEn: "Partner", type: "text", required: true },
      { id: "f-amount", name: "amount", labelSl: "Znesek (EUR)", labelEn: "Amount (EUR)", type: "number", required: true },
      { id: "f-date", name: "date", labelSl: "Datum", labelEn: "Date", type: "date", required: false },
      { id: "f-status", name: "status", labelSl: "Status", labelEn: "Status", type: "select", options: ["osnutek", "odprto", "plačano"], required: false },
    ],
  };
}

export function addFormField(form, field) {
  if (!field?.name || !SUPPORTED_FIELD_TYPES.includes(field.type)) {
    throw new Error("Neveljavno polje obrazca.");
  }
  const id = field.id || `f-${field.name}-${form.fields.length + 1}`;
  return {
    ...form,
    fields: [
      ...form.fields,
      {
        id,
        name: field.name,
        labelSl: field.labelSl || field.name,
        labelEn: field.labelEn || field.name,
        type: field.type,
        required: Boolean(field.required),
        ...(field.options ? { options: [...field.options] } : {}),
      },
    ],
  };
}

// Screen Designer model.
export function createDefaultScreens() {
  return [
    { id: "screen-main", titleSl: "Glavni zaslon", titleEn: "Main screen", containerType: "tabs" },
    { id: "screen-analyst", titleSl: "Analyst način", titleEn: "Analyst mode", containerType: "split" },
    { id: "screen-form", titleSl: "Obrazec", titleEn: "Form", containerType: "flex" },
  ];
}

export function createScreen(screens, { id, titleSl, titleEn, containerType = "flex" }) {
  if (!id || !titleSl) throw new Error("Zaslon zahteva id in titleSl.");
  if (screens.some((s) => s.id === id)) throw new Error(`Zaslon '${id}' že obstaja.`);
  return [...screens, { id, titleSl, titleEn: titleEn || titleSl, containerType }];
}
