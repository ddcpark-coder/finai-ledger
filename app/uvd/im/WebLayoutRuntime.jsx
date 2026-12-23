"use client";

// UVD V4.1 RC03.1 — Recursive WEB LayoutNode Runtime for REAL FinAI screens.
// Supports: grid (cols/rows/gap/cell merge), stack, flex, split, dock, tabs, bounded absolute.
// Strictly presentation-only: renders caller-supplied REAL React slot elements without
// altering business events, validation, accounting logic, or security warnings.

import { useState } from "react";

const MAX_RUNTIME_DEPTH = 6;
const SAFE_COLOR_RE = /^(#[0-9a-f]{3,8}|rgba?\([0-9.,\s%]+\)|var\(--[a-zA-Z0-9-]+\))$/i;

function safeColor(v) {
  return typeof v === "string" && SAFE_COLOR_RE.test(v.trim()) ? v.trim() : undefined;
}

function safePx(v, min = 0, max = 96) {
  if (typeof v !== "number" || !Number.isFinite(v)) return undefined;
  return `${Math.min(max, Math.max(min, Math.round(v)))}px`;
}

function buildNodeStyle(node) {
  const s = node?.style ?? {};
  const style = {};
  if (safeColor(s.background || s.bg)) style.background = safeColor(s.background || s.bg);
  if (safeColor(s.color || s.fg)) style.color = safeColor(s.color || s.fg);
  if (safeColor(s.borderColor)) style.borderColor = safeColor(s.borderColor);
  if (s.padding !== undefined) style.padding = safePx(s.padding, 0, 48);
  if (s.margin !== undefined) style.margin = safePx(s.margin, 0, 48);
  if (s.borderRadius !== undefined) style.borderRadius = safePx(s.borderRadius, 0, 32);
  if (s.fontSize !== undefined) style.fontSize = safePx(s.fontSize, 9, 32);
  if (["left", "center", "right"].includes(s.textAlign)) style.textAlign = s.textAlign;
  if (["normal", "bold", "600", "700", "800"].includes(String(s.fontWeight))) {
    style.fontWeight = s.fontWeight;
  }
  return style;
}

function safeClassNames(node) {
  const classes = Array.isArray(node?.styleClasses)
    ? node.styleClasses.filter((c) => typeof c === "string" && /^[a-zA-Z0-9_-]+$/.test(c))
    : [];
  return classes.join(" ");
}

function TabsContainer({ node, renderNode, depth }) {
  const children = (node.children ?? []).filter((c) => c && c.visible !== false);
  const [activeIdx, setActiveIdx] = useState(0);
  if (children.length === 0) return null;
  const safeIdx = Math.min(activeIdx, children.length - 1);

  return (
    <div
      data-uvd-container="tabs"
      data-uvd-node-id={node.id}
      className={safeClassNames(node)}
      style={{ display: "grid", gap: 8, ...buildNodeStyle(node) }}
    >
      <div role="tablist" style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
        {children.map((child, idx) => (
          <button
            key={child.id || idx}
            type="button"
            role="tab"
            aria-selected={idx === safeIdx}
            onClick={() => setActiveIdx(idx)}
            className={idx === safeIdx ? "primary" : "secondary"}
            style={{ padding: "5px 10px", fontSize: 10 }}
          >
            {child.label || child.id || `Zavihek ${idx + 1}`}
          </button>
        ))}
      </div>
      <div>{renderNode(children[safeIdx], depth + 1)}</div>
    </div>
  );
}

function RuntimeNode({ node, slots, lockedSlotIds, depth }) {
  if (!node || typeof node !== "object" || depth > MAX_RUNTIME_DEPTH) return null;

  const slotKey = node.slotId || node.targetComponentId || node.props?.slotId || node.id;
  const isLocked = lockedSlotIds?.has(slotKey) || lockedSlotIds?.has(node.id);
  if (node.visible === false && !isLocked) return null;

  const style = buildNodeStyle(node);
  const className = safeClassNames(node);

  // Leaf mapped to a REAL application component slot
  if (slotKey && slots && Object.prototype.hasOwnProperty.call(slots, slotKey) && !Array.isArray(node.children)) {
    return (
      <div
        data-uvd-slot={slotKey}
        data-uvd-node-id={node.id}
        data-uvd-locked={isLocked ? "true" : undefined}
        className={className}
        style={{ minWidth: 0, ...style }}
      >
        {slots[slotKey]}
      </div>
    );
  }

  const children = (node.children ?? []).filter((c) => {
    if (!c) return false;
    const childKey = c.slotId || c.targetComponentId || c.id;
    return c.visible !== false || lockedSlotIds?.has(childKey) || lockedSlotIds?.has(c.id);
  });

  const renderChild = (child, nextDepth) => (
    <RuntimeNode
      key={child.id}
      node={child}
      slots={slots}
      lockedSlotIds={lockedSlotIds}
      depth={nextDepth}
    />
  );

  if (node.type === "tabs") {
    return <TabsContainer node={node} renderNode={(c, d) => renderChild(c, d)} depth={depth} />;
  }

  if (node.type === "stack") {
    const gap = node.gap ?? node.gridConfig?.gap ?? 10;
    return (
      <div
        data-uvd-container="stack"
        data-uvd-node-id={node.id}
        className={className}
        style={{ display: "flex", flexDirection: "column", gap, minWidth: 0, ...style }}
      >
        {children.map((c) => renderChild(c, depth + 1))}
      </div>
    );
  }

  if (node.type === "flex") {
    const cfg = node.flexConfig ?? {};
    return (
      <div
        data-uvd-container="flex"
        data-uvd-node-id={node.id}
        className={className}
        style={{
          display: "flex",
          flexDirection: cfg.direction === "column" ? "column" : "row",
          flexWrap: cfg.wrap === "nowrap" ? "nowrap" : "wrap",
          justifyContent: ["flex-start", "center", "flex-end", "space-between"].includes(cfg.justify)
            ? cfg.justify
            : "flex-start",
          alignItems: ["stretch", "flex-start", "center", "flex-end"].includes(cfg.align)
            ? cfg.align
            : "stretch",
          gap: cfg.gap ?? 10,
          minWidth: 0,
          ...style,
        }}
      >
        {children.map((c) => renderChild(c, depth + 1))}
      </div>
    );
  }

  if (node.type === "split") {
    const ratio = Math.min(80, Math.max(20, Number(node.splitRatio ?? 62)));
    const vertical = node.orientation === "vertical";
    return (
      <div
        data-uvd-container="split"
        data-uvd-node-id={node.id}
        className={`uvd-runtime-split ${className}`.trim()}
        style={{
          display: "grid",
          gridTemplateColumns: vertical ? "1fr" : `minmax(0, ${ratio}fr) minmax(0, ${100 - ratio}fr)`,
          gridTemplateRows: vertical ? `${ratio}fr ${100 - ratio}fr` : undefined,
          gap: node.gap ?? 10,
          minWidth: 0,
          ...style,
        }}
      >
        {children.slice(0, 2).map((c) => renderChild(c, depth + 1))}
      </div>
    );
  }

  if (node.type === "dock") {
    return (
      <div
        data-uvd-container="dock"
        data-uvd-node-id={node.id}
        className={className}
        style={{ display: "flex", flexDirection: "column", gap: node.gap ?? 8, minWidth: 0, ...style }}
      >
        {children.map((c) => {
          const zone = c.dockZone ?? "fill";
          return (
            <div key={c.id} data-uvd-dock-zone={zone} style={{ order: zone === "top" ? 0 : zone === "bottom" ? 2 : 1 }}>
              {renderChild(c, depth + 1)}
            </div>
          );
        })}
      </div>
    );
  }

  if (node.type === "absolute") {
    // Bounded absolute container: coordinates are clamped within [0%, 95%] inside a relative box.
    const minH = Math.min(900, Math.max(120, Number(node.height ?? 360)));
    return (
      <div
        data-uvd-container="absolute"
        data-uvd-node-id={node.id}
        className={className}
        style={{ position: "relative", minHeight: minH, overflow: "hidden", ...style }}
      >
        {children.map((c) => {
          const g = c.geometry ?? { x: 0, y: 0, w: 50, h: 40 };
          const left = `${Math.min(95, Math.max(0, Number(g.x) || 0))}%`;
          const top = `${Math.min(95, Math.max(0, Number(g.y) || 0))}%`;
          const width = `${Math.min(100, Math.max(10, Number(g.w) || 40))}%`;
          return (
            <div key={c.id} style={{ position: "absolute", left, top, width, minWidth: 0 }}>
              {renderChild(c, depth + 1)}
            </div>
          );
        })}
      </div>
    );
  }

  // Default: recursive CSS Grid container with cols, rows, gap, and cell merging (x, y, w, h)
  const gc = node.gridConfig ?? {};
  const cols = Math.min(12, Math.max(1, Number(gc.cols ?? 2)));
  const gap = Math.min(48, Math.max(0, Number(gc.gap ?? 10)));
  return (
    <div
      data-uvd-container="grid"
      data-uvd-node-id={node.id}
      className={`uvd-runtime-grid ${className}`.trim()}
      style={{
        display: "grid",
        gridTemplateColumns: `repeat(${cols}, minmax(0, 1fr))`,
        gap,
        minWidth: 0,
        ...style,
      }}
    >
      {children.map((c) => {
        const g = c.geometry ?? {};
        const colSpan = Math.min(cols, Math.max(1, Number(g.w ?? 1)));
        const rowSpan = Math.min(12, Math.max(1, Number(g.h ?? 1)));
        const placement = {
          minWidth: 0,
          gridColumn: g.x !== undefined ? `${Math.min(cols, Number(g.x) + 1)} / span ${colSpan}` : `span ${colSpan}`,
          gridRow: g.y !== undefined ? `${Math.max(1, Number(g.y) + 1)} / span ${rowSpan}` : rowSpan > 1 ? `span ${rowSpan}` : undefined,
        };
        return (
          <div key={c.id} style={placement}>
            {renderChild(c, depth + 1)}
          </div>
        );
      })}
    </div>
  );
}

export default function WebLayoutRuntime({ layout, slots, lockedSlotIds = [] }) {
  if (!layout?.root || !slots) return null;
  const lockedSet = new Set(lockedSlotIds);
  return (
    <div data-uvd-runtime-root="true">
      <style>{`
        @media(max-width:1100px){
          .uvd-runtime-grid,.uvd-runtime-split{grid-template-columns:1fr!important}
        }
      `}</style>
      <RuntimeNode node={layout.root} slots={slots} lockedSlotIds={lockedSet} depth={0} />
    </div>
  );
}
