import test from "node:test";
import assert from "node:assert/strict";
import { sha256SyncHex } from "../../app/lib/sha256Sync.mjs";
import { createModuleLicenseGate } from "../../app/lib/moduleLicenseGate.mjs";
import { analyzeFinancialAnomalies } from "../../app/lib/aiAnalyticsEngine.mjs";

const TEST_KEY = "cycle7a-synthetic-signing-key";

function makeLic(tenantId, modules, licenseId = "LIC-C7-1") {
  const payload = {
    licenseId,
    tenantId,
    notBefore: "2026-01-01T00:00:00Z",
    expiresAt: "2027-12-31T23:59:59Z",
    maxUsers: 5,
    modules,
    issuerKeyId: "k-c7",
  };
  const keys = Object.keys(payload).sort();
  const canonical = `{${keys.map((k) => `${JSON.stringify(k)}:${JSON.stringify(payload[k])}`).join(",")}}`;
  return { payload, signature: sha256SyncHex(`${TEST_KEY}:${canonical}`) };
}

test("Cycle VII-A: P17+P18 gate enforces BOTH valid license AND active entitlement inside business logic", () => {
  const gate = createModuleLicenseGate({
    verifySignature: (data, sig) => sig === sha256SyncHex(`${TEST_KEY}:${data}`),
  });
  const lic = makeLic("co-1", ["core_ledger", "inventory_bom", "vat_ddv"]);
  const nowIso = "2026-12-30T10:00:00Z";

  // Licensed, but NOT activated yet -> denied by business logic!
  assert.equal(gate.checkAccess({ tenantId: "co-1", moduleId: "core_ledger", license: lic, nowIso }).reason, "MODULE_NOT_ACTIVATED");
  assert.throws(() => gate.assertAccess({ tenantId: "co-1", moduleId: "core_ledger", license: lic, nowIso }), /MODULE_NOT_ACTIVATED/);

  // Unlicensed module cannot be activated.
  assert.equal(gate.activateLicensedModule({ tenantId: "co-1", moduleId: "uvd_studio", license: lic, nowIso }).reason, "MODULE_NOT_LICENSED");

  // Activate in dependency order.
  assert.equal(gate.activateLicensedModule({ tenantId: "co-1", moduleId: "core_ledger", license: lic, nowIso }).ok, true);
  assert.equal(gate.activateLicensedModule({ tenantId: "co-1", moduleId: "inventory_bom", license: lic, nowIso }).ok, true);
  assert.equal(gate.assertAccess({ tenantId: "co-1", moduleId: "inventory_bom", license: lic, nowIso }).allowed, true);

  // Deactivate core_ledger blocked by active inventory_bom.
  assert.equal(gate.deactivatePreservingData({ tenantId: "co-1", moduleId: "core_ledger" }).reason, "HAS_ACTIVE_DEPENDENTS");
  // Deactivate inventory_bom preserves data.
  const deact = gate.deactivatePreservingData({ tenantId: "co-1", moduleId: "inventory_bom" });
  assert.equal(deact.ok, true);
  assert.equal(deact.dataPreserved, true);
  assert.equal(gate.checkAccess({ tenantId: "co-1", moduleId: "inventory_bom", license: lic, nowIso }).reason, "MODULE_NOT_ACTIVATED");

  // Revoke license immediately blocks even active core_ledger.
  gate.revokeLicense({ tenantId: "co-1", licenseId: "LIC-C7-1" });
  assert.equal(gate.checkAccess({ tenantId: "co-1", moduleId: "core_ledger", license: lic, nowIso }).reason, "LICENSE_REVOKED");

  // Tenant isolation on audit trail.
  assert.ok(gate.getAudit("co-1").length >= 6);
  assert.equal(gate.getAudit("co-2").length, 0);
});

test("Cycle VII-A: deterministic local AI anomaly engine detects issues in SL & EN without external transfer", () => {
  const reportSl = analyzeFinancialAnomalies({
    trialBalance: {
      balanced: false,
      totalDebitCents: 10500,
      totalCreditCents: 10000,
      rows: [
        { accountCode: "1100", balanceCents: -2500 },
        { accountCode: "1200", balanceCents: -1000 },
      ],
    },
    overdueOpenCents: 50000,
    totalOpenCents: 100000,
    vatDraftCount: 3,
    lang: "sl",
  });
  assert.equal(reportSl.externalTransfer, false);
  assert.equal(reportSl.proposalOnly, true);
  assert.equal(reportSl.requiresHumanReview, true);
  assert.equal(reportSl.autoPostForbidden, true);
  assert.equal(reportSl.anomalyCount, 5);
  assert.ok(reportSl.summary.includes("ročni pregled"));

  const reportEn = analyzeFinancialAnomalies({
    trialBalance: { balanced: true, totalDebitCents: 1000, totalCreditCents: 1000, rows: [] },
    lang: "en",
  });
  assert.equal(reportEn.anomalyCount, 0);
  assert.ok(reportEn.summary.includes("No anomalies"));
});
