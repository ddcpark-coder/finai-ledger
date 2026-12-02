# R3.1 issued invoice lifecycle — application pilot

Only local/testing with finai.synthetic_issued_invoice_policy_enabled. Public deployment does not enable these methods. No schema migration.

1. Authorized invoice writer creates a EUR draft for a dedicated synthetic partner, with a unique SYN-OUT reference, valid dates and 1–100 integer-quantity items. Calculate amounts in integer cents; illustrative rates 0, 9.5, 22 percent are synthetic only, not a tax determination.
2. Edit with current snapshot; audit revision invalidates previous snapshots even when values revert. No edit after issue.
3. Policy direct: writer may issue without internal approval. Policy approval_required: approver can obtain independent preview, approve the exact snapshot, writer issues after fresh checks. Existing permission and tenant boundaries remain.
4. Simulate delivery of the unchanged issued invoice with matching policy version. Exactly one synthetic delivery record, no email address, no transport, no sent_at, no ledger posting. Repeated call returns same delivery. If policy or content changed, stop; renewed review flow not implemented.

No public endpoint, user interface, real send, real accounting, fiscalization, legal or production approval. Existing code-level test cases verify cross-tenant denial, invalid input, stale revision, numbering, approval and simulation. The actual CI result must be checked before merging.
