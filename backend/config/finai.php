<?php

return [
    // Explicit opt-in: anonymous status reveals only if SELECT 1 succeeds.
    // Not a signal for real-data production readiness.
    'api_readiness_enabled' => (bool) env('FINAI_API_READINESS_ENABLED', false),
    // Intentionally disabled until the real Hiper M environment passes 2FA and CSRF QA.
    'auth_release_enabled' => (bool) env('FINAI_AUTH_RELEASE_ENABLED', false),
    // Isolated synthetic-only API, off in every deployed environment by default.
    'demo_workflows_enabled' => (bool) env('FINAI_DEMO_WORKFLOWS_ENABLED', false),
    // Test-only internal encrypted samples; no controller or public route.
    'synthetic_document_vault_enabled' => (bool) env('FINAI_SYNTHETIC_VAULT_ENABLED', false),
    // Disabled by default AND forbidden outside local/testing, even if misconfigured.
    // Local QA pilot, no tenant entitlement by default.
    'synthetic_field_licenses' => env('FINAI_SYNTHETIC_FIELD_PILOT', false) ? ['B04','B11','B05','D03'] : [],
    'synthetic_receipt_sync_enabled' => (bool) env('FINAI_SYNTHETIC_RECEIPT_SYNC_ENABLED', false),
    // NEXT32: Windows ACK signing is also disabled by default; NEVER production.
    'synthetic_windows_ack_enabled' => (bool) env('FINAI_SYNTHETIC_WINDOWS_ACK_ENABLED', false),
    // Private RSA key path: only under backend/storage/app/finai-next32-signing.
    // Provision out-of-band ONLY in isolated local/testing, never in GitHub.
    'synthetic_windows_ack_private_key_path' => env('FINAI_SYNTHETIC_WINDOWS_ACK_PRIVATE_KEY_PATH', ''),
    // Double gate: controller also refuses every non-local/non-testing environment.
    'synthetic_ledger_scenario_enabled' => (bool) env('FINAI_SYNTHETIC_LEDGER_SCENARIO_ENABLED', false),
    // NEXT26: real-schema synthetic draft preview; local/testing ONLY and off by default.
    'synthetic_journal_preview_enabled' => (bool) env('FINAI_SYNTHETIC_JOURNAL_PREVIEW_ENABLED', false),
    // NEXT29: test/local only, human-reviewed synthetic invoice-to-draft workflow.
    'synthetic_approved_invoice_workflow_enabled' => (bool) env('FINAI_SYNTHETIC_APPROVED_INVOICE_WORKFLOW_ENABLED', false),
    // No public endpoint: application-layer synthetic commerce staging, local/testing only.
    'synthetic_commerce_staging_enabled' => (bool) env('FINAI_SYNTHETIC_COMMERCE_STAGING_ENABLED', false),
    // NEXT22 unified multi-tenant, synthetic-only business read model and stock
    // plans. OFF by default, requires commerce+CRM test flags and local/testing.
    'synthetic_business_graph_enabled' => (bool) env('FINAI_SYNTHETIC_BUSINESS_GRAPH_ENABLED', false),
    // Optional LOCAL/TESTING persistent synthetic CRM demo; off by default.
    'synthetic_crm_persistence_enabled' => (bool) env('FINAI_SYNTHETIC_CRM_PERSISTENCE_ENABLED', false),
    // R3.3B2: dedicated SQLite QA tables only, never hosted inventory.
    'synthetic_persistent_valuation_enabled' => (bool) env('FINAI_SYNTHETIC_PERSISTENT_VALUATION_ENABLED', false),
    // R3.3: synthetic warehouse inspection and non-posting transfer simulation.
    'synthetic_warehouse_transfer_enabled' => (bool) env('FINAI_SYNTHETIC_WAREHOUSE_TRANSFER_ENABLED', false),
    // R3.2: local/testing commercial document chain, no public route or side effects.
    'synthetic_commercial_chain_enabled' => (bool) env('FINAI_SYNTHETIC_COMMERCIAL_CHAIN_ENABLED', false),
    // R3.4: isolated SQLite settlement evidence, never actual bank or ledger posting.
    'synthetic_open_item_settlement_enabled' => (bool) env('FINAI_SYNTHETIC_OPEN_ITEM_SETTLEMENT_ENABLED', false),
    // R3.4C: test-only normalized synthetic statement import and matching.
    'synthetic_bank_statement_enabled' => (bool) env('FINAI_SYNTHETIC_BANK_STATEMENT_ENABLED', false),
    // R3.4H: isolated source-bound domestic VAT register, no FURS submission.
    'synthetic_vat_register_enabled' => (bool) env('FINAI_SYNTHETIC_VAT_REGISTER_ENABLED', false),
    // R3.4Q: isolated in-memory e-SLOG intake; no actual file storage or posting.
    'synthetic_eslog_intake_enabled' => (bool) env('FINAI_SYNTHETIC_ESLOG_INTAKE_ENABLED', false),
    // Release 1.0 package 02: bounded read-only synthetic ledger reports.
    'synthetic_ledger_reports_enabled' => (bool) env('FINAI_SYNTHETIC_LEDGER_REPORTS_ENABLED', false),
    // R3: policy-aware outgoing invoice pilot, no public route.
    'synthetic_issued_invoice_policy_enabled' => (bool) env('FINAI_SYNTHETIC_ISSUED_INVOICE_POLICY_ENABLED', false),
    // Isolated QA planning only; no actual invoices, credits, refunds or schedules.
    'synthetic_commercial_adjustment_plans_enabled' => false,
];
