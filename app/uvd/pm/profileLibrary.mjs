// UVD V4.1 RC02 (PM06) — Starter synthetic profile library and template instantiation.
// All templates contain strictly synthetic/demo layouts and metadata.

import { cloneConfig, createDefaultWorkspace, updateGridDimensions, updateNode } from "../core/defaults.mjs";

function makeBaseLayout({ cols = 3, rows = 2, theme = "dark", density = "comfortable", label }) {
  const base = updateGridDimensions(createDefaultWorkspace(), cols, rows);
  base.theme = theme;
  base.density = density;
  base.root.label = label || `Mreža ${cols} × ${rows}`;
  return base;
}

export function createStarterTemplates() {
  const defaultLayout = makeBaseLayout({ cols: 3, rows: 2, label: "Privzeta mreža 3 × 2" });

  let accountingLayout = makeBaseLayout({ cols: 4, rows: 3, density: "compact", label: "Računovodstvo 4 × 3" });
  accountingLayout = updateNode(accountingLayout, "widget-invoices", (n) => ({
    ...n,
    geometry: { x: 0, y: 1, w: 3, h: 2 },
    props: {
      ...(n.props ?? {}),
      limit: 25,
      columns: ["number", "partner", "date", "dueDate", "amount", "vat", "status"],
    },
  }));

  let executiveLayout = makeBaseLayout({ cols: 3, rows: 2, theme: "light", label: "Vodstvo 3 × 2" });
  executiveLayout = updateNode(executiveLayout, "widget-cashflow", (n) => ({
    ...n,
    props: { ...(n.props ?? {}), chartType: "line" },
  }));

  let commercialLayout = makeBaseLayout({ cols: 3, rows: 2, label: "Komerciala 3 × 2" });
  commercialLayout = updateNode(commercialLayout, "widget-invoices", (n) => ({
    ...n,
    label: "Pregled partnerjev",
    dataSourceId: "finai.demo.partners",
    props: {
      title: "Partnerji (demo)",
      limit: 8,
      columns: ["code", "name", "city", "status", "balance"],
      sortBy: "code",
      sortDir: "asc",
    },
  }));

  let productionLayout = makeBaseLayout({ cols: 3, rows: 2, density: "compact", label: "Proizvodnja 3 × 2" });
  productionLayout = updateNode(productionLayout, "widget-alerts", (n) => ({
    ...n,
    style: { accent: "warn" },
  }));

  const minimalLayout = makeBaseLayout({ cols: 2, rows: 1, label: "Minimalistični 2 × 1" });
  minimalLayout.root.children = [
    {
      id: "widget-kpi-1",
      type: "widget",
      label: "Prihodki",
      componentId: "uvd.kpi",
      dataSourceId: "finai.demo.kpi.summary",
      actionIds: ["uvd.action.refresh"],
      geometry: { x: 0, y: 0, w: 1, h: 1 },
      styleClasses: ["uvd-card"],
      props: { title: "Prihodki (demo)", metricIndex: 0, showTrend: true },
    },
    {
      id: "widget-alerts",
      type: "widget",
      label: "Opozorila",
      componentId: "uvd.alerts",
      dataSourceId: "finai.demo.alerts",
      actionIds: ["uvd.action.refresh"],
      geometry: { x: 1, y: 0, w: 1, h: 1 },
      styleClasses: ["uvd-card"],
      props: { title: "Opozorila (demo)", limit: 5 },
    },
  ];

  let analyticsLayout = makeBaseLayout({ cols: 4, rows: 3, label: "Napredni analitični 4 × 3" });
  analyticsLayout = updateNode(analyticsLayout, "widget-cashflow", (n) => ({
    ...n,
    geometry: { x: 2, y: 1, w: 2, h: 1 },
    props: { ...(n.props ?? {}), chartType: "line" },
  }));

  return Object.freeze([
    {
      id: "tpl-default",
      nameSl: "Privzeti",
      nameEn: "Default",
      descriptionSl: "Uravnotežena 3 × 2 nadzorna plošča.",
      descriptionEn: "Balanced 3 × 2 dashboard.",
      layer: "system",
      layout: defaultLayout,
    },
    {
      id: "tpl-accounting",
      nameSl: "Računovodstvo",
      nameEn: "Accounting",
      descriptionSl: "4 × 3 pogled s tabelo računov (DDV, 25 vrstic).",
      descriptionEn: "4 × 3 view with invoice table (VAT, 25 rows).",
      layer: "system",
      layout: accountingLayout,
    },
    {
      id: "tpl-executive",
      nameSl: "Vodstvo",
      nameEn: "Executive",
      descriptionSl: "Svetli pregled KPI kazalnikov in črtastega denarnega toka.",
      descriptionEn: "Light overview of KPIs and line cashflow chart.",
      layer: "system",
      layout: executiveLayout,
    },
    {
      id: "tpl-commercial",
      nameSl: "Komerciala",
      nameEn: "Commercial",
      descriptionSl: "Pregled partnerjev in prodajnih kazalnikov.",
      descriptionEn: "Partner directory and sales metrics.",
      layer: "system",
      layout: commercialLayout,
    },
    {
      id: "tpl-production",
      nameSl: "Proizvodnja",
      nameEn: "Production",
      descriptionSl: "Kompaktni operativni pogled s poudarjenimi opozorili.",
      descriptionEn: "Compact operational view with highlighted alerts.",
      layer: "system",
      layout: productionLayout,
    },
    {
      id: "tpl-minimal",
      nameSl: "Minimalistični",
      nameEn: "Minimal",
      descriptionSl: "Čist 2 × 1 prikaz ključnih informacij.",
      descriptionEn: "Clean 2 × 1 view of key info.",
      layer: "system",
      layout: minimalLayout,
    },
    {
      id: "tpl-analytics",
      nameSl: "Napredni analitični",
      nameEn: "Advanced Analytics",
      descriptionSl: "4 × 3 analitična postavitev z razširjenim grafikonom.",
      descriptionEn: "4 × 3 analytics layout with expanded chart.",
      layer: "system",
      layout: analyticsLayout,
    },
  ]);
}

export function getTemplateLayout(templateId) {
  const found = createStarterTemplates().find((tpl) => tpl.id === templateId);
  return found ? cloneConfig(found.layout) : cloneConfig(createDefaultWorkspace());
}
