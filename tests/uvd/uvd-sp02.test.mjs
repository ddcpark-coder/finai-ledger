import test from "node:test";
import assert from "node:assert/strict";

import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace, findNodeById, updateGridDimensions } from "../../app/uvd/core/defaults.mjs";
import { createTrustedLockRegistry, createVerifiedHostContext, resolveProfileHierarchy } from "../../app/uvd/sp02/profiles.mjs";
import { evaluateRule } from "../../app/uvd/sp02/rules.mjs";
import { exportLayoutJson, importLayoutJson } from "../../app/uvd/sp02/importExport.mjs";
import { createVersionStore, diffConfigs } from "../../app/uvd/sp02/versioning.mjs";
import { createAuditLog } from "../../app/uvd/sp02/auditLog.mjs";
import { lintLayoutConfig } from "../../app/uvd/sp02/designLinter.mjs";
import { createSyntheticAdapters } from "../../app/uvd/sp02/syntheticAdapters.mjs";

function makeMemoryStorage() {
  const map = new Map();
  return {
    getItem: (k) => (map.has(k) ? map.get(k) : null),
    setItem: (k, v) => map.set(k, String(v)),
    removeItem: (k) => map.delete(k),
  };
}

const VERIFIED_ADMIN = createVerifiedHostContext({
  tenantId: "company-10",
  userId: "user-42",
  role: "accountant",
  permissions: ["uvd.read", "uvd.customize", "uvd.publish", "uvd.rollback", "uvd.audit.read"],
});

test("hardened profiles: verified identity, unforgeable brand, deny-by-default, layer-ranked locks, merged validation", () => {
  const systemConfig = createDefaultWorkspace();
  const trustedLocks = createTrustedLockRegistry([
    { nodeId: "widget-alerts", lockedProperties: ["label", "style"], reason: "Obvezno sistemsko opozorilo", sourceLayer: "system" },
  ]);

  // Forged plain object claiming verified:true MUST fail closed!
  assert.throws(() =>
    resolveProfileHierarchy({
      systemConfig,
      hostContext: { tenantId: "company-10", userId: "user-42", role: "accountant", verified: true, permissions: ["uvd.customize"] },
    })
  );

  // Unverified context must fail closed
  assert.throws(() =>
    resolveProfileHierarchy({
      systemConfig,
      hostContext: { tenantId: "company-10", userId: "user-42", role: "accountant", verified: false },
    })
  );

  // Empty permissions = DENY by default
  const emptyPerms = resolveProfileHierarchy({
    systemConfig,
    userProfile: { tenantId: "company-10", userId: "user-42", locale: "en" },
    hostContext: createVerifiedHostContext({ tenantId: "company-10", userId: "user-42", role: "accountant", permissions: [] }),
  });
  assert.ok(emptyPerms.violations.some((v) => v.code === "PERMISSION_DENIED"));
  assert.equal(emptyPerms.config.locale, "sl");

  // System lock blocks BOTH tenant AND user overrides
  const res = resolveProfileHierarchy({
    systemConfig,
    tenantProfile: {
      tenantId: "company-10",
      theme: "light",
      overrides: [{ nodeId: "widget-alerts", set: { label: "Tenant Override Attempt" } }],
    },
    roleProfile: {
      tenantId: "company-10",
      role: "accountant",
      density: "compact",
      overrides: [{ nodeId: "widget-invoices", set: { props: { limit: 25 } } }],
    },
    userProfile: {
      tenantId: "company-10",
      userId: "user-42",
      locale: "en",
      overrides: [
        { nodeId: "widget-alerts", set: { label: "User Override Attempt" } },
        { nodeId: "widget-kpi-1", set: { label: "My Revenue" } },
      ],
    },
    trustedLocks,
    hostContext: VERIFIED_ADMIN,
  });

  assert.equal(res.valid, true);
  assert.deepEqual(res.appliedLayers, ["system", "tenant", "role", "user"]);
  assert.equal(res.config.theme, "light");
  assert.equal(res.config.density, "compact");
  assert.equal(res.config.locale, "en");
  assert.equal(findNodeById(res.config.root, "widget-invoices").props.limit, 25);
  assert.equal(findNodeById(res.config.root, "widget-kpi-1").label, "My Revenue");
  assert.equal(findNodeById(res.config.root, "widget-alerts").label, "Opozorila");
  assert.equal(res.violations.filter((v) => v.code === "TRUSTED_LOCK_VIOLATION").length, 2);

  // Invalid merged config falls back to safe systemConfig
  const badMerged = resolveProfileHierarchy({
    systemConfig,
    userProfile: {
      tenantId: "company-10",
      userId: "user-42",
      overrides: [{ nodeId: "widget-kpi-1", set: { dataSourceId: "unknown.source" } }],
    },
    hostContext: VERIFIED_ADMIN,
  });
  assert.equal(badMerged.valid, false);
  assert.equal(findNodeById(badMerged.config.root, "widget-kpi-1").dataSourceId, "finai.demo.kpi.summary");

  // Tenant isolation must throw
  assert.throws(() =>
    resolveProfileHierarchy({
      systemConfig,
      tenantProfile: { tenantId: "other-company" },
      hostContext: VERIFIED_ADMIN,
    })
  );
});

