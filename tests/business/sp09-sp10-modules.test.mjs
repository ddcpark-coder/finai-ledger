import test from "node:test";
import assert from "node:assert/strict";
import { verifyOfflineLicense } from "../../app/lib/offlineLicenseVerifier.mjs";
import { compareSemver, verifyRapidUpdateManifest } from "../../app/lib/rapidUpdateManifest.mjs";
import { searchAcademy } from "../../app/lib/finaiAcademyCatalog.mjs";
import { createAiSuggestionAdapter } from "../../app/lib/aiSuggestionAdapter.mjs";

const okVerifier = (data, sig) => sig === `sig:${data.length}`;

test("SP09 P18: offline license verifier enforces tenant, expiry, revocation, seats, module & signature", () => {
  const payload = {
    licenseId: "LIC-2026-01",
    tenantId: "co-1",
    notBefore: "2026-01-01T00:00:00Z",
    expiresAt: "2027-01-01T00:00:00Z",
    maxUsers: 5,
    modules: ["core_ledger", "inventory_bom"],
    issuerKeyId: "k1",
  };
  const validSig = (p) => {
    const keys = Object.keys(p).sort();
    const s = `{${keys.map((k) => `${JSON.stringify(k)}:${JSON.stringify(p[k])}`).join(",")}}`;
    return `sig:${s.length}`;
  };
  const lic = { payload, signature: validSig(payload) };

  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-1", requiredModule: "core_ledger", activeUserCount: 3, nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).valid, true);
  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-2", nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).reason, "LICENSE_TENANT_MISMATCH");
  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-1", nowIso: "2027-02-01T00:00:00Z", verifySignature: okVerifier }).reason, "LICENSE_EXPIRED");
  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-1", revokedIds: new Set(["LIC-2026-01"]), nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).reason, "LICENSE_REVOKED");
  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-1", activeUserCount: 6, nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).reason, "USER_SEAT_LIMIT_EXCEEDED");
  assert.equal(verifyOfflineLicense({ license: lic, expectedTenantId: "co-1", requiredModule: "uvd_studio", nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).reason, "MODULE_NOT_LICENSED");
  assert.equal(verifyOfflineLicense({ license: { ...lic, signature: "bad" }, expectedTenantId: "co-1", nowIso: "2026-12-29T00:00:00Z", verifySignature: okVerifier }).reason, "LICENSE_SIGNATURE_INVALID");
});

test("SP09 P19: RapidUpdate manifest enforces SemVer upgrade, SHA-256, recovery point & unsigned dev policy", () => {
  assert.equal(compareSemver("0.1.18", "0.1.17"), 1);
  assert.equal(compareSemver("4.5.0-rc07", "4.5.0"), -1);

  const base = {
    target: "windows_full_offline",
    version: "0.1.18",
    artifactSha256: "a".repeat(64),
    gitCommitSha: "b".repeat(40),
    recoveryPointRequired: true,
  };
  assert.equal(verifyRapidUpdateManifest({ manifest: { ...base, version: "0.1.16" }, currentVersion: "0.1.17", allowUnsignedDev: true }).reason, "DOWNGRADE_OR_SAME_VERSION_REJECTED");
  assert.equal(verifyRapidUpdateManifest({ manifest: base, currentVersion: "0.1.17", allowUnsignedDev: false }).reason, "UNSIGNED_RELEASE_BLOCKED");

  const devOk = verifyRapidUpdateManifest({ manifest: base, currentVersion: "0.1.17", allowUnsignedDev: true });
  assert.equal(devOk.allowed, true);
  assert.equal(devOk.signatureStatus, "unsigned_dev_only");
  assert.equal(devOk.autoInstallAllowed, false);
});

test("SP09 P20 & G05: FinAI Academy bilingual search & AI adapter keeps DeepSeek disabled and proposals human-reviewed", () => {
  const slResults = searchAcademy({ query: "ddv", lang: "sl" });
  assert.equal(slResults.length, 1);
  assert.equal(slResults[0].module, "vat");

  const enResults = searchAcademy({ module: "inventory", lang: "en" });
  assert.equal(enResults.length, 1);
  assert.ok(enResults[0].title.includes("BOM"));

  assert.throws(() => createAiSuggestionAdapter({ providerId: "deepseek" }), /AI_PROVIDER_DISABLED/);
  const ai = createAiSuggestionAdapter({ providerId: "deterministic_local" });
  assert.equal(ai.externalTransfer, false);
  const draft = ai.classifyDocumentDraft({ title: "Podpisana dobavnica #48" });
  assert.equal(draft.suggestedClass, "delivery_note");
  assert.equal(draft.proposalOnly, true);
  assert.equal(draft.requiresHumanReview, true);
  assert.equal(draft.autoPostForbidden, true);
});
