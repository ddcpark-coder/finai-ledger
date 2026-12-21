"use client";

import { t } from "../core/i18n.mjs";

function formatEur(value) {
  return `${Number(value).toLocaleString("sl-SI", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €`;
}

export default function WidgetRenderer({ node, adapter, registries, locale, onSort }) {
  const props = node.props ?? {};
  const ds = node.dataSourceId ? registries.dataSources.get(node.dataSourceId) : null;

  if (node.componentId === "uvd.kpi") {
    const res = adapter.query(node.dataSourceId, { limit: 4 });
    const item = res.items[props.metricIndex ?? 0] ?? res.items[0];
    return (
      <div>
        <div className="uvd-kpi-value">{item?.value ?? "—"}</div>
        {props.showTrend !== false && item && (
          <div className="uvd-kpi-delta">
            {locale === "en" ? item.labelEn : item.labelSl} · {item.delta}
          </div>
        )}
      </div>
    );
  }

  if (node.componentId === "uvd.table") {
    const limit = Number(props.limit ?? ds?.defaultLimit ?? 10);
    const sortBy = props.sortBy ?? "date";
    const sortDir = props.sortDir ?? "desc";
    const columns = Array.isArray(props.columns) && props.columns.length > 0
      ? props.columns
      : ["number", "partner", "date", "amount", "status"];
    const res = adapter.query(node.dataSourceId, { limit, sortBy, sortDir });

    return (
      <div className="uvd-table-wrap">
        <div className="uvd-subtitle" style={{ marginBottom: 6 }}>
          {res.items.length} / {res.total} · {t(locale, "toolbar.layout")}: {sortBy} ({sortDir})
        </div>
        <table className="uvd-table">
          <thead>
            <tr>
              {columns.map((colKey) => (
                <th
                  key={colKey}
                  onClick={(e) => {
                    e.stopPropagation();
                    onSort?.(node.id, colKey);
                  }}
                >
                  {t(locale, `col.${colKey}`)} {sortBy === colKey ? (sortDir === "asc" ? "↑" : "↓") : ""}
                </th>
              ))}
            </tr>
          </thead>
          <tbody>
            {res.items.map((row) => (
              <tr key={row.id}>
                {columns.map((colKey) => (
                  <td key={colKey}>
                    {colKey === "amount" || colKey === "vat" ? formatEur(row[colKey]) : String(row[colKey] ?? "")}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    );
  }

  if (node.componentId === "uvd.chart") {
    const res = adapter.query(node.dataSourceId, { limit: props.limit ?? 6 });
    const maxVal = Math.max(1, ...res.items.flatMap((d) => [d.inflow, d.outflow]));
    const width = 320;
    const height = 140;
    const padBottom = 22;
    const slotW = width / Math.max(1, res.items.length);

    return (
      <div>
        <svg viewBox={`0 0 ${width} ${height}`} className="uvd-chart-svg" role="img" aria-label={node.label || "Chart"}>
          {res.items.map((d, idx) => {
            const x = idx * slotW + 8;
            const barW = Math.max(6, (slotW - 20) / 2);
            const inH = ((d.inflow / maxVal) * (height - padBottom - 10));
            const outH = ((d.outflow / maxVal) * (height - padBottom - 10));
            return (
              <g key={d.month}>
                <rect x={x} y={height - padBottom - inH} width={barW} height={inH} fill="var(--accent)" rx="2" />
                <rect x={x + barW + 3} y={height - padBottom - outH} width={barW} height={outH} fill="var(--accent2)" rx="2" />
                <text x={x + barW} y={height - 6} textAnchor="middle" fontSize="10" fill="var(--muted)">
                  {d.month}
                </text>
              </g>
            );
          })}
        </svg>
        <div className="uvd-subtitle">
          ● {locale === "en" ? "Inflow (demo)" : "Prilivi (demo)"} · ● {locale === "en" ? "Outflow (demo)" : "Odlivi (demo)"}
        </div>
      </div>
    );
  }

  if (node.componentId === "uvd.alerts") {
    const res = adapter.query(node.dataSourceId, { limit: props.limit ?? 5 });
    return (
      <ul className="uvd-alerts-list">
        {res.items.map((item) => (
          <li key={item.id} className={`uvd-alert-item ${item.severity}`}>
            {locale === "en" ? item.textEn : item.textSl}
          </li>
        ))}
      </ul>
    );
  }

  return <div className="uvd-subtitle">Nepodprta komponenta: {node.componentId}</div>;
}