test("safe declarative conditional display rules without eval", () => {
  const ctx = { role: "accountant", invoiceCount: 25, company: { tier: "pro" } };
  assert.equal(
    evaluateRule(
      {
        and: [
          { eq: [{ var: "role" }, "accountant"] },
          { gte: [{ var: "invoiceCount" }, 10] },
          { in: [{ var: "company.tier" }, ["pro", "enterprise"]] },
        ],
      },
      ctx
    ),
    true
  );
  assert.equal(evaluateRule({ not: { eq: [{ var: "role" }, "guest"] } }, ctx), true);
  assert.throws(() => evaluateRule({ eval: ["1+1"] }, ctx));
});

test("safe import/export, UTF-8 limits, and invalid JSON rejection", () => {
  const registries = createDefaultRegistries();
  const cfg = createDefaultWorkspace();
  const exported = exportLayoutJson(cfg, registries);
  assert.equal(exported.ok, true);
  assert.ok(exported.byteLength > 0);

  const imported = importLayoutJson(exported.json, registries);
  assert.equal(imported.ok, true);
  assert.equal(imported.config.id, cfg.id);

  assert.equal(importLayoutJson("{broken", registries).ok, false);
  assert.equal(importLayoutJson(exported.json, registries, { maxPayloadBytes: 50 }).ok, false);
});

