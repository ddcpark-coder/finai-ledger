// Safe declarative configuration validator for UVD V4.1.
// Zero eval, zero new Function, zero regex backtracking.
// Mirrors the JSON Schema Draft 2020-12 contract in uvd-layout.schema.json.

export const DEFAULT_POLICY = Object.freeze({
  maxDepth: 6, // Initial safety cap; configurable policy, NOT a permanent architectural limit.
  maxNodes: 200,
  maxCols: 12,
  maxRows: 12,
  supportedContainerTypesInSp01: Object.freeze(["grid", "stack"]),
  knownContainerTypes: Object.freeze([
    "grid",
    "stack",
    "flex",
    "split",
    "dock",
    "tabs",
    "bounded-absolute",
  ]),
});

const FORBIDDEN_KEYS = new Set([
  "__proto__",
  "constructor",
  "prototype",
  "permissions",
  "roles",
  "isAdmin",
  "bypassAuth",
  "sql",
  "rawSql",
  "script",
  "code",
  "eval",
  "html",
  "dangerouslySetInnerHTML",
]);

const ID_RE = /^[a-zA-Z0-9][a-zA-Z0-9._:-]{0,79}$/;
const STYLE_CLASS_RE = /^[a-zA-Z0-9_-]{1,64}$/;

function isPlainObject(value) {
  return value !== null && typeof value === "object" && !Array.isArray(value);
}

function scanForbiddenKeys(value, path, errors, seenObjects) {
  if (value === null || typeof value !== "object") return;
  if (seenObjects.has(value)) return;
  seenObjects.add(value);
  if (Array.isArray(value)) {
    value.forEach((item, idx) => scanForbiddenKeys(item, `${path}[${idx}]`, errors, seenObjects));
    return;
  }
  for (const key of Object.keys(value)) {
    if (FORBIDDEN_KEYS.has(key)) {
      errors.push({
        code: "FORBIDDEN_KEY",
        path: `${path}.${key}`,
        message: `Prepovedan ključ '${key}' v uporabniški konfiguraciji.`,
      });
    } else {
      scanForbiddenKeys(value[key], `${path}.${key}`, errors, seenObjects);
    }
  }
}

