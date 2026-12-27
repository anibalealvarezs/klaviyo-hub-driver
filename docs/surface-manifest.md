# Klaviyo Hub Driver — Surface Manifest

Updated 2026-12-26. This manifest is the visual index of the `klaviyo-hub-driver` implementation status, entity hierarchy, metric sets, breakdown passes, conversion mappings, and cross-channel funnel contract.

## 1. Entity Hierarchy & Scopes (`HierarchyType::ENGAGEMENT`)

```
Klaviyo Account (channeled_account, type: klaviyo_account)
  ├── Campaigns (channeled_campaign, type: regular, channel: email|sms)
  │     └── Campaign Messages (unit, source_type: campaign_message)
  ├── Flows (channeled_campaign, type: automation)
  │     └── Flow Messages (unit, source_type: flow_message)
  ├── Lists & Segments (list metadata / grouping only — never asset root)
  ├── Catalog (synced by default, account-scoped SHA-256 IDs)
  │     ├── Products (product)
  │     ├── Product Variants (product_variant)
  │     └── Product Categories (product_category)
  ├── Profiles (customer, with identity_hash = md5(strtolower(trim(email))))
  ├── Atomic Events (event, action: placed_order, with identity_hash)
  └── Reporting API Snapshots (report_snapshot, daily entity-measure snapshots)
```

| Source Resource | SDK Traversal | Driver Callback Type | Notes |
| :--- | :--- | :--- | :--- |
| Accounts | `GET /api/accounts` | `account` | Top-level asset root (`klaviyo_account`) |
| Campaigns (email, sms) | `GET /api/campaigns` | `campaign` | `type = regular`, includes `campaign-messages` |
| Campaign Messages | included on campaigns | `unit` | `source_type = campaign_message` |
| Flows | `GET /api/flows` | `campaign` | `type = automation` |
| Flow Actions & Messages | `GET /api/flows/{id}/flow-actions`, `/flow-messages` | `unit` | `source_type = flow_message` |
| Lists & Segments | `GET /api/lists`, `GET /api/segments` | `list` | Metadata/grouping only |
| Catalog Items | `GET /api/catalog-items` | `product` | Synced by default; account-scoped ID |
| Catalog Variants | `GET /api/catalog-variants` | `product_variant` | Synced by default; account-scoped ID |
| Catalog Categories | `GET /api/catalog-categories` | `product_category` | Synced by default; account-scoped ID |
| Profiles | `GET /api/profiles` | `customer` | Includes `predictive_analytics`, `subscriptions`, `identity_hash` |
| Placed Order Events | `GET /api/events` | `event` | Includes `profile`; computes `identity_hash` |
| Reporting Snapshots | `POST /api/{campaign,flow}-{values,series}-reports` | `report_snapshot` | Budget ≤ 10 calls/account/day; skips on `quota` |

## 2. Metric Sets & Tiers (Track A — `POST /api/metric-aggregates`)

| Tier | Raw Metric Key | Klaviyo Metric Name | Measurement | Canonical Alias |
| :--- | :--- | :--- | :--- | :--- |
| **BASIC** | `sends` | `Received Email` | `count` | `sends` |
| **BASIC** | `opens_total` | `Opened Email` | `count` | `opens` |
| **BASIC** | `opens_unique` | `Opened Email` | `unique` | — |
| **BASIC** | `clicks_total` | `Clicked Email` | `count` | `clicks` |
| **BASIC** | `clicks_unique` | `Clicked Email` | `unique` | — |
| **KEY** | `bounces_total` | `Bounced Email` | `count` | `bounces` |
| **KEY** | `unsubscribes` | `Unsubscribed from Email` | `count` | `unsubscribes` |
| **KEY** | `spam_complaints` | `Marked Email as Spam` | `count` | — |
| **KEY** | `sms_sends` | `Received SMS` | `count` | — |
| **KEY** | `sms_clicks` | `Clicked SMS` | `count` | — |
| **KEY** | `orders` | `Placed Order` | `count` | `orders` |
| **KEY** | `revenue` | `Placed Order` | `sum_value` | `revenue` |

- **Derived rates are never persisted:** `open_rate`, `ctr`, `ctor`, `bounce_rate`, `unsubscribe_rate`, `revenue_per_recipient`, and `aov` are computed in the Facade / Derived Metrics layer.
- **Apple MPP note:** `POST /api/metric-aggregates` does not support filtering by `machine_open`; Track A emits total opens (`opens_total` / `opens_unique`).

## 3. Breakdown Passes & Dimensions

- **Pass 1 (Engagement by Message):** `by: ['$message']` → normalized dimension `message_id` (daily interval, chunked ≤ 365 days).
- **Pass 2 (Conversions by Attributed Message):** `by: ['$attributed_message']` → normalized dimension `message_id` + account `currency`.
- **Pass 3 (Conversions by Attributed Flow):** `by: ['$attributed_flow']` → normalized dimension `flow_id` + account `currency`.
- **Track A2 (Reporting API Snapshots):** `campaign_values_email`, `campaign_values_sms`, `flow_values`, `flow_series_daily` (send-date UI parity, `conversion_metric_id` required).

## 4. Conversion & Funnel Contract (`FunnelCapabilityProviderInterface`)

- **Roles:** `[FunnelRole::CRM_MESSAGING]` (explicitly **not** `COMMERCE_STORE` so Shopify remains BOFU source of truth).
- **Stage Signals:**
  - `mofu`: `clicks_unique`, `clicks`, `opens` (primary: `clicks_unique`)
  - `bofu`: `orders`, value: `revenue` (`attribution_type: platform_attributed`)
  - `retention`: `sends`, `unsubscribes`, `opens`, `clicks`
- **Objective Splitting:** `false`.
- **Identity Bridge:** `participates_in_journeys: true`, `identity_keys: ['email_hash', 'utm_campaign']`, `role: 'touchpoint'`.
- **Worker Concurrency:** `getDefaultMaxWorkers() = 1` (rate limits are per account: 3/s burst, 60/m steady on `metric-aggregates`).
