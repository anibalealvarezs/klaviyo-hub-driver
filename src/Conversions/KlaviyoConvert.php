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

    public static function storePlatformId(string $accountId, string $storeKey = 'default'): string
    {
        return self::commerceId($accountId, 'store:' . $storeKey);
    }

    public static function extractHost(?string $url): ?string
    {
        if (!is_string($url) || trim($url) === '') {
            return null;
        }
        $trimmed = trim($url);
        if (!str_contains($trimmed, '://')) {
            $trimmed = 'https://' . $trimmed;
        }
        $host = parse_url($trimmed, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? strtolower(rtrim($host, '.')) : null;
    }

    /**
     * Synthesizes a ChanneledStore entity for a Klaviyo account so CommerceProcessor
     * can unify stores, orders, products, categories, and customers across channels by domain.
     *
     * @param array<int, string> $extraDomains
     */
    public static function store(
        array $accountData,
        string $accountId,
        ?string $domain = null,
        array $extraDomains = [],
    ): ArrayCollection {
        $attrs = is_array($accountData['attributes'] ?? null) ? $accountData['attributes'] : [];
        $contact = is_array($attrs['contact_information'] ?? null) ? $attrs['contact_information'] : [];
        $websiteHost = self::extractHost(isset($contact['website_url']) ? (string) $contact['website_url'] : null);
        $primaryDomain = self::extractHost($domain) ?? $websiteHost;
        $matchDomains = array_values(array_unique(array_filter(array_map(
            static fn ($d) => self::extractHost(is_string($d) ? $d : null),
            array_merge([$websiteHost, $primaryDomain], $extraDomains)
        ))));

        $storePlatformId = self::storePlatformId($accountId);
        $name = (string) ($contact['organization_name'] ?? $accountId);
        $currency = !empty($attrs['preferred_currency']) ? (string) $attrs['preferred_currency'] : null;

        $rows = [[
            '_store_platform_id' => $storePlatformId,
            '_date' => $attrs['created'] ?? date('Y-m-d H:i:s'),
            'id' => $storePlatformId,
            'name' => $name,
            'owner_platform_id' => $accountId,
            'account_id' => $accountId,
            'domain' => $primaryDomain,
            'match_domains' => $matchDomains,
            'currency_code' => $currency,
            'platform' => 'klaviyo',
        ]];

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_store_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'title' => 'name',
                'name' => 'name',
                'category' => static fn (): string => AssetCategory::RESOURCE->value,
                'owner_platform_id' => static fn (): string => $accountId,
                'account_id' => static fn (): string => $accountId,
                'domain' => 'domain',
                'match_domains' => 'match_domains',
                'currency_code' => 'currency_code',
                'platform' => 'platform',
            ],
        ]);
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
    public static function customers(array $profiles, string $accountId, ?string $storePlatformId = null): ArrayCollection
    {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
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
                'store_platform_id' => $resolvedStoreId,
                '_data' => array_merge($profile, [
                    'account_id' => $accountId,
                    'identity_hash' => $identityHash,
                    'store_platform_id' => $resolvedStoreId,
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
                'storePlatformId' => 'store_platform_id',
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
     * Converts Klaviyo Placed Order events into ChanneledOrder entities linked to the
     * account's synthetic store so CommerceProcessor reconciles them with Shopify/canonical orders.
     */
    public static function ordersFromEvents(
        array $events,
        array $includedProfiles,
        string $accountId,
        ?string $storePlatformId = null,
        ?string $storeCurrency = null,
    ): ArrayCollection {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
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
            $eventId = (string) ($event['id'] ?? '');
            if ($eventId === '') {
                continue;
            }
            $attrs = is_array($event['attributes'] ?? null) ? $event['attributes'] : [];
            $props = is_array($attrs['event_properties'] ?? null) ? $attrs['event_properties'] : [];
            $extra = is_array($props['$extra'] ?? null) ? $props['$extra'] : [];

            $sourceOrderId = trim((string) (
                $props['$event_id']
                ?? $props['OrderId']
                ?? $extra['id']
                ?? $eventId
            ));
            if ($sourceOrderId === '') {
                continue;
            }

            $profileId = (string) ($event['relationships']['profile']['data']['id'] ?? '');
            $email = $profileEmailMap[$profileId]
                ?? strtolower(trim((string) ($props['$email'] ?? $props['email'] ?? $extra['email'] ?? '')));
            $identityHash = $email !== '' ? md5($email) : $profileId;
            $value = $props['$value'] ?? $props['value'] ?? $extra['total_price'] ?? null;
            $currency = $props['$currency_code'] ?? $props['Currency'] ?? $extra['currency'] ?? $storeCurrency;

            $rawLines = is_array($extra['line_items'] ?? null)
                ? $extra['line_items']
                : (is_array($props['line_items'] ?? null)
                    ? $props['line_items']
                    : (is_array($props['Items'] ?? null) ? $props['Items'] : []));
            $scopedLines = [];
            foreach ($rawLines as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $rawProdId = (string) ($line['product_id'] ?? $line['ProductID'] ?? '');
                $rawVarId = (string) ($line['variant_id'] ?? $line['VariantID'] ?? '');
                $scopedLines[] = [
                    'product_id' => $rawProdId !== '' ? self::commerceId($accountId, 'item:' . $rawProdId) : null,
                    'variant_id' => $rawVarId !== '' ? self::commerceId($accountId, 'variant:' . $rawVarId) : null,
                    'sku' => $line['sku'] ?? $line['SKU'] ?? null,
                    'title' => $line['title'] ?? $line['name'] ?? $line['ProductName'] ?? null,
                    'quantity' => isset($line['quantity']) && is_numeric($line['quantity'])
                        ? (int) $line['quantity']
                        : (isset($line['Quantity']) && is_numeric($line['Quantity']) ? (int) $line['Quantity'] : 1),
                    'price' => isset($line['price']) && is_numeric($line['price'])
                        ? (float) $line['price']
                        : (isset($line['ItemPrice']) && is_numeric($line['ItemPrice']) ? (float) $line['ItemPrice'] : null),
                ];
            }

            // Fallback: single-item top-level properties (ProductID / VariantID / SKU / ProductName)
            if ($scopedLines === [] && (!empty($props['ProductID']) || !empty($props['SKU']))) {
                $rawProdId = (string) ($props['ProductID'] ?? '');
                $rawVarId = (string) ($props['VariantID'] ?? '');
                $qty = isset($props['Quantity']) && is_numeric($props['Quantity']) ? (int) $props['Quantity'] : 1;
                $unitPrice = isset($props['ItemPrice']) && is_numeric($props['ItemPrice'])
                    ? (float) $props['ItemPrice']
                    : (is_numeric($value) && $qty > 0 ? round((float) $value / $qty, 2) : null);
                $scopedLines[] = [
                    'product_id' => $rawProdId !== '' ? self::commerceId($accountId, 'item:' . $rawProdId) : null,
                    'variant_id' => $rawVarId !== '' ? self::commerceId($accountId, 'variant:' . $rawVarId) : null,
                    'sku' => isset($props['SKU']) ? (string) $props['SKU'] : null,
                    'title' => isset($props['ProductName']) ? (string) $props['ProductName'] : null,
                    'quantity' => $qty,
                    'price' => $unitPrice,
                ];
            }

            $discountCodes = [];
            if (!empty($props['Discount Code']) && is_string($props['Discount Code'])) {
                $discountCodes[] = trim($props['Discount Code']);
            }
            if (is_array($extra['discount_codes'] ?? null)) {
                foreach ($extra['discount_codes'] as $dc) {
                    $code = is_array($dc) ? ($dc['code'] ?? null) : (is_string($dc) ? $dc : null);
                    if (is_string($code) && trim($code) !== '') {
                        $discountCodes[] = trim($code);
                    }
                }
            }

            $promos = array_map(
                static fn (string $code): array => ['code' => $code],
                array_values(array_unique($discountCodes))
            );

            $orderDate = $attrs['datetime'] ?? $attrs['timestamp'] ?? $now;
            $totalAmount = is_numeric($value) ? round((float) $value, 2) : null;
            $rawDiscount = $props['Discount Value'] ?? $props['Discount Amount'] ?? $props['total_discounts'] ?? $extra['total_discounts'] ?? null;
            $discountAmount = is_numeric($rawDiscount) ? round(abs((float) $rawDiscount), 2) : 0.0;
            $rawSubtotal = $props['Subtotal'] ?? $props['subtotal_price'] ?? $extra['subtotal_price'] ?? null;
            $subtotalAmount = is_numeric($rawSubtotal)
                ? round((float) $rawSubtotal, 2)
                : ($totalAmount !== null ? round($totalAmount + $discountAmount, 2) : null);
            $resolvedCurrency = is_string($currency) && $currency !== '' ? $currency : null;
            $financialStatus = is_string($extra['financial_status'] ?? null)
                ? strtolower(trim($extra['financial_status']))
                : (is_string($props['financial_status'] ?? null)
                    ? strtolower(trim($props['financial_status']))
                    : 'paid');

            $rows[] = array_merge($event, [
                '_order_platform_id' => self::commerceId($accountId, 'order:' . $sourceOrderId),
                '_date' => $orderDate,
                'source_order_id' => $sourceOrderId,
                'store_platform_id' => $resolvedStoreId,
                'account_id' => $accountId,
                'promos' => $promos,
                'total_amount' => $totalAmount,
                'order_total' => $totalAmount,
                'subtotal_amount' => $subtotalAmount,
                'discounts_amount' => $discountAmount,
                'total_discounts' => $discountAmount,
                'currency' => $resolvedCurrency,
                'currency_code' => $resolvedCurrency,
                'financial_status' => $financialStatus,
                'status' => $financialStatus,
                'processed_at_foreign' => $orderDate,
                'updated_at_foreign' => $orderDate,
                'lines' => $scopedLines,
                '_customer' => ($profileId !== '' || $email !== '') ? (object) [
                    'id' => $profileId !== '' ? $profileId : null,
                    'email' => $email !== '' ? $email : null,
                ] : null,
                '_lines' => $scopedLines,
                '_discount_codes' => array_values(array_unique($discountCodes)),
                '_total_amount' => $totalAmount,
                '_currency' => $resolvedCurrency,
                '_financial_status' => $financialStatus,
                '_campaign_id' => $props['$attributed_message'] ?? $props['$attributed_flow'] ?? null,
                '_identity_hash' => $identityHash,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_order_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'customer' => '_customer',
                'lineItems' => '_lines',
                'discountCodes' => '_discount_codes',
                'storePlatformId' => 'store_platform_id',
                'source_order_id' => 'source_order_id',
                'account_id' => static fn (): string => $accountId,
                'campaign_id' => '_campaign_id',
                'total_amount' => '_total_amount',
                'currency' => '_currency',
                'financial_status' => '_financial_status',
                'identity_hash' => '_identity_hash',
            ],
        ]);
    }

    /**
     * Converts discount codes observed on Placed Order events into PriceRule + Discount records
     * so CommerceProcessor creates price_rules, channeled_price_rules, discounts, and channeled_discounts
     * and links them on channeled_order_channeled_discounts.
     */
    public static function priceRulesFromEvents(
        array $events,
        string $accountId,
        ?string $storePlatformId = null,
    ): ArrayCollection {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
        $now = date('Y-m-d H:i:s');
        $seen = [];
        $rows = [];

        foreach ($events as $event) {
            $attrs = is_array($event['attributes'] ?? null) ? $event['attributes'] : [];
            $props = is_array($attrs['event_properties'] ?? null) ? $attrs['event_properties'] : [];
            $extra = is_array($props['$extra'] ?? null) ? $props['$extra'] : [];
            $date = $attrs['datetime'] ?? $attrs['timestamp'] ?? $now;

            $codes = [];
            if (!empty($props['Discount Code']) && is_string($props['Discount Code'])) {
                $codes[] = trim($props['Discount Code']);
            }
            if (is_array($extra['discount_codes'] ?? null)) {
                foreach ($extra['discount_codes'] as $dc) {
                    $code = is_array($dc) ? ($dc['code'] ?? null) : (is_string($dc) ? $dc : null);
                    if (is_string($code) && trim($code) !== '') {
                        $codes[] = trim($code);
                    }
                }
            }

            foreach (array_unique($codes) as $code) {
                $normKey = strtolower($code);
                if (isset($seen[$normKey])) {
                    continue;
                }
                $seen[$normKey] = true;
                $identity = self::commerceId($accountId, 'discount:' . $code);
                $rows[] = [
                    '_rule_platform_id' => self::commerceId($accountId, 'price_rule:' . $code),
                    '_date' => $date,
                    'store_platform_id' => $resolvedStoreId,
                    'account_id' => $accountId,
                    'title' => $code,
                    'codes' => [[
                        'identity' => $identity,
                        'code' => $code,
                        'created_at_foreign' => $date,
                    ]],
                ];
            }
        }

        if ($rows === []) {
            return new ArrayCollection();
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_rule_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'storePlatformId' => 'store_platform_id',
                'title' => 'title',
                'codes' => 'codes',
                'account_id' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo Started Checkout / Added to Cart events into ChanneledCart entities.
     */
    public static function cartsFromEvents(
        array $events,
        array $includedProfiles,
        string $accountId,
        ?string $storePlatformId = null,
        ?string $storeCurrency = null,
    ): ArrayCollection {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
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
            $eventId = (string) ($event['id'] ?? '');
            if ($eventId === '') {
                continue;
            }
            $attrs = is_array($event['attributes'] ?? null) ? $event['attributes'] : [];
            $props = is_array($attrs['event_properties'] ?? null) ? $attrs['event_properties'] : [];
            $extra = is_array($props['$extra'] ?? null) ? $props['$extra'] : [];

            $sourceCartId = trim((string) (
                $props['$event_id']
                ?? $extra['token']
                ?? $extra['checkout_id']
                ?? $eventId
            ));
            if ($sourceCartId === '') {
                continue;
            }

            $profileId = (string) ($event['relationships']['profile']['data']['id'] ?? '');
            $email = $profileEmailMap[$profileId]
                ?? strtolower(trim((string) ($props['$email'] ?? $props['email'] ?? $extra['email'] ?? '')));
            $value = $props['$value'] ?? $props['value'] ?? $extra['total_price'] ?? null;
            $currency = $props['$currency_code'] ?? $props['Currency'] ?? $extra['currency'] ?? $storeCurrency;

            $rows[] = array_merge($event, [
                '_cart_platform_id' => self::commerceId($accountId, 'cart:' . $sourceCartId),
                '_date' => $attrs['datetime'] ?? $attrs['timestamp'] ?? $now,
                'source_cart_id' => $sourceCartId,
                'store_platform_id' => $resolvedStoreId,
                'account_id' => $accountId,
                'email' => $email !== '' ? $email : null,
                'identity_hash' => $email !== '' ? md5($email) : $profileId,
                'checkout_url' => $extra['checkout_url'] ?? $props['CheckoutURL'] ?? null,
                'order_total' => is_numeric($value) ? (float) $value : null,
                'currency_code' => is_string($currency) && $currency !== '' ? $currency : null,
            ]);
        }

        if ($rows === []) {
            return new ArrayCollection();
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_cart_platform_id',
            'date_field' => '_date',
            'mapping' => [
                'storePlatformId' => 'store_platform_id',
                'source_cart_id' => 'source_cart_id',
                'account_id' => static fn (): string => $accountId,
                'email' => 'email',
                'identity_hash' => 'identity_hash',
                'checkout_url' => 'checkout_url',
                'order_total' => 'order_total',
                'currency_code' => 'currency_code',
            ],
        ]);
    }

    /**
     * Converts Klaviyo catalog items into account-namespaced Product entities,
     * nesting variants, categories, and vendor so ProductProcessor persists all of them atomically.
     *
     * @param array<string, array<int, array<string, mixed>>> $variantsByItem
     */
    public static function products(
        array $items,
        string $accountId,
        ?string $storePlatformId = null,
        array $variantsByItem = [],
    ): ArrayCollection {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($items as $item) {
            $sourceId = (string) ($item['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($item['attributes'] ?? null) ? $item['attributes'] : [];
            $customMeta = is_array($attrs['custom_metadata'] ?? null) ? $attrs['custom_metadata'] : [];
            $externalId = (string) ($attrs['external_id'] ?? $sourceId);

            // Build nested variant objects expected by ProductProcessor::processProducts()
            $nestedVariants = [];
            foreach ($variantsByItem[$sourceId] ?? [] as $variant) {
                $vSourceId = (string) ($variant['id'] ?? '');
                if ($vSourceId === '') {
                    continue;
                }
                $vAttrs = is_array($variant['attributes'] ?? null) ? $variant['attributes'] : [];
                $vExternalId = (string) ($vAttrs['external_id'] ?? $vSourceId);
                $vStatus = array_key_exists('published', $vAttrs)
                    ? ($vAttrs['published'] ? 'active' : 'draft')
                    : 'active';
                $nestedVariants[] = (object) [
                    'platformId' => self::commerceId($accountId, 'variant:' . $vExternalId),
                    'sku' => (string) ($vAttrs['sku'] ?? $vExternalId),
                    'platformCreatedAt' => $vAttrs['created'] ?? $vAttrs['updated'] ?? $now,
                    'data' => array_merge($variant, [
                        'source_id' => $vExternalId,
                        'store_platform_id' => $resolvedStoreId,
                        'account_id' => $accountId,
                        'title' => (string) ($vAttrs['title'] ?? $vSourceId),
                        'name' => (string) ($vAttrs['title'] ?? $vSourceId),
                        'sku' => (string) ($vAttrs['sku'] ?? $vExternalId),
                        'status' => $vStatus,
                        'price' => isset($vAttrs['price']) && is_numeric($vAttrs['price']) ? (float) $vAttrs['price'] : null,
                        'inventory_quantity' => isset($vAttrs['inventory_quantity']) && is_numeric($vAttrs['inventory_quantity'])
                            ? (int) $vAttrs['inventory_quantity']
                            : null,
                        'url' => $vAttrs['url'] ?? null,
                        'image_url' => !empty($vAttrs['image_full_url']) ? $vAttrs['image_full_url'] : null,
                        'updated_at_foreign' => $vAttrs['updated'] ?? $vAttrs['created'] ?? null,
                    ]),
                ];
            }

            // Build nested category references from item relationships so ProductProcessor links pivots
            $nestedCategories = [];
            $catRefs = $item['relationships']['categories']['data'] ?? [];
            foreach (is_array($catRefs) ? $catRefs : [] as $catRef) {
                $catId = (string) ($catRef['id'] ?? '');
                if ($catId === '') {
                    continue;
                }
                $nestedCategories[] = (object) [
                    'platformId' => self::commerceId($accountId, 'category:' . $catId),
                    'isSmartCollection' => false,
                    'platformCreatedAt' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                    'data' => [
                        'id' => $catId,
                        'source_id' => $catId,
                        'store_platform_id' => $resolvedStoreId,
                        'account_id' => $accountId,
                    ],
                ];
            }

            $vendor = $customMeta['vendor'] ?? $customMeta['brand'] ?? $attrs['vendor'] ?? null;
            $resolvedVendor = is_string($vendor) && trim($vendor) !== '' ? trim($vendor) : null;
            $productTitle = (string) ($attrs['title'] ?? $sourceId);
            $productPrice = isset($attrs['price']) && is_numeric($attrs['price']) ? (float) $attrs['price'] : null;
            $productStatus = array_key_exists('published', $attrs)
                ? ($attrs['published'] ? 'active' : 'draft')
                : 'active';
            $productImageUrl = !empty($attrs['image_full_url']) ? (string) $attrs['image_full_url'] : null;
            $primarySku = $nestedVariants[0]->sku ?? $externalId;

            $rows[] = array_merge($item, [
                '_commerce_id' => self::commerceId($accountId, 'item:' . $externalId),
                '_source_id' => $externalId,
                'source_id' => $externalId,
                'source_product_id' => $externalId,
                'store_platform_id' => $resolvedStoreId,
                'account_id' => $accountId,
                'title' => $productTitle,
                'name' => $productTitle,
                'sku' => $primarySku,
                'price' => $productPrice,
                'status' => $productStatus,
                'url' => $attrs['url'] ?? null,
                'image_url' => $productImageUrl,
                'vendor' => $resolvedVendor,
                'updated_at_foreign' => $attrs['updated'] ?? $attrs['created'] ?? null,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => $productTitle,
                '_sku' => $primarySku,
                '_price' => $productPrice,
                '_url' => $attrs['url'] ?? null,
                '_image_url' => $productImageUrl,
                '_vendor' => $resolvedVendor,
                '_variants' => $nestedVariants,
                '_categories' => $nestedCategories,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_commerce_id',
            'date_field' => '_date',
            'mapping' => [
                'source_id' => '_source_id',
                'storePlatformId' => 'store_platform_id',
                'title' => '_title',
                'sku' => '_sku',
                'price' => '_price',
                'url' => '_url',
                'image_url' => '_image_url',
                'vendor' => '_vendor',
                'variants' => '_variants',
                'categories' => '_categories',
                'account_id' => static fn (): string => $accountId,
                'channeledAccountId' => static fn (): string => $accountId,
            ],
        ]);
    }

    /**
     * Converts Klaviyo catalog variants into account-namespaced ProductVariant entities.
     */
    public static function productVariants(array $variants, string $accountId, ?string $storePlatformId = null): ArrayCollection
    {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($variants as $variant) {
            $sourceId = (string) ($variant['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($variant['attributes'] ?? null) ? $variant['attributes'] : [];
            $externalId = (string) ($attrs['external_id'] ?? $sourceId);
            $rows[] = array_merge($variant, [
                '_commerce_id' => self::commerceId($accountId, 'variant:' . $externalId),
                '_source_id' => $externalId,
                'source_id' => $externalId,
                'store_platform_id' => $resolvedStoreId,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['title'] ?? $sourceId),
                '_sku' => (string) ($attrs['sku'] ?? $externalId),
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
                'storePlatformId' => 'store_platform_id',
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
    public static function productCategories(array $categories, string $accountId, ?string $storePlatformId = null): ArrayCollection
    {
        $resolvedStoreId = $storePlatformId ?? self::storePlatformId($accountId);
        $now = date('Y-m-d H:i:s');
        $rows = [];
        foreach ($categories as $category) {
            $sourceId = (string) ($category['id'] ?? '');
            if ($sourceId === '') {
                continue;
            }
            $attrs = is_array($category['attributes'] ?? null) ? $category['attributes'] : [];
            $externalId = (string) ($attrs['external_id'] ?? $sourceId);
            $rows[] = array_merge($category, [
                '_commerce_id' => self::commerceId($accountId, 'category:' . $externalId),
                '_source_id' => $externalId,
                'source_id' => $externalId,
                'store_platform_id' => $resolvedStoreId,
                '_date' => $attrs['created'] ?? $attrs['updated'] ?? $now,
                '_title' => (string) ($attrs['name'] ?? $sourceId),
                '_external_id' => $externalId,
            ]);
        }

        return UniversalEntityConverter::convert($rows, [
            'channel' => 'klaviyo',
            'platform_id_field' => '_commerce_id',
            'date_field' => '_date',
            'mapping' => [
                'source_id' => '_source_id',
                'storePlatformId' => 'store_platform_id',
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
            'List' => 'list_id',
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
     * Converts a 2-dimension POST /api/metric-aggregates response where the second dimension
     * splits a single counter into distinct canonical metrics (e.g. Apple Privacy Open -> opens_proxy/opens_standard,
     * Bounce Type -> bounces_hard/bounces_soft) without double-counting the parent total.
     *
     * @param array<string, mixed> $response
     * @param array<string, string> $splitValueToMetricMap Lowercased dimension value -> canonical metric name
     */
    public static function splitMetricAggregates(
        array $response,
        string $accountId,
        string $primaryDimKey,
        array $splitValueToMetricMap,
        string $measurementKey = 'count',
    ): ArrayCollection {
        $attributes = is_array($response['data']['attributes'] ?? null)
            ? $response['data']['attributes']
            : $response;

        $dates = is_array($attributes['dates'] ?? null) ? $attributes['dates'] : [];
        $seriesList = is_array($attributes['data'] ?? null) ? $attributes['data'] : [];

        if ($dates === [] || $seriesList === [] || $splitValueToMetricMap === []) {
            return new ArrayCollection();
        }

        $rowsByKey = [];
        $usedMetrics = [];

        foreach ($seriesList as $series) {
            $rawDims = is_array($series['dimensions'] ?? null) ? array_values($series['dimensions']) : [];
            $primaryVal = (string) ($rawDims[0] ?? '');
            $splitVal = strtolower(trim((string) ($rawDims[1] ?? '')));
            $targetMetric = $splitValueToMetricMap[$splitVal] ?? null;
            if ($targetMetric === null) {
                continue;
            }

            $values = $series['measurements'][$measurementKey] ?? null;
            if (!is_array($values)) {
                continue;
            }

            foreach ($dates as $dateIdx => $dateStr) {
                if (!array_key_exists($dateIdx, $values) || $values[$dateIdx] === null) {
                    continue;
                }
                $date = substr((string) $dateStr, 0, 10);
                $rowKey = $date . '|' . $primaryVal;
                if (!isset($rowsByKey[$rowKey])) {
                    $rowsByKey[$rowKey] = [
                        'date' => $date,
                        'account_id' => $accountId,
                    ];
                    if ($primaryVal !== '') {
                        $rowsByKey[$rowKey][$primaryDimKey] = $primaryVal;
                    }
                }
                $rowsByKey[$rowKey][$targetMetric] = ($rowsByKey[$rowKey][$targetMetric] ?? 0.0)
                    + (is_numeric($values[$dateIdx]) ? (float) $values[$dateIdx] : 0.0);
                $usedMetrics[$targetMetric] = $targetMetric;
            }
        }

        if ($rowsByKey === [] || $usedMetrics === []) {
            return new ArrayCollection();
        }

        return UniversalMetricConverter::convert(array_values($rowsByKey), [
            'channel' => 'klaviyo',
            'period' => 'daily',
            'platform_id_field' => 'account_id',
            'fallback_platform_id' => $accountId,
            'date_field' => 'date',
            'metrics' => $usedMetrics,
            'dimensions' => [$primaryDimKey],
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
