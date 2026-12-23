// VD-SP02 safe bounded declarative conditional display rules.
// ZERO eval, ZERO new Function. Not for accounting calculations or authorization.

const MAX_RULE_DEPTH = 5;
const MAX_RULE_OPS = 64;

const FORBIDDEN_PATH_PARTS = new Set(["__proto__", "constructor", "prototype"]);

function readPath(data, path) {
  if (typeof path !== "string" || path.length === 0 || path.length > 120) return undefined;
  const parts = path.split(".");
  let cur = data;
  for (const part of parts) {
    if (FORBIDDEN_PATH_PARTS.has(part)) return undefined;
    if (cur === null || typeof cur !== "object") return undefined;
    if (!Object.prototype.hasOwnProperty.call(cur, part)) return undefined;
    cur = cur[part];
  }
  return cur;
}

export function evaluateRule(rule, context = {}, limits = {}) {
  const maxDepth = limits.maxDepth ?? MAX_RULE_DEPTH;
  const maxOps = limits.maxOps ?? MAX_RULE_OPS;
  let opCount = 0;

  function evalExpr(expr, depth) {
    if (depth > maxDepth) {
      throw new Error(`Pravilo presega dovoljeno globino (${maxDepth}).`);
    }
    if (expr === null || typeof expr === "boolean" || typeof expr === "number" || typeof expr === "string") {
      return expr;
    }
    if (Array.isArray(expr)) {
      return expr.map((item) => evalExpr(item, depth + 1));
    }
    if (typeof expr !== "object") {
      throw new Error(`Nepodprta vrednost v pravilu: ${typeof expr}.`);
    }

    const keys = Object.keys(expr);
    if (keys.length !== 1) {
      throw new Error("Vsako pravilo mora imeti natanko en operator.");
    }
    const op = keys[0];
    const rawArg = expr[op];
    opCount += 1;
    if (opCount > maxOps) {
      throw new Error(`Pravilo presega največje število operacij (${maxOps}).`);
    }

    if (op === "var") {
      if (typeof rawArg === "string") return readPath(context, rawArg);
      if (Array.isArray(rawArg) && typeof rawArg[0] === "string") {
        const val = readPath(context, rawArg[0]);
        return val === undefined ? rawArg[1] : val;
      }
      throw new Error("Neveljaven operator 'var'.");
    }

    if (op === "not") {
      return !evalExpr(rawArg, depth + 1);
    }

    if (!Array.isArray(rawArg)) {
      throw new Error(`Operator '${op}' pričakuje seznam argumentov.`);
    }

    switch (op) {
      case "and":
        return rawArg.every((item) => Boolean(evalExpr(item, depth + 1)));
      case "or":
        return rawArg.some((item) => Boolean(evalExpr(item, depth + 1)));
      case "eq": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return a === b;
      }
      case "neq": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return a !== b;
      }
      case "gt": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return Number(a) > Number(b);
      }
      case "gte": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return Number(a) >= Number(b);
      }
      case "lt": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return Number(a) < Number(b);
      }
      case "lte": {
        const [a, b] = rawArg.map((i) => evalExpr(i, depth + 1));
        return Number(a) <= Number(b);
      }
      case "in": {
        const [needle, haystack] = rawArg.map((i) => evalExpr(i, depth + 1));
        return Array.isArray(haystack) && haystack.includes(needle);
      }
      case "contains": {
        const [str, sub] = rawArg.map((i) => evalExpr(i, depth + 1));
        return String(str ?? "").toLowerCase().includes(String(sub ?? "").toLowerCase());
      }
      default:
        throw new Error(`Nepodprt operator v pravilu: '${op}'.`);
    }
  }

  return Boolean(evalExpr(rule, 0));
}