test("hardened versioning: mandatory OCC, immutable snapshots, draft/published separation, persistent adapter, auth", () => {
  const registries = createDefaultRegistries();
  const storage = makeMemoryStorage();
  const store = createVersionStore({ storage, namespace: "test:hist" });
  const v1Cfg = createDefaultWorkspace();
  const v2Cfg = updateGridDimensions(v1Cfg, 4, 3);

  // Missing expectedRevision rejected (mandatory OCC)
  const missingOcc = store.saveRevision({ tenantId: "company-10", config: v1Cfg, registries, hostContext: VERIFIED_ADMIN });
  assert.equal(missingOcc.ok, false);
  assert.equal(missingOcc.reason, "EXPECTED_REVISION_REQUIRED");

  const r1 = store.saveRevision({ tenantId: "company-10", config: v1Cfg, registries, expectedRevision: 0, note: "init", hostContext: VERIFIED_ADMIN });
  assert.equal(r1.ok, true);
  assert.equal(r1.revision, 1);

  // Stored snapshot MUST be frozen (immutable)
  const snap = store.getSnapshot("company-10", 1);
  assert.equal(Object.isFrozen(snap), true);
  assert.equal(Object.isFrozen(snap.config), true);
  assert.throws(() => { snap.config.title = "TAMPERED"; });

  // Unauthorized publish rejected
  assert.throws(() =>
    store.publish({ tenantId: "company-10", revision: 1, hostContext: { ...VERIFIED_ADMIN, permissions: ["uvd.read"] } })
  );

  // Publish revision 1
  const pub1 = store.publish({ tenantId: "company-10", revision: 1, hostContext: VERIFIED_ADMIN });
  assert.equal(pub1.ok, true);

  // Save draft revision 2 -> MUST NOT change publishedRevision!
  const r2 = store.saveRevision({ tenantId: "company-10", config: v2Cfg, registries, expectedRevision: 1, note: "draft 4x3", hostContext: VERIFIED_ADMIN });
  assert.equal(r2.ok, true);
  const state = store.getState("company-10");
  assert.equal(state.lastValidDraftRevision, 2);
  assert.equal(state.publishedRevision, 1);

  // Persistence survives fresh store instance
  const reloadedStore = createVersionStore({ storage, namespace: "test:hist" });
  const reloadedState = reloadedStore.getState("company-10");
  assert.equal(reloadedState.publishedRevision, 1);
  assert.equal(reloadedState.lastValidDraftRevision, 2);

  // Rollback modes
  const rbPub = reloadedStore.rollback({ tenantId: "company-10", mode: "published", hostContext: VERIFIED_ADMIN });
  assert.equal(rbPub.config.root.gridConfig.cols, 3);
  const rbDraft = reloadedStore.rollback({ tenantId: "company-10", mode: "draft", hostContext: VERIFIED_ADMIN });
  assert.equal(rbDraft.config.root.gridConfig.cols, 4);

  // Stale OCC conflict rejected
  const conflict = reloadedStore.saveRevision({ tenantId: "company-10", config: v2Cfg, registries, expectedRevision: 1, hostContext: VERIFIED_ADMIN });
  assert.equal(conflict.ok, false);
  assert.equal(conflict.reason, "REVISION_CONFLICT");

  const diff = diffConfigs(v1Cfg, v2Cfg);
  assert.ok(diff.some((d) => d.path === "$.root.gridConfig.cols" && d.before === 3 && d.after === 4));
});

test("hardened audit log enforces authorization, tenant isolation, and secret redaction", () => {
  const audit = createAuditLog();
  audit.record({
    tenantId: "company-10",
    actor: "ana",
    action: "uvd.publish",
    targetId: "root-grid",
    revision: 2,
    details: { reason: "ok", apiKey: "super-secret" },
  });
  audit.record({ tenantId: "company-99", actor: "eva", action: "uvd.save" });

  const t1Logs = audit.query({ tenantId: "company-10", hostContext: VERIFIED_ADMIN });
  assert.equal(t1Logs.length, 1);
  assert.equal(t1Logs[0].details.apiKey, "[REDACTED]");
  assert.throws(() => audit.query({ tenantId: "company-99", hostContext: VERIFIED_ADMIN }));
  assert.throws(() => audit.query({ tenantId: "company-10", hostContext: { ...VERIFIED_ADMIN, permissions: [] } }));
});

test("design linter detects missing labels, zero contrast, empty containers, and large limits", () => {
  const cfg = createDefaultWorkspace();
  cfg.root.children[0].label = "";
  cfg.root.children[0].style = { backgroundColor: "#ffffff", textColor: "#ffffff" };
  cfg.root.children.find((n) => n.id === "widget-invoices").props.limit = 80;
  cfg.root.children.push({ id: "empty-stack", type: "stack", label: "Prazen", children: [] });

  const report = lintLayoutConfig(cfg);
  assert.equal(report.ok, false);
  assert.ok(report.findings.some((f) => f.code === "MISSING_LABEL"));
  assert.ok(report.findings.some((f) => f.code === "ZERO_CONTRAST"));
  assert.ok(report.findings.some((f) => f.code === "LARGE_RECORD_LIMIT"));
  assert.ok(report.findings.some((f) => f.code === "EMPTY_CONTAINER"));
});

test("first 3 synthetic adapters enforce tenantId and return synthetic data", () => {
  const adapters = createSyntheticAdapters();
  assert.equal(adapters.invoices.fetch({ tenantId: "t1", limit: 5 }).items.length, 5);
  assert.equal(adapters.partners.fetch({ tenantId: "t1", limit: 4 }).items.length, 4);
  assert.equal(adapters.cashflow.fetch({ tenantId: "t1", limit: 6 }).synthetic, true);
  assert.throws(() => adapters.invoices.fetch({ limit: 5 }));
});
