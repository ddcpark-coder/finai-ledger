// UVD V4.5 RC07 — Asymmetric cryptographic signing & verification for Mode B system manifests.
// Uses Web Crypto ECDSA P-256 + SHA-256 (native in Node 22 & modern browsers, zero external deps).
// SHA-256 alone proves integrity, NOT issuer authenticity. This module proves BOTH:
//   - Issuer identity (must match trusted issuer publicKey)
//   - Mode B scope (mode === "B", tenantId, projectId, screenId, required permission uvd.publish)
//   - Validity window (expiresAt not in the past)
// Use ONLY isolated synthetic test keys during development/QA.

const UTF8_ENCODER = new TextEncoder();

function bytesToBase64(bytes) {
  let binary = "";
  for (let i = 0; i < bytes.length; i += 1) binary += String.fromCharCode(bytes[i]);
  return btoa(binary);
}

function base64ToBytes(b64) {
  const binary = atob(b64);
  const out = new Uint8Array(binary.length);
  for (let i = 0; i < binary.length; i += 1) out[i] = binary.charCodeAt(i);
  return out;
}

function canonicalize(value) {
  if (value === null || typeof value !== "object") return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map(canonicalize).join(",")}]`;
  const keys = Object.keys(value).sort();
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonicalize(value[k])}`).join(",")}}`;
}

export async function generateSyntheticIssuerKeyPair() {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle) throw new Error("WEB_CRYPTO_UNAVAILABLE");
  return subtle.generateKey(
    { name: "ECDSA", namedCurve: "P-256" },
    true,
    ["sign", "verify"]
  );
}

export async function signSystemManifest({ privateKey, issuerId, manifest }) {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle) throw new Error("WEB_CRYPTO_UNAVAILABLE");
  if (!issuerId || typeof issuerId !== "string") throw new Error("ISSUER_ID_REQUIRED");
  if (!manifest || manifest.mode !== "B" || manifest.permission !== "uvd.publish") {
    throw new Error("INVALID_SYSTEM_MANIFEST_SCOPE");
  }
  const envelope = Object.freeze({
    format: "uvd-signed-system-manifest-v1",
    algorithm: "ECDSA-P256-SHA256",
    issuerId: issuerId.trim(),
    manifest,
  });
  const payloadBytes = UTF8_ENCODER.encode(canonicalize(envelope));
  const sigBuf = await subtle.sign({ name: "ECDSA", hash: "SHA-256" }, privateKey, payloadBytes);
  return Object.freeze({
    ...envelope,
    signatureBase64: bytesToBase64(new Uint8Array(sigBuf)),
  });
}

export async function verifySystemManifest({
  signedManifest,
  trustedPublicKey,
  expectedIssuerId = null,
  expectedTenantId = null,
  expectedProjectId = null,
  expectedScreenId = null,
  nowIso = new Date().toISOString(),
}) {
  const subtle = globalThis.crypto?.subtle;
  if (!subtle || !signedManifest || !trustedPublicKey) {
    return { valid: false, reason: "MISSING_CRYPTO_OR_INPUT" };
  }
  if (signedManifest.format !== "uvd-signed-system-manifest-v1" || signedManifest.algorithm !== "ECDSA-P256-SHA256") {
    return { valid: false, reason: "UNSUPPORTED_MANIFEST_FORMAT" };
  }
  const m = signedManifest.manifest;
  if (!m || m.mode !== "B" || m.permission !== "uvd.publish") {
    return { valid: false, reason: "INVALID_MODE_OR_PERMISSION" };
  }
  if (expectedIssuerId && signedManifest.issuerId !== expectedIssuerId) {
    return { valid: false, reason: "UNTRUSTED_ISSUER" };
  }
  if (expectedTenantId && m.tenantId !== expectedTenantId) {
    return { valid: false, reason: "TENANT_MISMATCH" };
  }
  if (expectedProjectId && m.projectId !== expectedProjectId) {
    return { valid: false, reason: "PROJECT_MISMATCH" };
  }
  if (expectedScreenId && m.screenId !== expectedScreenId) {
    return { valid: false, reason: "SCREEN_MISMATCH" };
  }
  if (m.expiresAt) {
    const expMs = Date.parse(m.expiresAt);
    const nowMs = Date.parse(nowIso);
    if (!Number.isFinite(expMs) || expMs < nowMs) {
      return { valid: false, reason: "MANIFEST_EXPIRED" };
    }
  }
  if (typeof signedManifest.signatureBase64 !== "string" || signedManifest.signatureBase64.length === 0) {
    return { valid: false, reason: "MISSING_SIGNATURE" };
  }

  try {
    const envelope = {
      format: signedManifest.format,
      algorithm: signedManifest.algorithm,
      issuerId: signedManifest.issuerId,
      manifest: signedManifest.manifest,
    };
    const payloadBytes = UTF8_ENCODER.encode(canonicalize(envelope));
    const sigBytes = base64ToBytes(signedManifest.signatureBase64);
    const ok = await subtle.verify(
      { name: "ECDSA", hash: "SHA-256" },
      trustedPublicKey,
      sigBytes,
      payloadBytes
    );
    return ok ? { valid: true, issuerId: signedManifest.issuerId } : { valid: false, reason: "INVALID_SIGNATURE" };
  } catch {
    return { valid: false, reason: "SIGNATURE_VERIFY_ERROR" };
  }
}
