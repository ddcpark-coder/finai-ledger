// VD-SP02 safe import/export with UTF-8 size check and strict validation.

import { DEFAULT_POLICY, validateLayoutConfig } from "../core/validator.mjs";

const UTF8_ENCODER = new TextEncoder();

export function exportLayoutJson(config, registries, policyOverrides = {}) {
  const validation = validateLayoutConfig(config, registries, policyOverrides);
  if (!validation.valid) {
    return { ok: false, json: null, validation };
  }
  const json = JSON.stringify(config, null, 2);
  const byteLength = UTF8_ENCODER.encode(json).byteLength;
  return { ok: true, json, byteLength, validation };
}

export function importLayoutJson(rawJson, registries, policyOverrides = {}) {
  const maxBytes = policyOverrides.maxPayloadBytes ?? DEFAULT_POLICY.maxPayloadBytes;
  if (typeof rawJson !== "string") {
    return { ok: false, config: null, errors: [{ code: "INVALID_JSON_TYPE", message: "Vhod mora biti JSON niz." }] };
  }
  const byteLength = UTF8_ENCODER.encode(rawJson).byteLength;
  if (byteLength > maxBytes) {
    return {
      ok: false,
      config: null,
      errors: [{ code: "PAYLOAD_TOO_LARGE", message: `Uvoz presega mejo ${maxBytes} UTF-8 B (${byteLength} B).` }],
    };
  }
  let parsed;
  try {
    parsed = JSON.parse(rawJson);
  } catch (err) {
    return {
      ok: false,
      config: null,
      errors: [{ code: "JSON_PARSE_ERROR", message: `Neveljaven JSON: ${err.message}` }],
    };
  }
  const validation = validateLayoutConfig(parsed, registries, policyOverrides);
  if (!validation.valid) {
    return { ok: false, config: null, errors: validation.errors, validation };
  }
  return { ok: true, config: parsed, byteLength, validation };
}
