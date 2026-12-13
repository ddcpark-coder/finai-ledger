# FINAI.D02.COMMERCE.EVIDENCE
Status: DRAFT R87; exact-head CI pending. Platform: Laravel QA service only, local/testing flag; no UI or public route.
Prerequisites: isolated synthetic company, orders.read permission, synthetic commerce staging enabled, previously staged signed provider fixtures.
1. Stage synthetic Shopify and WooCommerce orders. Repeat the same delivery; no second order is created.
2. Place one order on hold through the existing authorized review workflow.
3. Call SyntheticCommerceReview::evidence with company and authorized actor, optional cursor and limit 1–50.
4. Verify provider/status groups, integer EUR cents and source IDs against items on that page.
5. Follow next_cursor for the next page. Groups are page-level, not a company-wide snapshot; status can change between requests.
Expected: no new order, audit, inventory reservation, invoice, payment or accounting posting. Amounts are staged order amounts, never recognized revenue. Reject foreign tenant, disabled flag or altered fingerprint.
Troubleshooting: do not retry permission/integrity errors by bypassing controls. Recheck company selection and synthetic fixture.
Remaining Phase 2: provider failure/retry persistence, authorized POS/RMA and financial/inventory linkage after phase 1 gates; source-bound KPI across full datasets, real WEB UI/E2E/accessibility; Windows/Mobile integration. No production migration or external transmission authorized.
