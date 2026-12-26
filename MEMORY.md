# Klaviyo Hub Driver Memory
## Scope
- Package role: Normalization (Drivers)
- Purpose: This package operates within the Normalization (Drivers) layer of the APIs Hub SaaS hierarchy, providing data normalization for the Klaviyo ecosystem.
- Dependency stance: Consumes `anibalealvarezs/api-client-skeleton`, `anibalealvarezs/api-driver-core`, and `anibalealvarezs/klaviyo-api`; serves the Orchestrator (apis-hub).
## Local working rules
- Consult `AGENTS.md` first for package-specific instructions.
- Use this `MEMORY.md` for repository-specific decisions, learnings, and follow-up notes.
- Use `D:\laragon\www\_shared\AGENTS.md` and `D:\laragon\www\_shared\MEMORY.md` for cross-repository protocols and workspace-wide learnings.
- Keep secrets, credentials, tokens, and private endpoints out of this file.
## Current notes
- Klaviyo driver should keep source semantics isolated from orchestration logic.
- Klaviyo driver now implements `CanonicalMetricDictionaryProviderInterface` to expose read-only canonical metric equivalences at aggregation time (`conversions`, `conversion_rate`, `roas_purchase`) while preserving raw synced metric names.
- Phase 0 analysis and implementation plan drafted at `D:\laragon\www\apis-hub\docs\klaviyo-analysis-and-implementation-plan.md` (supersedes `klaviyo_driver_implementation_plan.md`); implementation is gated on user approval of Phase 0 and its Open Questions.
