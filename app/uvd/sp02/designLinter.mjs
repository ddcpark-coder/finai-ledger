// VD-SP02 static Design Linter for accessibility, layout hygiene, and UX consistency.

export function lintLayoutConfig(config) {
  const findings = [];
  if (!config || !config.root) {
    return { ok: false, findings: [{ severity: "error", code: "MISSING_ROOT", path: "$", message: "Manjka korensko vozlišče." }] };
  }

  function walk(node, path, depth) {
    if (!node || typeof node !== "object") return;

    if (depth >= 5) {
      findings.push({
        severity: depth > 6 ? "error" : "warn",
        code: depth > 6 ? "DEPTH_EXCEEDS_MAX" : "DEPTH_HIGH",
        path,
        message: `Globina gnezdenja ${depth} lahko oteži preglednost na manjših zaslonih.`,
      });
    }

    if (!node.label || String(node.label).trim().length === 0) {
      findings.push({
        severity: "warn",
        code: "MISSING_LABEL",
        path,
        message: `Vozlišče '${node.id}' nima opisnega naziva (label).`,
      });
    }

    if ((node.type === "grid" || node.type === "stack") && (!Array.isArray(node.children) || node.children.length === 0)) {
      findings.push({
        severity: "info",
        code: "EMPTY_CONTAINER",
        path,
        message: `Vsebnik '${node.id}' je prazen.`,
      });
    }

    if (node.style?.backgroundColor && node.style?.textColor && node.style.backgroundColor.toLowerCase() === node.style.textColor.toLowerCase()) {
      findings.push({
        severity: "error",
        code: "ZERO_CONTRAST",
        path: `${path}.style`,
        message: `Vozlišče '${node.id}' ima enako barvo ozadja in besedila (ničelni kontrast).`,
      });
    }

    if (node.type === "widget" && node.props?.limit > 50) {
      findings.push({
        severity: "warn",
        code: "LARGE_RECORD_LIMIT",
        path: `${path}.props.limit`,
        message: `Velik limit zapisov (${node.props.limit}) lahko zmanjša odzivnost.`,
      });
    }

    if (Array.isArray(node.children)) {
      node.children.forEach((child, idx) => walk(child, `${path}.children[${idx}]`, depth + 1));
    }
  }

  walk(config.root, "$.root", 1);

  const hasErrors = findings.some((f) => f.severity === "error");
  return { ok: !hasErrors, findings };
}
