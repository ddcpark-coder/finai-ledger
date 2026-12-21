// UVD V4.1 explicit registries with contract checks.
// No dynamic code loading, no arbitrary reflection, no security bypasses.

export function createComponentRegistry() {
  const entries = new Map();
  return Object.freeze({
    register(definition) {
      if (!definition || typeof definition !== "object") {
        throw new Error("Definicija komponente mora biti objekt.");
      }
      const { id, category, titleKey, supportedDataSources = [], defaultProps = {} } = definition;
      if (typeof id !== "string" || !/^[a-z0-9][a-z0-9._-]{1,79}$/i.test(id)) {
        throw new Error(`Neveljaven ID komponente: ${String(id)}`);
      }
      if (entries.has(id)) {
        throw new Error(`Komponenta '${id}' je že registrirana.`);
      }
      if (!["kpi", "table", "chart", "alerts", "container"].includes(category)) {
        throw new Error(`Neveljavna kategorija komponente '${id}': ${String(category)}`);
      }
      const record = Object.freeze({
        id,
        category,
        titleKey: typeof titleKey === "string" && titleKey ? titleKey : id,
        supportedDataSources: Object.freeze([...supportedDataSources]),
        defaultProps: Object.freeze({ ...defaultProps }),
        allowSpan: definition.allowSpan !== false,
        syntheticOnly: definition.syntheticOnly !== false,
      });
      entries.set(id, record);
      return record;
    },
    get(id) {
      return entries.get(id) ?? null;
    },
    has(id) {
      return entries.has(id);
    },
    list() {
      return [...entries.values()];
    },
  });
}

export function createDataSourceRegistry() {
  const entries = new Map();
  return Object.freeze({
    register(definition) {
      if (!definition || typeof definition !== "object") {
        throw new Error("Definicija podatkovnega vira mora biti objekt.");
      }
      const { id, labelKey, kind, columns = [], defaultLimit = 10, maxLimit = 100 } = definition;
      if (typeof id !== "string" || !/^[a-z0-9][a-z0-9._-]{1,99}$/i.test(id)) {
        throw new Error(`Neveljaven ID podatkovnega vira: ${String(id)}`);
      }
      if (entries.has(id)) {
        throw new Error(`Podatkovni vir '${id}' je že registriran.`);
      }
      if (!["kpi", "collection", "timeseries", "alerts"].includes(kind)) {
        throw new Error(`Neveljaven tip podatkovnega vira '${id}': ${String(kind)}`);
      }
      const record = Object.freeze({
        id,
        labelKey: typeof labelKey === "string" && labelKey ? labelKey : id,
        kind,
        columns: Object.freeze(columns.map((c) => Object.freeze({ ...c }))),
        defaultLimit,
        maxLimit,
        syntheticOnly: true,
      });
      entries.set(id, record);
      return record;
    },
    get(id) {
      return entries.get(id) ?? null;
    },
    has(id) {
      return entries.has(id);
    },
    list() {
      return [...entries.values()];
    },
  });
}

export function createActionRegistry() {
  const entries = new Map();
  return Object.freeze({
    register(definition) {
      if (!definition || typeof definition !== "object") {
        throw new Error("Definicija dejanja mora biti objekt.");
      }
      const { id, labelKey, category, handler = null } = definition;
      if (typeof id !== "string" || !/^[a-z0-9][a-z0-9._-]{1,79}$/i.test(id)) {
        throw new Error(`Neveljaven ID dejanja: ${String(id)}`);
      }
      if (entries.has(id)) {
        throw new Error(`Dejanje '${id}' je že registrirano.`);
      }
      if (handler !== null && typeof handler !== "function") {
        throw new Error(`Handler za dejanje '${id}' mora biti funkcija ali null.`);
      }
      const record = Object.freeze({
        id,
        labelKey: typeof labelKey === "string" && labelKey ? labelKey : id,
        category: typeof category === "string" && category ? category : "ui",
        requiresHostAuth: Boolean(definition.requiresHostAuth),
        syntheticOnly: true,
        hasHandler: typeof handler === "function",
      });
      entries.set(id, { record, handler });
      return record;
    },
    get(id) {
      return entries.get(id)?.record ?? null;
    },
    has(id) {
      return entries.has(id);
    },
    invoke(id, context) {
      const entry = entries.get(id);
      if (!entry) {
        throw new Error(`Neznano dejanje: ${String(id)}`);
      }
      if (typeof entry.handler !== "function") {
        return { ok: false, reason: "NO_HANDLER", actionId: id };
      }
      return entry.handler(context);
    },
    list() {
      return [...entries.values()].map((entry) => entry.record);
    },
  });
}

