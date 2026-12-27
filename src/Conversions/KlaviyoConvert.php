<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoHubDriver\Conversions;

use Anibalealvarezs\ApiDriverCore\Conversions\UniversalEntityConverter;
use Anibalealvarezs\ApiDriverCore\Conversions\UniversalMetricConverter;
use Anibalealvarezs\ApiDriverCore\Enums\AssetCategory;
use Doctrine\Common\Collections\ArrayCollection;

/**
 * KlaviyoConvert
 *
 * Standardizes Klaviyo entity, event, metric-aggregate, and reporting-snapshot payloads
 * into APIs Hub canonical objects using UniversalEntityConverter and UniversalMetricConverter.
 */
class KlaviyoConvert
{
    /**
     * Stable account-scoped namespace for Klaviyo catalog entities (mirrors Mailchimp's commerceId).
     */
    public static function commerceId(string $accountId, string $sourceId): string
    {
        return hash('sha256', json_encode([$accountId, $sourceId], JSON_THROW_ON_ERROR));
    }

    /**
     * Converts Klaviyo accounts (GET /api/accounts) into UniversalEntity objects.
     */
    public static function accounts(array $accounts, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($accounts as $acc) {
            $id = (string) ($acc['id'] ?? $accountId);
            if ($id === '') {
                continue;
            }
            $attrs = is_array($acc['attributes'] ?? null) ? $acc['attributes'] : [];
            $contact = is_array($attrs['contact_information'] ?? null) ? $attrs['contact_information'] : [];
            $rows[] = array_merge($acc, [
                '_platform_id' => $id,
                '_date' => $attrs['created'] ?? $now,
                '_title' => (string) ($contact['organization_name'] ?? $id),
                '_timezone' => $attrs['timezone'] ?? 'UTC',
                '_currency' => $attrs['preferred_currency'] ?? null,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'title' => '_title',
                'name' => '_title',
                'category' => static fn (): string => AssetCategory::IDENTITY->value,
                'account_id' => static fn (): string => $accountId,
                'timezone' => '_timezone',
                'currency' => '_currency',
            ],
        ]);
    }

