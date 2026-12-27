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
- Branch: `feature/klaviyo` (target release tag TBD; `v1.28.0` is reserved for LinkedIn).
- Phase 0 analysis and implementation plan approved at `D:\laragon\www\apis-hub\docs\klaviyo-analysis-and-implementation-plan.md`.
- **Stage 2 driver modernization complete (2026-12-26):**
  - `KlaviyoAuthProvider` implements `MultiAccountAuthProviderInterface` (`storage/tokens/klaviyo_tokens.json`), supports legacy key migration, account normalization, and `validateAuthentication()` via `GET /api/accounts`.
  - `KlaviyoDriver` implements `SyncDriverInterface`, `PreAggregationProviderInterface`, `AggregationProfileProviderInterface`, `CanonicalMetricDictionaryProviderInterface`, `ChanneledAccountableInterface`, and `FunnelCapabilityProviderInterface`.
  - Asset root is `klaviyo_account` (1 private API key = 1 account); lists/segments are metadata/grouping entities only.
  - `getDefaultMaxWorkers() = 1`; `getInstanceRules()` declares `entities_sync => 'entities'`, `metrics_sync => true`, `history_months => 6`.
  - Strictly 1:1 Mailchimp-aligned canonical dictionary: `sends`, `opens` (`opens_total`), `clicks` (`clicks_total`), `bounces` (`bounces_total`), `unsubscribes`, `orders`, `revenue` (no derived rates, no multi-key arrays).
  - Funnel contract: `[FunnelRole::CRM_MESSAGING]` only (Shopify remains BOFU `COMMERCE_STORE` source of truth); BOFU `orders`/`revenue` are `platform_attributed`; identity bridge enabled (`email_hash`, `utm_campaign`, role `touchpoint`).
  - `syncEntities()` syncs account, email/SMS campaigns + messages, flows + actions/messages, lists/segments, catalog (items/variants/categories by default with account-scoped SHA-256 IDs), profiles (`identity_hash`), and Reporting API daily snapshots (skips gracefully on `quota`).
  - `sync()` chunks date ranges to <= 365 days for Track A (`metric-aggregates`) and streams Track B atomic `Placed Order` events. All `dataProcessor` invocations pass explicit string entity types.
  - Surface manifest maintained at `docs/surface-manifest.md`.
