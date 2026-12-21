import test from "node:test";
import assert from "node:assert/strict";

import { createDefaultRegistries } from "../../app/uvd/core/registries.mjs";
import { createDefaultWorkspace, findNodeById, updateGridDimensions } from "../../app/uvd/core/defaults.mjs";
import { createTrustedLockRegistry, resolveProfileHierarchy } from "../../app/uvd/sp02/profiles.mjs";
import { evaluateRule } from "../../app/uvd/sp02/rules.mjs";
import { exportLayoutJson, importLayoutJson } from "../../app/uvd/sp02/importExport.mjs";
import { createVersionStore, diffConfigs } from "../../app/uvd/sp02/versioning.mjs";
import { createAuditLog } from "../../app/uvd/sp02/auditLog.mjs";
import { lintLayoutConfig } from "../../app/uvd/sp02/designLinter.mjs";
import { createSyntheticAdapters } from "../../app/uvd/sp02/syntheticAdapters.mjs";

test("hierarchical profile merge (system -> tenant -> role -> user), trusted locks, and tenant isolation", () => {
  const systemConfig = createDefaultWorkspace();
  const trustedLocks = createTrustedLockRegistry([
    { nodeId: "widget-alerts", lockedProperties: ["label", "style"], reason: "Obvezno sistemsko opozorilo", sourceLayer: "system" },
  ]);

  const hostContext = {
    tenantId: "company-10",
    userId: "user-42",
    role: "accountant",
    permissions: ["uvd.customize"],
  };

  const res = resolveProfileHierarchy({
    systemConfig,
    tenantProfile: { tenantId: "company-10", theme: "light" },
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
        { nodeId: "widget-alerts", set: { label: "Poskus prepisa" } }, // blocked by trusted lock!
        { nodeId: "widget-kpi-1", set: { label: "My Revenue" } }, // allowed
      ],
    },
    trustedLocks,
    hostContext,
  });

  assert.deepEqual(res.appliedLayers, ["system", "tenant", "role", "user"]);
  assert.equal(res.config.theme, "light");
  assert.equal(res.config.density, "compact");
  assert.equal(res.config.locale, "en");
  assert.equal(findNodeById(res.config.root, "widget-invoices").props.limit, 25);
  assert.equal(findNodeById(res.config.root, "widget-kpi-1").label, "My Revenue");
  assert.equal(findNodeById(res.config.root, "widget-alerts").label, "Opozorila");
  assert.ok(res.violations.some((v) => v.code === "TRUSTED_LOCK_VIOLATION"));

  // Tenant isolation must throw on mismatch
  assert.throws(() =>
    resolveProfileHierarchy({
      systemConfig,
      tenantProfile: { tenantId: "other-company" },
      hostContext,
    })
  );

  // Missing permission denies user overrides without crashing
  const denied = resolveProfileHierarchy({
    systemConfig,
    userProfile: { tenantId: "company-10", userId: "user-42", locale: "en" },
    hostContext: { ...hostContext, permissions: ["uvd.read"] },
  });
  assert.ok(denied.violations.some((v) => v.code === "PERMISSION_DENIED"));
  assert.equal(denied.config.locale, "sl");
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

test("version history, optimistic concurrency control, diff, publish, and rollback", () => {
  const registries = createDefaultRegistries();
  const store = createVersionStore();
  const v1Cfg = createDefaultWorkspace();
  const v2Cfg = updateGridDimensions(v1Cfg, 4, 3);

  const r1 = store.saveRevision({ tenantId: "c1", config: v1Cfg, registries, expectedRevision: 0, author: "ana", note: "init" });
  assert.equal(r1.ok, true);
  assert.equal(r1.revision, 1);

  // Stale expectedRevision rejected
  const conflict = store.saveRevision({ tenantId: "c1", config: v2Cfg, registries, expectedRevision: 0, author: "bor" });
  assert.equal(conflict.ok, false);
  assert.equal(conflict.reason, "REVISION_CONFLICT");

  const r2 = store.saveRevision({ tenantId: "c1", config: v2Cfg, registries, expectedRevision: 1, author: "bor", note: "4x3" });
  assert.equal(r2.ok, true);
  assert.equal(r2.revision, 2);

  const diff = diffConfigs(v1Cfg, v2Cfg);
  assert.ok(diff.some((d) => d.path === "$.root.gridConfig.cols" && d.before === 3 && d.after === 4));

  const pub = store.publish({ tenantId: "c1", revision: 2 });
  assert.equal(pub.ok, true);
  assert.equal(pub.publishedRevision, 2);

  const rb = store.rollback({ tenantId: "c1", targetRevision: 1 });
  assert.equal(rb.ok, true);
  assert.equal(rb.config.root.gridConfig.cols, 3);
});

test("tenant-scoped audit log redacts sensitive keys and isolates tenants", () => {
  const audit = createAuditLog();
  audit.record({
    tenantId: "t1",
    actor: "ana",
    action: "uvd.publish",
    targetId: "root-grid",
    revision: 2,
    details: { reason: "ok", apiKey: "super-secret" },
  });
  audit.record({ tenantId: "t2", actor: "eva", action: "uvd.save" });

  const t1Logs = audit.query({ tenantId: "t1" });
  assert.equal(t1Logs.length, 1);
  assert.equal(t1Logs[0].details.apiKey, "[REDACTED]");
  assert.equal(audit.count("t2"), 1);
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
