// FinAI SP09 (G05) — Modular AI Suggestion Adapter (deny-by-default, zero external calls).
// Built-in provider is strictly deterministic local heuristics ('deterministic_local').
// DeepSeek and paid external providers are DISABLED/INACTIVE; no data leaves the device.
// Every output is strictly labeled proposalOnly: true, requiresHumanReview: true, autoPostForbidden: true.

export const AI_PROVIDERS = Object.freeze({
  deterministic_local: Object.freeze({ id: "deterministic_local", enabled: true, externalTransfer: false }),
  deepseek: Object.freeze({ id: "deepseek", enabled: false, reason: "INACTIVE_ON_HOLD", externalTransfer: true }),
  external_paid: Object.freeze({ id: "external_paid", enabled: false, reason: "PAID_PROVIDER_DISABLED", externalTransfer: true }),
});

export function createAiSuggestionAdapter({ providerId = "deterministic_local" } = {}) {
  const provider = AI_PROVIDERS[providerId];
  if (!provider) {
    throw new Error(`UNKNOWN_AI_PROVIDER: '${providerId}'`);
  }
  if (!provider.enabled) {
    throw new Error(`AI_PROVIDER_DISABLED: '${providerId}' (${provider.reason})`);
  }

  return Object.freeze({
    providerId: provider.id,
    externalTransfer: false,

    classifyDocumentDraft({ title = "", text = "" }) {
      const hay = `${title} ${text}`.toLowerCase();
      let suggestedClass = "general_document";
      let confidence = 0.4;
      if (/dobavnic|delivery/.test(hay)) { suggestedClass = "delivery_note"; confidence = 0.85; }
      else if (/izdani račun|issued invoice/.test(hay)) { suggestedClass = "issued_invoice"; confidence = 0.85; }
      else if (/prejeti račun|račun|invoice/.test(hay)) { suggestedClass = "incoming_invoice"; confidence = 0.78; }
      else if (/izpisek|bank|sepa/.test(hay)) { suggestedClass = "bank_statement"; confidence = 0.82; }

      return Object.freeze({
        providerId: provider.id,
        synthetic: true,
        suggestedClass,
        confidence,
        proposalOnly: true,
        requiresHumanReview: true,
        autoPostForbidden: true,
      });
    },

    suggestPostingMemo({ direction, vatRateKey }) {
      const accountHint = direction === "output" ? "1200/7600/2600" : "4000/1600/2200";
      return Object.freeze({
        providerId: provider.id,
        synthetic: true,
        accountHint,
        vatRateKey: String(vatRateKey ?? "22"),
        proposalOnly: true,
        requiresHumanReview: true,
        autoPostForbidden: true,
      });
    },
  });
}
