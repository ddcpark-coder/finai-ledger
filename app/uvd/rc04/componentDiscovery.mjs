// UVD V4.2 RC04 — Read-only React / TypeScript / JSX component discovery & contract proposals.
// Pure static text scanning (zero eval, zero new Function, zero code execution).

import { defineComponentContract } from "./adapterSdk.mjs";

const EXPORT_FN_RE = /export\s+(?:default\s+)?function\s+([A-Z][A-Za-z0-9_]*)\s*\(([^)]*)\)/g;
const EXPORT_CONST_RE = /export\s+const\s+([A-Z][A-Za-z0-9_]*)\s*[:=]\s*(?:\([^)]*\)|[A-Za-z0-9_]+)\s*=>/g;
const SLOT_ATTR_RE = /data-uvd-slot=["']([a-zA-Z0-9._-]+)["']/g;
const SCREEN_ATTR_RE = /data-uvd-screen=["']([a-zA-Z0-9._-]+)["']/g;
const PROP_NAME_RE = /([a-zA-Z_][a-zA-Z0-9_]*)/g;

function stripComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, "").replace(/(^|[^:])\/\/.*$/gm, "$1");
}

export function analyzeReactSource(sourceText, { platform = "WEB", filePath = "Component.jsx" } = {}) {
  const raw = String(sourceText ?? "");
  const src = stripComments(raw);
  const components = [];
  const slots = new Set();
  const screens = new Set();

  for (const m of src.matchAll(SLOT_ATTR_RE)) slots.add(m[1]);
  for (const m of src.matchAll(SCREEN_ATTR_RE)) screens.add(m[1]);

  for (const m of src.matchAll(EXPORT_FN_RE)) {
    const name = m[1];
    const rawParams = m[2] ?? "";
    const props = [];
    const destructured = rawParams.match(/\{([^}]*)\}/);
    if (destructured) {
      for (const pm of destructured[1].matchAll(PROP_NAME_RE)) {
        if (!["null", "true", "false", "undefined"].includes(pm[1])) props.push(pm[1]);
      }
    }
    components.push({
      name,
      kind: "function",
      filePath,
      platform,
      props: [...new Set(props)].slice(0, 20),
    });
  }

  for (const m of src.matchAll(EXPORT_CONST_RE)) {
    const name = m[1];
    if (!components.some((c) => c.name === name)) {
      components.push({ name, kind: "arrow", filePath, platform, props: [] });
    }
  }

  const hasDynamicCode = /\b(eval|new\s+Function|dangerouslySetInnerHTML)\b/.test(src);

  return {
    readOnly: true,
    filePath,
    platform,
    components,
    slots: [...slots],
    screens: [...screens],
    securityWarnings: hasDynamicCode
      ? ["Zaznana potencialno nevarna konstrukcija (eval / new Function / dangerouslySetInnerHTML)."]
      : [],
  };
}

export function proposeContractsFromAnalysis(analysis, { lockedProps = ["visible", "enabled"] } = {}) {
  const contracts = [];
  for (const comp of analysis?.components ?? []) {
    const specs = {
      theme: { type: "enum", enumValues: ["dark", "light"] },
      density: { type: "enum", enumValues: ["compact", "comfortable"] },
      accent: { type: "enum", enumValues: ["none", "teal", "blue", "violet", "warn", "danger", "ok"] },
      padding: { type: "number", min: 0, max: 48 },
      className: { type: "string", maxLength: 120 },
    };
    contracts.push(
      defineComponentContract({
        id: `${analysis.platform.toLowerCase()}.${comp.name}`,
        platform: analysis.platform,
        controlType: "ReactComponent",
        allowedProps: Object.keys(specs),
        propSpecs: specs,
        lockedProps,
        requireStrictTyping: true,
        eventsPreserved: true,
      })
    );
  }
  for (const slot of analysis?.slots ?? []) {
    const slotSpecs = {
      visible: { type: "boolean" },
      order: { type: "number", min: 0, max: 100 },
    };
    contracts.push(
      defineComponentContract({
        id: slot,
        platform: analysis.platform,
        controlType: "Slot",
        allowedProps: Object.keys(slotSpecs),
        propSpecs: slotSpecs,
        lockedProps: [],
        requireStrictTyping: true,
        eventsPreserved: true,
      })
    );
  }
  return contracts;
}
