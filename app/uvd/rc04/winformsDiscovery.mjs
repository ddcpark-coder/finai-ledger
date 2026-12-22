// UVD V4.2 RC04 — Read-only static WinForms / C# control discovery & contract proposals.
// Pure text scanning (zero code execution, zero reflection, zero unauthorized access).
// Complements the existing .NET Roslyn AST analyzer PoC for offline/browser preview.

import { defineComponentContract } from "./adapterSdk.mjs";

export const ALLOWED_WINFORMS_CONTROL_TYPES = Object.freeze([
  "TableLayoutPanel",
  "FlowLayoutPanel",
  "Panel",
  "SplitContainer",
  "TabControl",
  "MenuStrip",
  "ToolStrip",
  "DataGridView",
  "Label",
  "Button",
  "TextBox",
  "ComboBox",
  "CheckBox",
]);

const CONTROL_DECL_RE = new RegExp(
  `\\b(${ALLOWED_WINFORMS_CONTROL_TYPES.join("|")})\\s+([A-Za-z_][A-Za-z0-9_]*)\\s*(?:=|;)`,
  "g"
);
const SECURITY_NAME_RE = /(secure|crypto|password|auth|token|permission|key|sign|lock)/i;
const UNSAFE_CODE_RE = /\b(Process\.Start|Assembly\.Load|Activator\.CreateInstance|Eval|SqlCommand)\b/;

export function analyzeWinFormsSource(sourceText, { filePath = "Form.cs", screenPrefix = "win.discovered" } = {}) {
  const src = String(sourceText ?? "");
  const controls = [];
  const seen = new Set();

  for (const m of src.matchAll(CONTROL_DECL_RE)) {
    const controlType = m[1];
    const name = m[2];
    const key = `${controlType}:${name}`;
    if (seen.has(key)) continue;
    seen.add(key);
    controls.push({
      id: `${screenPrefix}.${name}`,
      name,
      controlType,
      platform: "Windows",
      filePath,
      securitySensitive: SECURITY_NAME_RE.test(name),
    });
  }

  return Object.freeze({
    readOnly: true,
    platform: "Windows",
    filePath,
    controls: Object.freeze(controls.map((c) => Object.freeze(c))),
    securityWarnings: UNSAFE_CODE_RE.test(src)
      ? Object.freeze(["Zaznana potencialno nevarna C# konstrukcija (dinamično nalaganje, proces ali surovi SQL)."])
      : Object.freeze([]),
  });
}

export function proposeWinFormsContracts(analysis) {
  return Object.freeze(
    (analysis?.controls ?? []).map((ctrl) =>
      defineComponentContract({
        id: ctrl.id,
        platform: "Windows",
        controlType: ctrl.controlType,
        allowedProps:
          ctrl.controlType === "TextBox" || ctrl.controlType === "CheckBox"
            ? ["visible", "enabled", "backColor", "foreColor", "fontSize", "padding", "margin", "width", "height", "tabOrder"]
            : ["visible", "enabled", "backColor", "foreColor", "fontSize", "fontStyle", "padding", "margin", "dock", "width", "height", "tabOrder"],
        lockedProps: ctrl.securitySensitive ? ["visible", "enabled"] : [],
        eventsPreserved: true,
      })
    )
  );
}
