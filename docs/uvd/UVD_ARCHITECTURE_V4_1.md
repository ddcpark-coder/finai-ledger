# UVD V4.1 — proposed technical baseline
Status: awaiting technical approval; no implementation or deployment.
Scope: FinAI only; synthetic data; no accounting changes, production migrations, shared hosting writes or other project changes.
Audit evidence from prior read-only review: Next 16.3.2, React 19.2.0, Node CI 22, TypeScript ^5.1.0, Laravel lock 13.46.0, PHP ^8.4, net10.0-windows, WebView2 1.0.4314.35, WinForms PerMonitorV2. Recheck at implementation.
ADR-001: shared React renderer with explicit native WinForms adapter; preserve business events.
ADR-002: recursive canonical LayoutNode independent of renderer; grid, stack, flex, split, dock, tabs, bounded absolute. Unsupported types must fail explicitly, not silently lose content.
ADR-003: runtime declarative JSON; no arbitrary code or SQL.
ADR-004: JSON Schema 2020-12; DTCG candidate format, style classes, token aliases and validated inheritance.
ADR-005: bounded typed rules; JSONLogic candidate pending compatibility; no accounting calculations.
ADR-006: .NET/WebView2 standalone, Standard offline installer and Full Offline fixed runtime; security updates required.
ADR-007: initial maximum depth six enforced by trusted policy, adjustable in future releases; node count and resource budgets; no cycles.
ADR-008: discovery inventory and contract proposals, explicit validation and approval, stable IDs; no arbitrary reflection writes.
ADR-009: registered trigger-condition-action contracts; authorization enforced by host, not configuration.
ADR-010: isolated project/tenant profiles, signed publication manifests, rollback, AI drafts only.
Dependencies: RGL, TanStack Table, ECharts, Ajv, JSONLogic are candidates only. Exact versions, peer dependencies, direct/transitive licenses and vulnerabilities remain unverified. No new mandatory commercial subscriptions. No CDN.
Security: reject untrusted locks as authority; validate import, size, depth, IDs, sources and actions; preserve last valid configuration; no secrets; offline local drafts; WebView2 origin and message authorization; no direct JS database access.
