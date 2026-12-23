import assert from "node:assert/strict";
import test from "node:test";
import {
  generateSyntheticIssuerKeyPair,
  signSystemManifest,
  verifySystemManifest,
} from "../../app/uvd/im/systemManifestSigner.mjs";

test("RC07 Mode B signed system manifest verifies authentic issuer and rejects tampering/wrong key/expiry", async () => {
  const trusted = await generateSyntheticIssuerKeyPair();
  const attacker = await generateSyntheticIssuerKeyPair();

  const manifest = {
    mode: "B",
    permission: "uvd.publish",
    projectId: "finai-ledger",
    tenantId: "company-1",
    screenId: "finai.screen.issued_invoices",
    expiresAt: "2027-01-01T00:00:00.000Z",
    presentation: { density: "comfortable", accent: "teal", showFlowBar: true },
  };

  const signed = await signSystemManifest({
    privateKey: trusted.privateKey,
    issuerId: "finai-system-authority-test",
    manifest,
  });

  // Authentic manifest passes
  const ok = await verifySystemManifest({
    signedManifest: signed,
    trustedPublicKey: trusted.publicKey,
    expectedIssuerId: "finai-system-authority-test",
    expectedTenantId: "company-1",
    expectedProjectId: "finai-ledger",
    expectedScreenId: "finai.screen.issued_invoices",
    nowIso: "2026-12-23T00:00:00.000Z",
  });
  assert.equal(ok.valid, true);
  assert.equal(ok.issuerId, "finai-system-authority-test");

  // Tampered payload rejected
  const tampered = {
    ...signed,
    manifest: { ...signed.manifest, presentation: { ...signed.manifest.presentation, showFlowBar: false } },
  };
  assert.equal(
    (await verifySystemManifest({ signedManifest: tampered, trustedPublicKey: trusted.publicKey })).reason,
    "INVALID_SIGNATURE"
  );

  // Wrong issuer public key rejected
  assert.equal(
    (await verifySystemManifest({ signedManifest: signed, trustedPublicKey: attacker.publicKey })).reason,
    "INVALID_SIGNATURE"
  );

  // Wrong tenant rejected
  assert.equal(
    (await verifySystemManifest({ signedManifest: signed, trustedPublicKey: trusted.publicKey, expectedTenantId: "company-2" })).reason,
    "TENANT_MISMATCH"
  );

  // Expired manifest rejected
  assert.equal(
    (await verifySystemManifest({ signedManifest: signed, trustedPublicKey: trusted.publicKey, nowIso: "2028-01-01T00:00:00.000Z" })).reason,
    "MANIFEST_EXPIRED"
  );
});
