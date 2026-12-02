# R3.2A — synthetic commercial document chain

Application-only, local/testing AND explicit finai.synthetic_commercial_chain_enabled=true (off by default). No public route, UI or schema migration. No real data.

- Quote and purchase order: create/edit with synthetic partner, bounded integer quantities/cents, illustrative tax values and date range. Each edit invalidates the previous approval even when values revert. No editing released records.
- Quote: policy release is an internal event, not email or customer acceptance. Separate explicit simulated customer acceptance; no public token or actual acceptance timestamp.
- Sales order: derive from accepted synthetic quote exactly once; copy items and amounts, preserve parent reference. Independently apply sales_order policy.
- Delivery note: derive from released synthetic order exactly once, preserve items and quantities. Independently apply delivery_note policy. No actual signature, receipt, PDF, dispatch, or stock reservation.
- Invoice handoff: read verified source chain, validate exact links and quantities, return items and totals for a future invoice draft integration. No actual invoice is created. No re-entry of items in the handoff contract.
- Purchase order: independent policy-aware draft/release; no procurement receipt or actual approval timestamp in legacy fields.

Statuses synthetic_draft / synthetic_released / synthetic_accepted intentionally differ from actual business states. Source fingerprints, company lock and audit events enforce the pilot boundary. Policy change after release blocks dependent conversion; renewed-review workflow not yet implemented. Derived sales order/delivery note are immutable copies within this slice; revision and partial-delivery flows are future work. Proforma invoice not implemented.

Pilot approval rights quotes.approve and orders.approve are explicit new permission keys used in synthetic test assignments only; procurement.approve already exists. No automatic seeding, role expansion or grant changes in hosting. Production RBAC mapping must be reviewed before activation. Writers require quotes.write, orders.write, or procurement.write as applicable; source reads and invoice handoff have their own permissions. Privileged roles require enrolled MFA; application-only methods do not provide HTTP session authentication.

Focused synthetic integration tests exercise mixed policies, no approval for direct mode, source linkage, duplicate conversions, stale approvals after edit/revert, revoked approver rights, tenant isolation, disabled flag and production denial. No claim of production readiness or real accounting/tax validation.
