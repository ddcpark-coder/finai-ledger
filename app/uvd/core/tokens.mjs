// UVD V4.1 design token aliases mapped to existing FinAI design tokens.

export const TOKEN_ALIASES = Object.freeze({
  "color.surface": "var(--panel)",
  "color.surfaceAlt": "var(--panel2)",
  "color.background": "var(--bg)",
  "color.text": "var(--text)",
  "color.muted": "var(--muted)",
  "color.border": "var(--line)",
  "color.accent": "var(--accent)",
  "color.accentAlt": "var(--accent2)",
  "color.ok": "var(--ok)",
  "color.warn": "var(--warn)",
  "color.danger": "var(--danger)",
});

export const STYLE_CLASSES = Object.freeze([
  { id: "uvd-card", labelSl: "Kartica", labelEn: "Card" },
  { id: "uvd-elevated", labelSl: "Poudarjena površina", labelEn: "Elevated surface" },
  { id: "uvd-accent-border", labelSl: "Poudarjen rob", labelEn: "Accent border" },
  { id: "uvd-compact-pad", labelSl: "Kompaktni razmik", labelEn: "Compact padding" },
]);

export function resolveTokenAliases(customTokens = {}) {
  return { ...TOKEN_ALIASES, ...(customTokens && typeof customTokens === "object" ? customTokens : {}) };
}