    /**
     * Converts Klaviyo broadcast campaigns (GET /api/campaigns) into ChanneledCampaign entities.
     */
    public static function campaigns(array $campaigns, string $accountId, string $channel = 'email'): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($campaigns as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $name = (string) ($attrs['name'] ?? $id);
            $date = $attrs['send_time'] ?? $attrs['scheduled_at'] ?? $attrs['created_at'] ?? $attrs['updated_at'] ?? $now;
            $rows[] = array_merge($item, [
                '_platform_id' => $id,
                '_date' => $date,
                '_name' => $name,
                '_status' => (string) ($attrs['status'] ?? 'draft'),
                '_type' => 'regular',
                '_message_channel' => $channel,
                '_data' => array_merge($item, [
                    'name' => $name,
                    'type' => 'regular',
                    'message_channel' => $channel,
                    'account_id' => $accountId,
                ]),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'name' => '_name',
                'title' => '_name',
                'channeledAccountId' => static fn (): string => $accountId,
                'category' => static fn (): string => AssetCategory::CAMPAIGN->value,
                'account_id' => static fn (): string => $accountId,
                'type' => '_type',
                'message_channel' => '_message_channel',
                'status' => '_status',
                'data' => '_data',
            ],
        ]);
    }

    /**
     * Converts Klaviyo automated flows (GET /api/flows) into ChanneledCampaign entities (type='automation').
     */
    public static function flows(array $flows, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($flows as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $name = (string) ($attrs['name'] ?? $id);
            $date = $attrs['created'] ?? $attrs['updated'] ?? $now;
            $rows[] = array_merge($item, [
                '_platform_id' => $id,
                '_date' => $date,
                '_name' => $name,
                '_status' => (string) ($attrs['status'] ?? 'draft'),
                '_trigger_type' => $attrs['trigger_type'] ?? null,
                '_type' => 'automation',
                '_data' => array_merge($item, [
                    'name' => $name,
                    'type' => 'automation',
                    'trigger_type' => $attrs['trigger_type'] ?? null,
                    'account_id' => $accountId,
                ]),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'name' => '_name',
                'title' => '_name',
                'channeledAccountId' => static fn (): string => $accountId,
                'category' => static fn (): string => AssetCategory::CAMPAIGN->value,
                'account_id' => static fn (): string => $accountId,
                'type' => '_type',
                'status' => '_status',
                'trigger_type' => '_trigger_type',
                'data' => '_data',
            ],
        ]);
    }

    /**
     * Converts Klaviyo campaign messages or flow messages into AssetCategory::UNIT entities.
     */
    public static function messages(
        array $messages,
        string $parentId,
        string $accountId,
        string $sourceType = 'campaign_message',
    ): ArrayCollection {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($messages as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $content = is_array($attrs['content'] ?? null) ? $attrs['content'] : [];
            $label = (string) ($attrs['label'] ?? $attrs['name'] ?? $content['subject'] ?? $id);
            $date = $attrs['created'] ?? $attrs['updated'] ?? $now;
            $rows[] = array_merge($item, [
                '_platform_id' => $id,
                '_date' => $date,
                '_label' => $label,
                '_subject' => (string) ($content['subject'] ?? ''),
                '_channel' => (string) ($attrs['channel'] ?? 'email'),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'category' => static fn (): string => AssetCategory::UNIT->value,
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
                'campaign_id' => static fn (): string => $parentId,
                'label' => '_label',
                'title' => '_label',
                'subject' => '_subject',
                'message_channel' => '_channel',
                'source_type' => static fn (): string => $sourceType,
            ],
        ]);
    }

    /**
     * Converts Klaviyo lists or segments (metadata only) into AssetCategory::GROUPING entities.
     */
    public static function lists(array $items, string $accountId, string $kind = 'list'): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $rows[] = array_merge($item, [
                '_platform_id' => $id,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['name'] ?? $id),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'category' => static fn (): string => AssetCategory::GROUPING->value,
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
                'title' => '_title',
                'kind' => static fn (): string => $kind,
            ],
        ]);
    }

    /**
     * Converts Klaviyo profiles (GET /api/profiles) into ChanneledCustomer entities with identity_hash.
     */
    public static function customers(array $profiles, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($profiles as $profile) {
            $id = (string) ($profile['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($profile['attributes'] ?? null) ? $profile['attributes'] : [];
            $email = strtolower(trim((string) ($attrs['email'] ?? '')));
            $identityHash = $email !== '' ? md5($email) : $id;

            $rows[] = array_merge($profile, [
                '_platform_id' => $id,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_email' => $email !== '' ? $email : null,
                '_identity_hash' => $identityHash,
                '_first_name' => $attrs['first_name'] ?? null,
                '_last_name' => $attrs['last_name'] ?? null,
                '_phone_number' => $attrs['phone_number'] ?? null,
                '_location' => is_array($attrs['location'] ?? null) ? $attrs['location'] : [],
                '_predictive_analytics' => is_array($attrs['predictive_analytics'] ?? null) ? $attrs['predictive_analytics'] : [],
                '_subscriptions' => is_array($attrs['subscriptions'] ?? null) ? $attrs['subscriptions'] : [],
                '_data' => array_merge($profile, [
                    'account_id' => $accountId,
                    'identity_hash' => $identityHash,
                ]),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'email' => '_email',
                'identity_hash' => '_identity_hash',
                'first_name' => '_first_name',
                'last_name' => '_last_name',
                'phone_number' => '_phone_number',
                'location' => '_location',
                'predictive_analytics' => '_predictive_analytics',
                'subscriptions' => '_subscriptions',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
                'data' => '_data',
            ],
        ]);
    }

    /**
     * Converts Klaviyo atomic events (e.g. Placed Order) into ChanneledEvent entities with identity_hash.
     */
    public static function events(
        array $events,
        array $includedProfiles,
        string $accountId,
        string $eventName = 'placed_order',
    ): ArrayCollection {
        $profileEmailMap = [];
        foreach ($includedProfiles as $inc) {
            if (($inc['type'] ?? '') === 'profile' && !empty($inc['id'])) {
                $email = strtolower(trim((string) ($inc['attributes']['email'] ?? '')));
                if ($email !== '') {
                    $profileEmailMap[(string) $inc['id']] = $email;
                }
            }
        }

        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($events as $event) {
            $id = (string) ($event['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $attrs = is_array($event['attributes'] ?? null) ? $event['attributes'] : [];
            $props = is_array($attrs['event_properties'] ?? null) ? $attrs['event_properties'] : [];
            $profileId = (string) ($event['relationships']['profile']['data']['id'] ?? '');
            $email = $profileEmailMap[$profileId]
                ?? strtolower(trim((string) ($props['$email'] ?? $props['email'] ?? '')));
            $identityHash = $email !== '' ? md5($email) : $profileId;
            $value = $props['$value'] ?? $props['value'] ?? null;

            $rows[] = array_merge($event, [
                '_platform_id' => $id,
                '_date' => $attrs['datetime'] ?? $attrs['timestamp'] ?? $now,
                '_name' => $eventName,
                '_action' => $eventName,
                '_identity_hash' => $identityHash,
                '_order_id' => isset($props['$event_id']) ? (string) $props['$event_id'] : (isset($props['OrderId']) ? (string) $props['OrderId'] : null),
                '_revenue' => is_numeric($value) ? (float) $value : null,
                '_currency' => $props['$currency_code'] ?? $props['Currency'] ?? null,
                '_attributed_message' => $props['$attributed_message'] ?? $props['$message'] ?? null,
                '_attributed_flow' => $props['$attributed_flow'] ?? $props['$flow'] ?? null,
                '_campaign_id' => $props['$attributed_message'] ?? $props['$attributed_flow'] ?? null,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'name' => '_name',
                'action' => '_action',
                'identity_hash' => '_identity_hash',
                'order_id' => '_order_id',
                'revenue' => '_revenue',
                'currency' => '_currency',
                'attributed_message' => '_attributed_message',
                'attributed_flow' => '_attributed_flow',
                'campaign_id' => '_campaign_id',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo catalog items into account-namespaced Product entities.
     */
    public static function products(array $items, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($items as $item) {
            $sourceId = (string) ($item['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $rows[] = array_merge($item, [
                '_commerce_id' => self::commerceId($accountId, 'item:' . $sourceId),
                '_source_id' => $sourceId,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['title'] ?? $sourceId),
                '_sku' => (string) ($attrs['external_id'] ?? $sourceId),
                '_price' => isset($attrs['price']) && is_numeric($attrs['price']) ? (float) $attrs['price'] : null,
                '_url' => $attrs['url'] ?? null,
                '_image_url' => $attrs['image_full_url'] ?? null,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_commerce_id',
            'date_field' => '_date',
            'mapping' => [
                'source_id' => '_source_id',
                'title' => '_title',
                'sku' => '_sku',
                'price' => '_price',
                'url' => '_url',
                'image_url' => '_image_url',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo catalog variants into account-namespaced ProductVariant entities.
     */
    public static function productVariants(array $variants, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($variants as $variant) {
            $sourceId = (string) ($variant['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($variant['attributes'] ?? null) ? $variant['attributes'] : [];
            $rows[] = array_merge($variant, [
                '_commerce_id' => self::commerceId($accountId, 'variant:' . $sourceId),
                '_source_id' => $sourceId,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['title'] ?? $sourceId),
                '_sku' => (string) ($attrs['sku'] ?? $attrs['external_id'] ?? $sourceId),
                '_price' => isset($attrs['price']) && is_numeric($attrs['price']) ? (float) $attrs['price'] : null,
                '_inventory_quantity' => isset($attrs['inventory_quantity']) && is_numeric($attrs['inventory_quantity'])
                    ? (int) $attrs['inventory_quantity']
                    : null,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_commerce_id',
            'date_field' => '_date',
            'mapping' => [
                'source_id' => '_source_id',
                'title' => '_title',
                'sku' => '_sku',
                'price' => '_price',
                'inventory_quantity' => '_inventory_quantity',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo catalog categories into account-namespaced ProductCategory entities.
     */
    public static function productCategories(array $categories, string $accountId): ArrayCollection
    {
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($categories as $category) {
            $sourceId = (string) ($category['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($category['attributes'] ?? null) ? $category['attributes'] : [];
            $rows[] = array_merge($category, [
                '_commerce_id' => self::commerceId($accountId, 'category:' . $sourceId),
                '_source_id' => $sourceId,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['name'] ?? $sourceId),
                '_external_id' => (string) ($attrs['external_id'] ?? $sourceId),
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_commerce_id',
            'date_field' => '_date',
            'mapping' => [
                'source_id' => '_source_id',
                'title' => '_title',
                'external_id' => '_external_id',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts a POST /api/metric-aggregates response into daily canonical metrics via UniversalMetricConverter.
     *
     * @param array<string, mixed> $response Full JSON:API response or attributes array
     * @param array<string, string> $measurementToMetricMap e.g. ['count' => 'opens_total', 'unique' => 'opens_unique']
     * @param array<int, string> $groupBy Requested Klaviyo `by` attributes in order
     */
    public static function metricAggregates(
        array $response,
        string $accountId,
        array $measurementToMetricMap,
        array $groupBy = [],
        ?string $currency = null,
    ): ArrayCollection {
        $attributes = is_array($response['data']['attributes'] ?? null)
            ? $response['data']['attributes']
            : $response;

        $dates = is_array($attributes['dates'] ?? null) ? $attributes['dates'] : [];
        $seriesList = is_array($attributes['data'] ?? null) ? $attributes['data'] : [];

        if ($dates === [] || $seriesList === [] || $measurementToMetricMap === []) {
            return new ArrayCollection();
        }

        $dimKeyMap = [
            '$message' => 'message_id',
            '$attributed_message' => 'message_id',
            '$attributed_flow' => 'flow_id',
            '$flow' => 'flow_id',
            '$attributed_channel' => 'message_channel',
            '$campaign_channel' => 'message_channel',
            '$flow_channel' => 'message_channel',
        ];

        $mappedDimKeys = [];
        foreach ($groupBy as $rawDim) {
            $mappedDimKeys[] = $dimKeyMap[$rawDim] ?? ltrim((string) $rawDim, '$');
        }

        $rows = [];
        foreach ($seriesList as $series) {
            $rawDims = is_array($series['dimensions'] ?? null) ? array_values($series['dimensions']) : [];
            $measurements = is_array($series['measurements'] ?? null) ? $series['measurements'] : [];

            $rowDims = [];
            foreach ($mappedDimKeys as $idx => $dimKey) {
                $val = (string) ($rawDims[$idx] ?? '');
                if ($val !== '') {
                    $rowDims[$dimKey] = $val;
                }
            }

            foreach ($dates as $dateIdx => $dateStr) {
                $row = array_merge($rowDims, [
                    'date' => substr((string) $dateStr, 0, 10),
                    'account_id' => $accountId,
                ]);
                if ($currency !== null && $currency !== '') {
                    $row['currency'] = $currency;
                }

                $hasValue = false;
                foreach (array_keys($measurementToMetricMap) as $measurementKey) {
                    $values = $measurements[$measurementKey] ?? null;
                    if (is_array($values) && array_key_exists($dateIdx, $values) && $values[$dateIdx] !== null) {
                        $row[$measurementKey] = is_numeric($values[$dateIdx]) ? (float) $values[$dateIdx] : 0.0;
                        $hasValue = true;
                    }
                }

                if ($hasValue) {
                    $rows[] = $row;
                }
            }
        }

        if ($rows === []) {
            return new ArrayCollection();
        }

        $dimensionKeys = array_values(array_unique($mappedDimKeys));
        if ($currency !== null && $currency !== '') {
            $dimensionKeys[] = 'currency';
        }

        return UniversalMetricConverter::convert($rows, [
            'channel' => 'klaviyo',
            'period' => 'daily',
            'platform_id_field' => 'account_id',
            'fallback_platform_id' => $accountId,
            'date_field' => 'date',
            'metrics' => $measurementToMetricMap,
            'dimensions' => $dimensionKeys,
            'context' => [
                'channeledAccountPlatformId' => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo Reporting API responses (campaign-values-reports, flow-values-reports, flow-series-reports)
     * into UniversalEntity snapshot rows.
     */
    public static function reportSnapshots(
        array $response,
        string $accountId,
        string $reportType,
        string $snapshotDate,
    ): ArrayCollection {
        $attributes = is_array($response['data']['attributes'] ?? null)
            ? $response['data']['attributes']
            : [];
        $results = is_array($attributes['results'] ?? null) ? $attributes['results'] : [];
        $dateTimes = is_array($attributes['date_times'] ?? null) ? $attributes['date_times'] : [];

        $rows = [];
        foreach ($results as $idx => $result) {
            if (!is_array($result)) {
                continue;
            }
            $groupings = is_array($result['groupings'] ?? null) ? $result['groupings'] : [];
            $statistics = is_array($result['statistics'] ?? null) ? $result['statistics'] : [];
            $entityKey = json_encode([$accountId, $reportType, $groupings, $snapshotDate, $idx], JSON_THROW_ON_ERROR);

            $rows[] = [
                '_platform_id' => hash('sha256', $entityKey),
                '_date' => $snapshotDate,
                '_report_type' => $reportType,
                '_groupings' => $groupings,
                '_statistics' => $statistics,
                '_date_times' => $dateTimes,
                '_campaign_id' => $groupings['campaign_id'] ?? $groupings['flow_id'] ?? null,
                '_message_id' => $groupings['campaign_message_id'] ?? $groupings['flow_message_id'] ?? null,
                '_send_channel' => $groupings['send_channel'] ?? null,
            ];
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'report_type' => '_report_type',
                'groupings' => '_groupings',
                'statistics' => '_statistics',
                'date_times' => '_date_times',
                'campaign_id' => '_campaign_id',
                'message_id' => '_message_id',
                'send_channel' => '_send_channel',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }
}
