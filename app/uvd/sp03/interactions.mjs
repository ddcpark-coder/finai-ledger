// VD-SP03 registered Trigger -> Condition -> Action interaction engine
// and safe Web Component Discovery Engine (explicit approval, no arbitrary reflection writes).

import { evaluateRule } from "../sp02/rules.mjs";
import { assertVerifiedHostContext } from "../sp02/profiles.mjs";

export function createInteractionRegistry() {
  const interactions = new Map();

  return Object.freeze({
    register({ id, trigger, condition = null, actionId, requiredPermission = null }) {
      if (!id || !trigger || !actionId) {
        throw new Error("Interakcija zahteva id, trigger in actionId.");
      }
      if (interactions.has(id)) {
        throw new Error(`Interakcija '${id}' je že registrirana.`);
      }
      const record = Object.freeze({
        id,
        trigger,
        condition,
        actionId,
        requiredPermission,
      });
      interactions.set(id, record);
      return record;
    },

    list() {
      return [...interactions.values()];
    },

    execute(trigger, eventContext, actionRegistry, hostContext) {
      assertVerifiedHostContext(hostContext);
      const results = [];
      for (const rule of interactions.values()) {
        if (rule.trigger !== trigger) continue;

        if (rule.requiredPermission) {
          const perms = new Set(Array.isArray(hostContext.permissions) ? hostContext.permissions : []);
          if (!perms.has(rule.requiredPermission)) {
            results.push({ id: rule.id, executed: false, reason: "PERMISSION_DENIED" });
            continue;
          }
        }

        if (rule.condition) {
          const matched = evaluateRule(rule.condition, eventContext);
          if (!matched) {
            results.push({ id: rule.id, executed: false, reason: "CONDITION_FALSE" });
            continue;
          }
        }

        if (!actionRegistry.has(rule.actionId)) {
          results.push({ id: rule.id, executed: false, reason: "UNKNOWN_ACTION" });
          continue;
        }

        const outcome = actionRegistry.invoke(rule.actionId, {
          trigger,
          eventContext,
          tenantId: hostContext.tenantId,
        });
        results.push({ id: rule.id, executed: true, actionId: rule.actionId, outcome });
      }
      return results;
    },
  });
}

// Discovery Engine: reads declarative manifests and outputs contract proposals.
// NEVER mutates runtime registries automatically — explicit approval required.
export function discoverWebComponents(manifests = []) {
  const proposals = [];
  const rejected = [];

  for (const manifest of Array.isArray(manifests) ? manifests : []) {
    if (!manifest || typeof manifest !== "object") {
      rejected.push({ reason: "INVALID_MANIFEST" });
      continue;
    }
    const rawId = typeof manifest.id === "string" ? manifest.id.trim() : "";
    const category = typeof manifest.category === "string" ? manifest.category : "container";
    if (!/^[a-z0-9][a-z0-9._-]{1,79}$/i.test(rawId)) {
      rejected.push({ id: rawId || null, reason: "INVALID_COMPONENT_ID" });
      continue;
    }
    if (!["kpi", "table", "chart", "alerts", "container"].includes(category)) {
      rejected.push({ id: rawId, reason: "INVALID_CATEGORY" });
      continue;
    }
    if (manifest.executableCode || manifest.script || manifest.rawSql) {
      rejected.push({ id: rawId, reason: "FORBIDDEN_EXECUTABLE_FIELD" });
      continue;
    }
    proposals.push({
      id: rawId,
      category,
      title: String(manifest.title || rawId).slice(0, 80),
      supportedDataSources: Array.isArray(manifest.supportedDataSources)
        ? manifest.supportedDataSources.filter((s) => typeof s === "string").slice(0, 8)
        : [],
      status: "pending_approval",
      syntheticOnly: true,
    });
  }

  return { proposals, rejected };
}