export function validateLayoutConfig(config, registries, policyOverrides = {}) {
  const policy = { ...DEFAULT_POLICY, ...policyOverrides };
  const errors = [];
  const warnings = [];
  const seenIds = new Set();
  const activeAncestors = new Set();
  let nodeCount = 0;
  let maxDepthObserved = 0;

  if (!isPlainObject(config)) {
    return {
      valid: false,
      errors: [{ code: "INVALID_ROOT", path: "$", message: "Konfiguracija mora biti JSON objekt." }],
      warnings,
      stats: { nodeCount: 0, maxDepthObserved: 0 },
    };
  }

  scanForbiddenKeys(config, "$", errors, new WeakSet());

  if (config.schemaVersion !== "4.1.0") {
    errors.push({
      code: "INVALID_SCHEMA_VERSION",
      path: "$.schemaVersion",
      message: `Nepodprta različica sheme: ${String(config.schemaVersion)} (pričakovano 4.1.0).`,
    });
  }

  if (typeof config.id !== "string" || !ID_RE.test(config.id)) {
    errors.push({ code: "INVALID_CONFIG_ID", path: "$.id", message: "Neveljaven ID konfiguracije." });
  }

  if (typeof config.title !== "string" || config.title.trim().length === 0 || config.title.length > 160) {
    errors.push({ code: "INVALID_TITLE", path: "$.title", message: "Naslov mora biti neprazen niz (največ 160 znakov)." });
  }

  if (config.theme !== "dark" && config.theme !== "light") {
    errors.push({ code: "INVALID_THEME", path: "$.theme", message: `Neveljavna tema: ${String(config.theme)}.` });
  }

  if (config.locale !== "sl" && config.locale !== "en") {
    errors.push({ code: "INVALID_LOCALE", path: "$.locale", message: `Neveljavna lokalizacija: ${String(config.locale)}.` });
  }

  if (config.density !== undefined && config.density !== "comfortable" && config.density !== "compact") {
    errors.push({ code: "INVALID_DENSITY", path: "$.density", message: `Neveljavna gostota: ${String(config.density)}.` });
  }

  function visitNode(node, path, depth, parentGridConfig) {
    if (!isPlainObject(node)) {
      errors.push({ code: "INVALID_NODE", path, message: "Vozlišče postavitve mora biti objekt." });
      return;
    }

    if (activeAncestors.has(node)) {
      errors.push({ code: "CYCLE_DETECTED", path, message: "Zaznan cikel v drevesu postavitve." });
      return;
    }

    nodeCount += 1;
    if (nodeCount > policy.maxNodes) {
      errors.push({
        code: "MAX_NODES_EXCEEDED",
        path,
        message: `Preseženo dovoljeno število vozlišč (${policy.maxNodes}).`,
      });
      return;
    }

    if (depth > maxDepthObserved) maxDepthObserved = depth;
    if (depth > policy.maxDepth) {
      errors.push({
        code: "MAX_DEPTH_EXCEEDED",
        path,
        message: `Presežena začetna meja gnezdenja (${depth} > ${policy.maxDepth}).`,
      });
      return;
    }

    if (typeof node.id !== "string" || !ID_RE.test(node.id)) {
      errors.push({ code: "INVALID_NODE_ID", path: `${path}.id`, message: `Neveljaven ID vozlišča: ${String(node.id)}.` });
    } else if (seenIds.has(node.id)) {
      errors.push({ code: "DUPLICATE_NODE_ID", path: `${path}.id`, message: `Podvojen ID vozlišča: '${node.id}'.` });
    } else {
      seenIds.add(node.id);
    }

    if (typeof node.type !== "string") {
      errors.push({ code: "INVALID_NODE_TYPE", path: `${path}.type`, message: "Tip vozlišča mora biti niz." });
      return;
    }

    if (node.styleClasses !== undefined) {
      if (!Array.isArray(node.styleClasses)) {
        errors.push({ code: "INVALID_STYLE_CLASSES", path: `${path}.styleClasses`, message: "styleClasses mora biti seznam." });
      } else {
        node.styleClasses.forEach((cls, idx) => {
          if (typeof cls !== "string" || !STYLE_CLASS_RE.test(cls)) {
            errors.push({
              code: "INVALID_STYLE_CLASS",
              path: `${path}.styleClasses[${idx}]`,
              message: `Neveljaven slogovni razred: ${String(cls)}.`,
            });
          }
        });
      }
    }

    if (node.geometry !== undefined) {
      const g = node.geometry;
      if (!isPlainObject(g)) {
        errors.push({ code: "INVALID_GEOMETRY", path: `${path}.geometry`, message: "Geometrija mora biti objekt." });
      } else {
        const { x, y, w, h } = g;
        if (!Number.isInteger(x) || !Number.isInteger(y) || !Number.isInteger(w) || !Number.isInteger(h)) {
          errors.push({ code: "INVALID_GEOMETRY_TYPE", path: `${path}.geometry`, message: "Koordinate x, y, w, h morajo biti cela števila." });
        } else {
          if (x < 0 || y < 0) {
            errors.push({ code: "NEGATIVE_COORDINATE", path: `${path}.geometry`, message: "Koordinati x in y ne smeta biti negativni." });
          }
          if (w < 1 || h < 1) {
            errors.push({ code: "INVALID_DIMENSION", path: `${path}.geometry`, message: "Dimenziji w in h morata biti vsaj 1." });
          }
          if (parentGridConfig) {
            if (x + w > parentGridConfig.cols) {
              errors.push({
                code: "GEOMETRY_OUT_OF_BOUNDS",
                path: `${path}.geometry`,
                message: `Element presega širino mreže (x=${x} + w=${w} > cols=${parentGridConfig.cols}).`,
              });
            }
            if (y + h > parentGridConfig.rows) {
              errors.push({
                code: "GEOMETRY_OUT_OF_BOUNDS",
                path: `${path}.geometry`,
                message: `Element presega višino mreže (y=${y} + h=${h} > rows=${parentGridConfig.rows}).`,
              });
            }
          }
        }
      }
    }

    if (node.type === "widget") {
      if (!node.componentId || !registries.components.has(node.componentId)) {
        errors.push({
          code: "UNKNOWN_COMPONENT",
          path: `${path}.componentId`,
          message: `Neznana komponenta: '${String(node.componentId)}'.`,
        });
      }
      if (node.dataSourceId !== undefined && !registries.dataSources.has(node.dataSourceId)) {
        errors.push({
          code: "UNKNOWN_DATA_SOURCE",
          path: `${path}.dataSourceId`,
          message: `Neznan podatkovni vir: '${String(node.dataSourceId)}'.`,
        });
      }
      if (node.actionIds !== undefined) {
        if (!Array.isArray(node.actionIds)) {
          errors.push({ code: "INVALID_ACTION_IDS", path: `${path}.actionIds`, message: "actionIds mora biti seznam." });
        } else {
          node.actionIds.forEach((aid, idx) => {
            if (!registries.actions.has(aid)) {
              errors.push({
                code: "UNKNOWN_ACTION",
                path: `${path}.actionIds[${idx}]`,
                message: `Neznano dejanje: '${String(aid)}'.`,
              });
            }
          });
        }
      }
      const ds = node.dataSourceId ? registries.dataSources.get(node.dataSourceId) : null;
      if (ds && isPlainObject(node.props) && node.props.limit !== undefined) {
        const limit = Number(node.props.limit);
        if (!Number.isInteger(limit) || limit < 1 || limit > ds.maxLimit) {
          errors.push({
            code: "INVALID_RECORD_LIMIT",
            path: `${path}.props.limit`,
            message: `Limit zapisov mora biti celo število med 1 in ${ds.maxLimit}.`,
          });
        }
      }
      return;
    }

    if (!policy.knownContainerTypes.includes(node.type)) {
      errors.push({
        code: "UNKNOWN_NODE_TYPE",
        path: `${path}.type`,
        message: `Neznan tip vsebnika: '${node.type}'.`,
      });
      return;
    }

    if (!policy.supportedContainerTypesInSp01.includes(node.type)) {
      errors.push({
        code: "UNSUPPORTED_CONTAINER_IN_SP01",
        path: `${path}.type`,
        message: `Tip vsebnika '${node.type}' je rezerviran za poznejši paket (VD-SP03) in v VD-SP01 ni podprt.`,
      });
    }

    let nextGridConfig = null;
    if (node.type === "grid") {
      if (!isPlainObject(node.gridConfig)) {
        errors.push({ code: "MISSING_GRID_CONFIG", path: `${path}.gridConfig`, message: "Mreža zahteva gridConfig (cols, rows)." });
      } else {
        const { cols, rows } = node.gridConfig;
        if (!Number.isInteger(cols) || cols < 1 || cols > policy.maxCols) {
          errors.push({ code: "INVALID_GRID_COLS", path: `${path}.gridConfig.cols`, message: `cols mora biti med 1 in ${policy.maxCols}.` });
        }
        if (!Number.isInteger(rows) || rows < 1 || rows > policy.maxRows) {
          errors.push({ code: "INVALID_GRID_ROWS", path: `${path}.gridConfig.rows`, message: `rows mora biti med 1 in ${policy.maxRows}.` });
        }
        if (Number.isInteger(cols) && Number.isInteger(rows) && cols >= 1 && rows >= 1) {
          nextGridConfig = { cols, rows };
        }
      }
    }

    if (node.children !== undefined) {
      if (!Array.isArray(node.children)) {
        errors.push({ code: "INVALID_CHILDREN", path: `${path}.children`, message: "children mora biti seznam." });
      } else {
        activeAncestors.add(node);
        node.children.forEach((child, idx) => visitNode(child, `${path}.children[${idx}]`, depth + 1, nextGridConfig));
        activeAncestors.delete(node);
      }
    }
  }

  if (!config.root) {
    errors.push({ code: "MISSING_ROOT", path: "$.root", message: "Manjka korensko vozlišče 'root'." });
  } else {
    visitNode(config.root, "$.root", 1, null);
  }

  return {
    valid: errors.length === 0,
    errors,
    warnings,
    stats: { nodeCount, maxDepthObserved },
  };
}
