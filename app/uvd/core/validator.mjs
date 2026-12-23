// Safe declarative configuration validator for UVD V4.1.
// Zero eval, zero new Function, zero regex backtracking.
// Strictly aligned with JSON Schema Draft 2020-12 in uvd-layout.schema.json.

export const DEFAULT_POLICY = Object.freeze({
  maxDepth: 6, // Initial safety cap; configurable policy, NOT a permanent architectural limit.
  maxNodes: 200,
  maxCols: 12,
  maxRows: 12,
  maxGap: 64,
  maxPayloadBytes: 262144, // 256 KiB defensive limit against oversized configs.
  maxScanDepth: 16, // Hard iterative limit when scanning nested props/objects.
  maxVisitedObjects: 2000,
  maxKeysPerObject: 100,
  maxArrayLength: 500,
  maxTokens: 64,
  maxPropsKeys: 64,
  maxChildrenPerNode: 100,
  maxActionIds: 16,
  maxStyleClasses: 16,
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

export const ROOT_ALLOWED_KEYS = Object.freeze([
  "schemaVersion",
  "id",
  "title",
  "scope",
  "theme",
  "locale",
  "density",
  "tokens",
  "root",
]);

export const SCOPE_ALLOWED_KEYS = Object.freeze(["companyId", "moduleKey", "subviewKey"]);

export const NODE_ALLOWED_KEYS = Object.freeze([
  "id",
  "type",
  "label",
  "componentId",
  "dataSourceId",
  "actionIds",
  "geometry",
  "gridConfig",
  "direction",
  "locked",
  "lockReason",
  "style",
  "styleClasses",
  "props",
  "children",
]);

export const STYLE_ALLOWED_KEYS = Object.freeze([
  "backgroundColor",
  "textColor",
  "borderColor",
  "fontSize",
  "textAlign",
  "padding",
  "accent",
]);

export const GEOMETRY_ALLOWED_KEYS = Object.freeze([
  "x",
  "y",
  "w",
  "h",
  "minW",
  "minH",
  "maxW",
  "maxH",
]);

export const GRID_CONFIG_ALLOWED_KEYS = Object.freeze(["cols", "rows", "gap"]);

const ROOT_KEY_SET = new Set(ROOT_ALLOWED_KEYS);
const SCOPE_KEY_SET = new Set(SCOPE_ALLOWED_KEYS);
const NODE_KEY_SET = new Set(NODE_ALLOWED_KEYS);
const STYLE_KEY_SET = new Set(STYLE_ALLOWED_KEYS);
const GEOMETRY_KEY_SET = new Set(GEOMETRY_ALLOWED_KEYS);
const GRID_CONFIG_KEY_SET = new Set(GRID_CONFIG_ALLOWED_KEYS);
const SAFE_COLOR_RE = /^(#[0-9a-fA-F]{3,8}|var\(--[a-zA-Z0-9_-]{1,40}\)|transparent)$/;
const FONT_SIZES = new Set(["sm", "md", "lg", "xl"]);
const TEXT_ALIGNS = new Set(["left", "center", "right"]);
const PADDINGS = new Set(["none", "sm", "md", "lg"]);
const ACCENTS = new Set(["none", "teal", "blue", "violet", "warn", "danger", "ok"]);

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

function checkAllowedKeys(obj, allowedSet, path, errors) {
  for (const key of Object.keys(obj)) {
    if (!allowedSet.has(key)) {
      errors.push({
        code: "ADDITIONAL_PROPERTY",
        path: `${path}.${key}`,
        message: `Nepričakovan ključ '${key}' (shema ne dovoljuje additionalProperties).`,
      });
    }
  }
}

const UTF8_ENCODER = new TextEncoder();

function utf8ByteLength(str) {
  return UTF8_ENCODER.encode(str).byteLength;
}

// Single-pass iterative (stack-safe) pre-serialization inspection:
// - Measures actual UTF-8 bytes without calling JSON.stringify on untrusted input.
// - Rejects cyclic references everywhere (including inside props).
// - Rejects non-JSON values (function, symbol, bigint, NaN, Infinity, -Infinity).
// - Enforces maxScanDepth, maxVisitedObjects, maxKeysPerObject, maxArrayLength, maxPayloadBytes.
function inspectAndMeasureInput(rootValue, policy, errors) {
  const stack = [{ value: rootValue, path: "$", depth: 0, exiting: false }];
  const activePath = new WeakSet();
  const seenObjects = new WeakSet();
  let visited = 0;
  let totalBytes = 0;

  const abortWith = (code, path, message) => {
    errors.push({ code, path, message });
    return { aborted: true, payloadBytes: totalBytes };
  };

  while (stack.length > 0) {
    const frame = stack.pop();
    const { value, path, depth, exiting } = frame;

    if (exiting) {
      activePath.delete(value);
      continue;
    }

    if (value === null || value === undefined) {
      totalBytes += value === null ? 4 : 0;
      if (totalBytes > policy.maxPayloadBytes) {
        return abortWith("PAYLOAD_TOO_LARGE", path, `Konfiguracija presega največjo dovoljeno velikost (>${policy.maxPayloadBytes} UTF-8 B).`);
      }
      continue;
    }

    const t = typeof value;
    if (t === "string") {
      totalBytes += utf8ByteLength(value) + 2;
      if (totalBytes > policy.maxPayloadBytes) {
        return abortWith("PAYLOAD_TOO_LARGE", path, `Konfiguracija presega največjo dovoljeno velikost (>${policy.maxPayloadBytes} UTF-8 B).`);
      }
      continue;
    }
    if (t === "number") {
      if (!Number.isFinite(value)) {
        errors.push({ code: "INVALID_JSON_VALUE", path, message: `Neveljavna JSON številka: ${String(value)}.` });
        return { aborted: true, payloadBytes: totalBytes };
      }
      totalBytes += String(value).length;
      if (totalBytes > policy.maxPayloadBytes) {
        return abortWith("PAYLOAD_TOO_LARGE", path, `Konfiguracija presega največjo dovoljeno velikost (>${policy.maxPayloadBytes} UTF-8 B).`);
      }
      continue;
    }
    if (t === "boolean") {
      totalBytes += value ? 4 : 5;
      continue;
    }
    if (t !== "object") {
      errors.push({ code: "INVALID_JSON_VALUE", path, message: `Neveljaven JSON tip '${t}' v konfiguraciji.` });
      return { aborted: true, payloadBytes: totalBytes };
    }

    if (activePath.has(value)) {
      return abortWith("CYCLE_DETECTED", path, "Zaznana ciklična referenca v vhodni konfiguraciji.");
    }

    if (depth > policy.maxScanDepth) {
      return abortWith("INPUT_TOO_DEEP", path, `Vhodna struktura presega varnostno mejo globine pregleda (${policy.maxScanDepth}).`);
    }

    // Track visited count (even for shared non-cyclic refs, prevent exponential blowup).
    visited += 1;
    if (visited > policy.maxVisitedObjects) {
      return abortWith("INPUT_TOO_COMPLEX", path, `Vhodna konfiguracija vsebuje preveč gnezdenih objektov/tabel (>${policy.maxVisitedObjects}).`);
    }

    if (seenObjects.has(value)) {
      // Non-cyclic shared ref already measured; skip duplicate descent.
      continue;
    }
    seenObjects.add(value);
    activePath.add(value);
    stack.push({ value, path, depth, exiting: true });

    if (Array.isArray(value)) {
      if (value.length > policy.maxArrayLength) {
        return abortWith("ARRAY_TOO_LARGE", path, `Seznam presega največjo dovoljeno dolžino (${value.length} > ${policy.maxArrayLength}).`);
      }
      totalBytes += 2 + Math.max(0, value.length - 1);
      if (totalBytes > policy.maxPayloadBytes) {
        return abortWith("PAYLOAD_TOO_LARGE", path, `Konfiguracija presega največjo dovoljeno velikost (>${policy.maxPayloadBytes} UTF-8 B).`);
      }
      for (let i = value.length - 1; i >= 0; i -= 1) {
        stack.push({ value: value[i], path: `${path}[${i}]`, depth: depth + 1, exiting: false });
      }
      continue;
    }

    const keys = Object.keys(value);
    if (keys.length > policy.maxKeysPerObject) {
      return abortWith("OBJECT_TOO_MANY_KEYS", path, `Objekt presega največje dovoljeno število ključev (${keys.length} > ${policy.maxKeysPerObject}).`);
    }
    totalBytes += 2 + Math.max(0, keys.length - 1);

    for (let i = keys.length - 1; i >= 0; i -= 1) {
      const key = keys[i];
      totalBytes += utf8ByteLength(key) + 3; // quotes + colon
      if (totalBytes > policy.maxPayloadBytes) {
        return abortWith("PAYLOAD_TOO_LARGE", path, `Konfiguracija presega največjo dovoljeno velikost (>${policy.maxPayloadBytes} UTF-8 B).`);
      }
      if (FORBIDDEN_KEYS.has(key)) {
        errors.push({
          code: "FORBIDDEN_KEY",
          path: `${path}.${key}`,
          message: `Prepovedan ključ '${key}' v uporabniški konfiguraciji.`,
        });
      } else {
        stack.push({ value: value[key], path: `${path}.${key}`, depth: depth + 1, exiting: false });
      }
    }
  }

  return { aborted: false, payloadBytes: totalBytes };
}

export function rectsOverlap(a, b) {
  if (!a || !b) return false;
  return a.x < b.x + b.w && a.x + a.w > b.x && a.y < b.y + b.h && a.y + a.h > b.y;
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
      stats: { nodeCount: 0, maxDepthObserved: 0, payloadBytes: 0 },
    };
  }

  const scan = inspectAndMeasureInput(config, policy, errors);
  const payloadBytes = scan.payloadBytes;
  if (scan.aborted) {
    return {
      valid: false,
      errors,
      warnings,
      stats: { nodeCount, maxDepthObserved, payloadBytes },
    };
  }

  checkAllowedKeys(config, ROOT_KEY_SET, "$", errors);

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

  if (config.scope !== undefined) {
    if (!isPlainObject(config.scope)) {
      errors.push({ code: "INVALID_SCOPE", path: "$.scope", message: "scope mora biti objekt." });
    } else {
      checkAllowedKeys(config.scope, SCOPE_KEY_SET, "$.scope", errors);
      for (const k of SCOPE_ALLOWED_KEYS) {
        const val = config.scope[k];
        if (val !== undefined && (typeof val !== "string" || val.length < 1 || val.length > 64)) {
          errors.push({ code: "INVALID_SCOPE_FIELD", path: `$.scope.${k}`, message: `${k} mora biti niz (1–64 znakov).` });
        }
      }
    }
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

  if (config.tokens !== undefined) {
    if (!isPlainObject(config.tokens)) {
      errors.push({ code: "INVALID_TOKENS", path: "$.tokens", message: "tokens mora biti objekt." });
    } else {
      const tokenKeys = Object.keys(config.tokens);
      if (tokenKeys.length > policy.maxTokens) {
        errors.push({ code: "TOO_MANY_TOKENS", path: "$.tokens", message: `Preveč tokenov (>${policy.maxTokens}).` });
      }
      for (const key of tokenKeys) {
        const val = config.tokens[key];
        if (typeof val !== "string" || val.length > 120) {
          errors.push({ code: "INVALID_TOKEN_VALUE", path: `$.tokens.${key}`, message: "Vrednost tokena mora biti niz (<=120 znakov)." });
        }
      }
    }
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

    checkAllowedKeys(node, NODE_KEY_SET, path, errors);

    if (typeof node.id !== "string" || !ID_RE.test(node.id)) {
      errors.push({ code: "INVALID_NODE_ID", path: `${path}.id`, message: `Neveljaven ID vozlišča: ${String(node.id)}.` });
    } else if (seenIds.has(node.id)) {
      errors.push({ code: "DUPLICATE_NODE_ID", path: `${path}.id`, message: `Podvojen ID vozlišča: '${node.id}'.` });
    } else {
      seenIds.add(node.id);
    }

    if (node.label !== undefined && (typeof node.label !== "string" || node.label.length > 120)) {
      errors.push({ code: "INVALID_LABEL", path: `${path}.label`, message: "label mora biti niz (<=120 znakov)." });
    }

    if (node.direction !== undefined && node.direction !== "vertical" && node.direction !== "horizontal") {
      errors.push({ code: "INVALID_DIRECTION", path: `${path}.direction`, message: `Neveljavna smer: ${String(node.direction)}.` });
    }

    if (node.locked !== undefined && typeof node.locked !== "boolean") {
      errors.push({ code: "INVALID_LOCKED", path: `${path}.locked`, message: "locked mora biti boolean." });
    }

    if (node.lockReason !== undefined && (typeof node.lockReason !== "string" || node.lockReason.length > 200)) {
      errors.push({ code: "INVALID_LOCK_REASON", path: `${path}.lockReason`, message: "lockReason mora biti niz (<=200 znakov)." });
    }

    if (node.style !== undefined) {
      if (!isPlainObject(node.style)) {
        errors.push({ code: "INVALID_STYLE", path: `${path}.style`, message: "style mora biti objekt." });
      } else {
        checkAllowedKeys(node.style, STYLE_KEY_SET, `${path}.style`, errors);
        for (const ck of ["backgroundColor", "textColor", "borderColor"]) {
          const val = node.style[ck];
          if (val !== undefined && (typeof val !== "string" || val.length > 64 || (val !== "" && !SAFE_COLOR_RE.test(val)))) {
            errors.push({ code: "INVALID_STYLE_COLOR", path: `${path}.style.${ck}`, message: `Neveljavna varna barva za '${ck}': ${String(val)}.` });
          }
        }
        if (node.style.fontSize !== undefined && !FONT_SIZES.has(node.style.fontSize)) {
          errors.push({ code: "INVALID_FONT_SIZE", path: `${path}.style.fontSize`, message: `Neveljavna velikost pisave: ${String(node.style.fontSize)}.` });
        }
        if (node.style.textAlign !== undefined && !TEXT_ALIGNS.has(node.style.textAlign)) {
          errors.push({ code: "INVALID_TEXT_ALIGN", path: `${path}.style.textAlign`, message: `Neveljavna poravnava: ${String(node.style.textAlign)}.` });
        }
        if (node.style.padding !== undefined && !PADDINGS.has(node.style.padding)) {
          errors.push({ code: "INVALID_PADDING", path: `${path}.style.padding`, message: `Neveljaven notranji odmik: ${String(node.style.padding)}.` });
        }
        if (node.style.accent !== undefined && !ACCENTS.has(node.style.accent)) {
          errors.push({ code: "INVALID_ACCENT", path: `${path}.style.accent`, message: `Neveljaven poudarek: ${String(node.style.accent)}.` });
        }
      }
    }

    if (typeof node.type !== "string") {
      errors.push({ code: "INVALID_NODE_TYPE", path: `${path}.type`, message: "Tip vozlišča mora biti niz." });
      return;
    }

    if (node.styleClasses !== undefined) {
      if (!Array.isArray(node.styleClasses)) {
        errors.push({ code: "INVALID_STYLE_CLASSES", path: `${path}.styleClasses`, message: "styleClasses mora biti seznam." });
      } else {
        if (node.styleClasses.length > policy.maxStyleClasses) {
          errors.push({ code: "TOO_MANY_STYLE_CLASSES", path: `${path}.styleClasses`, message: `Preveč slogovnih razredov (>${policy.maxStyleClasses}).` });
        }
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

    if (node.props !== undefined) {
      if (!isPlainObject(node.props)) {
        errors.push({ code: "INVALID_PROPS", path: `${path}.props`, message: "props mora biti objekt." });
      } else if (Object.keys(node.props).length > policy.maxPropsKeys) {
        errors.push({ code: "TOO_MANY_PROPS", path: `${path}.props`, message: `Preveč lastnosti v props (>${policy.maxPropsKeys}).` });
      }
    }

    if (node.geometry !== undefined) {
      const g = node.geometry;
      if (!isPlainObject(g)) {
        errors.push({ code: "INVALID_GEOMETRY", path: `${path}.geometry`, message: "Geometrija mora biti objekt." });
      } else {
        checkAllowedKeys(g, GEOMETRY_KEY_SET, `${path}.geometry`, errors);
        const { x, y, w, h, minW, minH, maxW, maxH } = g;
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
        for (const [k, v] of [["minW", minW], ["minH", minH], ["maxW", maxW], ["maxH", maxH]]) {
          if (v !== undefined && (!Number.isInteger(v) || v < 1)) {
            errors.push({ code: "INVALID_GEOMETRY_BOUND", path: `${path}.geometry.${k}`, message: `${k} mora biti celo število >= 1.` });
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
      } else if (node.componentId && node.dataSourceId && registries.components.has(node.componentId)) {
        const compDef = registries.components.get(node.componentId);
        if (
          Array.isArray(compDef.supportedDataSources) &&
          compDef.supportedDataSources.length > 0 &&
          !compDef.supportedDataSources.includes(node.dataSourceId)
        ) {
          errors.push({
            code: "INCOMPATIBLE_DATA_SOURCE",
            path: `${path}.dataSourceId`,
            message: `Podatkovni vir '${node.dataSourceId}' ni združljiv s komponento '${node.componentId}'.`,
          });
        }
      }
      if (node.actionIds !== undefined) {
        if (!Array.isArray(node.actionIds)) {
          errors.push({ code: "INVALID_ACTION_IDS", path: `${path}.actionIds`, message: "actionIds mora biti seznam." });
        } else {
          if (node.actionIds.length > policy.maxActionIds) {
            errors.push({ code: "TOO_MANY_ACTIONS", path: `${path}.actionIds`, message: `Preveč actionIds (>${policy.maxActionIds}).` });
          }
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
        checkAllowedKeys(node.gridConfig, GRID_CONFIG_KEY_SET, `${path}.gridConfig`, errors);
        const { cols, rows, gap } = node.gridConfig;
        if (!Number.isInteger(cols) || cols < 1 || cols > policy.maxCols) {
          errors.push({ code: "INVALID_GRID_COLS", path: `${path}.gridConfig.cols`, message: `cols mora biti med 1 in ${policy.maxCols}.` });
        }
        if (!Number.isInteger(rows) || rows < 1 || rows > policy.maxRows) {
          errors.push({ code: "INVALID_GRID_ROWS", path: `${path}.gridConfig.rows`, message: `rows mora biti med 1 in ${policy.maxRows}.` });
        }
        if (gap !== undefined && (!Number.isInteger(gap) || gap < 0 || gap > policy.maxGap)) {
          errors.push({ code: "INVALID_GRID_GAP", path: `${path}.gridConfig.gap`, message: `gap mora biti celo število med 0 in ${policy.maxGap}.` });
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
        if (node.children.length > policy.maxChildrenPerNode) {
          errors.push({ code: "TOO_MANY_CHILDREN", path: `${path}.children`, message: `Preveč podrejenih elementov (>${policy.maxChildrenPerNode}).` });
        }
        // Detect overlapping sibling cells inside a grid container.
        if (nextGridConfig) {
          for (let i = 0; i < node.children.length; i += 1) {
            const a = node.children[i];
            if (!isPlainObject(a?.geometry)) continue;
            for (let j = i + 1; j < node.children.length; j += 1) {
              const b = node.children[j];
              if (!isPlainObject(b?.geometry)) continue;
              if (rectsOverlap(a.geometry, b.geometry)) {
                warnings.push({
                  code: "CELL_OVERLAP",
                  path: `${path}.children`,
                  message: `Prekrivanje celic med '${a.id}' in '${b.id}'.`,
                });
              }
            }
          }
        }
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
    stats: { nodeCount, maxDepthObserved, payloadBytes: Math.max(0, payloadBytes) },
  };
}