export function isDataSourceCompatible(registries, componentId, dataSourceId) {
  const comp = registries?.components?.get(componentId);
  if (!comp) return false;
  if (!registries?.dataSources?.has(dataSourceId)) return false;
  if (!Array.isArray(comp.supportedDataSources) || comp.supportedDataSources.length === 0) return true;
  return comp.supportedDataSources.includes(dataSourceId);
}

export function getCompatibleDataSources(registries, componentId) {
  const comp = registries?.components?.get(componentId);
  if (!comp) return [];
  const all = registries?.dataSources?.list() ?? [];
  if (!Array.isArray(comp.supportedDataSources) || comp.supportedDataSources.length === 0) return all;
  return all.filter((ds) => comp.supportedDataSources.includes(ds.id));
}

export function createDefaultRegistries() {
  const components = createComponentRegistry();
  const dataSources = createDataSourceRegistry();
  const actions = createActionRegistry();

  dataSources.register({
    id: "finai.demo.kpi.summary",
    labelKey: "ds.kpiSummary",
    kind: "kpi",
    defaultLimit: 4,
    maxLimit: 12,
  });

  dataSources.register({
    id: "finai.demo.invoices",
    labelKey: "ds.invoices",
    kind: "collection",
    defaultLimit: 10,
    maxLimit: 100,
    columns: [
      { key: "number", labelKey: "col.number", type: "string" },
      { key: "partner", labelKey: "col.partner", type: "string" },
      { key: "date", labelKey: "col.date", type: "date" },
      { key: "dueDate", labelKey: "col.dueDate", type: "date" },
      { key: "amount", labelKey: "col.amount", type: "currency" },
      { key: "vat", labelKey: "col.vat", type: "currency" },
      { key: "status", labelKey: "col.status", type: "badge" },
      { key: "category", labelKey: "col.category", type: "string" },
      { key: "currency", labelKey: "col.currency", type: "string" },
    ],
  });

  dataSources.register({
    id: "finai.demo.partners",
    labelKey: "ds.partners",
    kind: "collection",
    defaultLimit: 8,
    maxLimit: 50,
    columns: [
      { key: "code", labelKey: "col.code", type: "string" },
      { key: "name", labelKey: "col.partner", type: "string" },
      { key: "city", labelKey: "col.city", type: "string" },
      { key: "taxId", labelKey: "col.taxId", type: "string" },
      { key: "status", labelKey: "col.status", type: "badge" },
      { key: "balance", labelKey: "col.amount", type: "currency" },
    ],
  });

  dataSources.register({
    id: "finai.demo.cashflow.chart",
    labelKey: "ds.cashflowChart",
    kind: "timeseries",
    defaultLimit: 6,
    maxLimit: 12,
  });

  dataSources.register({
    id: "finai.demo.alerts",
    labelKey: "ds.alerts",
    kind: "alerts",
    defaultLimit: 5,
    maxLimit: 25,
  });

  components.register({
    id: "uvd.kpi",
    category: "kpi",
    titleKey: "comp.kpi",
    supportedDataSources: ["finai.demo.kpi.summary"],
    defaultProps: {
      title: "Ključni kazalniki",
      metricIndex: 0,
      showTrend: true,
    },
  });

  components.register({
    id: "uvd.table",
    category: "table",
    titleKey: "comp.table",
    supportedDataSources: ["finai.demo.invoices", "finai.demo.partners"],
    defaultProps: {
      title: "Pregled računov (demo)",
      limit: 10,
      columns: ["number", "partner", "date", "amount", "status"],
      sortBy: "date",
      sortDir: "desc",
    },
  });

  components.register({
    id: "uvd.chart",
    category: "chart",
    titleKey: "comp.chart",
    supportedDataSources: ["finai.demo.cashflow.chart"],
    defaultProps: {
      title: "Denarni tok po mesecih (demo)",
      chartType: "bar",
      limit: 6,
    },
  });

  components.register({
    id: "uvd.alerts",
    category: "alerts",
    titleKey: "comp.alerts",
    supportedDataSources: ["finai.demo.alerts"],
    defaultProps: {
      title: "Opozorila in opomniki (demo)",
      limit: 5,
    },
  });

  actions.register({
    id: "uvd.action.refresh",
    labelKey: "action.refresh",
    category: "ui",
    requiresHostAuth: false,
    handler: () => ({ ok: true, synthetic: true, message: "Osveženi sintetični podatki." }),
  });

  actions.register({
    id: "uvd.action.exportPreview",
    labelKey: "action.exportPreview",
    category: "ui",
    requiresHostAuth: false,
    handler: () => ({ ok: true, synthetic: true, message: "Predogled izvoza pripravljen." }),
  });

  return Object.freeze({ components, dataSources, actions });
}
