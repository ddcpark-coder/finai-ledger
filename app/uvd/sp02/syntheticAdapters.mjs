// VD-SP02 first 3 isolated synthetic data adapters (invoices, partners, cashflow).
// Strictly synthetic/demo; tenant-scoped; never connects to live DB or network.

import { createMockDataAdapter } from "../core/mockDataAdapter.mjs";

function makeTenantAdapter({ id, dataSourceId, labelSl }) {
  const mock = createMockDataAdapter();
  return Object.freeze({
    id,
    dataSourceId,
    labelSl,
    syntheticOnly: true,
    fetch({ tenantId, limit = 10, sortBy = null, sortDir = "desc" }) {
      if (!tenantId || typeof tenantId !== "string") {
        throw new Error(`Adapter '${id}' zahteva veljaven tenantId.`);
      }
      const res = mock.query(dataSourceId, { limit, sortBy, sortDir });
      return {
        ...res,
        tenantId,
        adapterId: id,
        synthetic: true,
      };
    },
  });
}

export function createSyntheticAdapters() {
  return Object.freeze({
    invoices: makeTenantAdapter({
      id: "uvd.adapter.synthetic.invoices",
      dataSourceId: "finai.demo.invoices",
      labelSl: "Sintetični adapter: računi",
    }),
    partners: makeTenantAdapter({
      id: "uvd.adapter.synthetic.partners",
      dataSourceId: "finai.demo.partners",
      labelSl: "Sintetični adapter: partnerji",
    }),
    cashflow: makeTenantAdapter({
      id: "uvd.adapter.synthetic.cashflow",
      dataSourceId: "finai.demo.cashflow.chart",
      labelSl: "Sintetični adapter: denarni tok",
    }),
  });
}
