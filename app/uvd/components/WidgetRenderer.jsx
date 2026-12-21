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
    const availableCols = ds?.columns?.map((c) => c.key) ?? [];
    const defaultCols = availableCols.length > 0 ? availableCols.slice(0, 5) : ["number", "partner", "date", "amount", "status"];
    const sortBy = availableCols.includes(props.sortBy) ? props.sortBy : defaultCols[0];
    const sortDir = props.sortDir ?? "desc";
    const columns =
      Array.isArray(props.columns) && props.columns.some((c) => availableCols.includes(c))
        ? props.columns.filter((c) => availableCols.includes(c))
        : defaultCols;
    const res = adapter.query(node.dataSourceId, { limit, sortBy, sortDir });

    return (
      <div className="uvd-table-wrap">
        <div className="uvd-subtitle" style={{ marginBottom: 6 }}>
          {res.items.length} / {res.total} · {ds ? t(locale, ds.labelKey) : node.dataSourceId} · {sortBy} ({sortDir})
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
                    {colKey === "amount" || colKey === "vat" || colKey === "balance"
                      ? formatEur(row[colKey])
                      : String(row[colKey] ?? "")}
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
    const chartType = props.chartType === "line" ? "line" : "bar";
    const maxVal = Math.max(1, ...res.items.flatMap((d) => [d.inflow, d.outflow]));
    const width = 320;
    const height = 140;
    const padBottom = 22;
    const plotH = height - padBottom - 12;
    const slotW = width / Math.max(1, res.items.length);

    const inPoints = res.items
      .map((d, idx) => `${idx * slotW + slotW / 2},${height - padBottom - (d.inflow / maxVal) * plotH}`)
      .join(" ");
    const outPoints = res.items
      .map((d, idx) => `${idx * slotW + slotW / 2},${height - padBottom - (d.outflow / maxVal) * plotH}`)
      .join(" ");

    return (
      <div>
        <svg
          viewBox={`0 0 ${width} ${height}`}
          className="uvd-chart-svg"
          data-uvd-chart-type={chartType}
          role="img"
          aria-label={node.label || "Chart"}
        >
          {chartType === "line" ? (
            <>
              <polyline fill="none" stroke="var(--accent)" strokeWidth="2.5" points={inPoints} />
              <polyline fill="none" stroke="var(--accent2)" strokeWidth="2.5" points={outPoints} />
              {res.items.map((d, idx) => {
                const cx = idx * slotW + slotW / 2;
                const inY = height - padBottom - (d.inflow / maxVal) * plotH;
                const outY = height - padBottom - (d.outflow / maxVal) * plotH;
                return (
                  <g key={d.month}>
                    <circle cx={cx} cy={inY} r="3.5" fill="var(--accent)" />
                    <circle cx={cx} cy={outY} r="3.5" fill="var(--accent2)" />
                    <text x={cx} y={height - 6} textAnchor="middle" fontSize="10" fill="var(--muted)">
                      {d.month}
                    </text>
                  </g>
                );
              })}
            </>
          ) : (
            res.items.map((d, idx) => {
              const x = idx * slotW + 8;
              const barW = Math.max(6, (slotW - 20) / 2);
              const inH = (d.inflow / maxVal) * plotH;
              const outH = (d.outflow / maxVal) * plotH;
              return (
                <g key={d.month}>
                  <rect x={x} y={height - padBottom - inH} width={barW} height={inH} fill="var(--accent)" rx="2" />
                  <rect x={x + barW + 3} y={height - padBottom - outH} width={barW} height={outH} fill="var(--accent2)" rx="2" />
                  <text x={x + barW} y={height - 6} textAnchor="middle" fontSize="10" fill="var(--muted)">
                    {d.month}
                  </text>
                </g>
              );
            })
          )}
        </svg>
        <div className="uvd-subtitle">
          {chartType.toUpperCase()} · ● {locale === "en" ? "Inflow (demo)" : "Prilivi (demo)"} · ● {locale === "en" ? "Outflow (demo)" : "Odlivi (demo)"}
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
