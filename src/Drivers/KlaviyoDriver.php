<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoHubDriver\Drivers;

use Anibalealvarezs\ApiDriverCore\Classes\AggregationProfileTemplates;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\AggregationProfileProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\AuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\CanonicalMetricDictionaryProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\ChanneledAccountableInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\MultiAccountAuthProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\PreAggregationProviderInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\SeederInterface;
use Anibalealvarezs\ApiDriverCore\Interfaces\SyncDriverInterface;
use Anibalealvarezs\ApiDriverCore\Traits\SyncDriverTrait;
use Anibalealvarezs\KlaviyoApi\Enums\AggregatedMeasurement;
use Anibalealvarezs\KlaviyoApi\Enums\Interval;
use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use Anibalealvarezs\KlaviyoApi\Support\KlaviyoErrorClassifier;
use Anibalealvarezs\KlaviyoApi\Support\KlaviyoFilter;
use Anibalealvarezs\KlaviyoHubDriver\Auth\KlaviyoAuthProvider;
use Anibalealvarezs\KlaviyoHubDriver\Conversions\KlaviyoConvert;
use Anibalealvarezs\KlaviyoHubDriver\Services\KlaviyoResetService;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Helpers\Helpers;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

class KlaviyoDriver implements
    SyncDriverInterface,
    PreAggregationProviderInterface,
    AggregationProfileProviderInterface,
    CanonicalMetricDictionaryProviderInterface,
    ChanneledAccountableInterface,
    FunnelCapabilityProviderInterface
{
    use SyncDriverTrait;

    private ?AuthProviderInterface $authProvider = null;
    private ?LoggerInterface $logger = null;
    /** @var callable|null */
    private $dataProcessor = null;
    /** @var callable|null */
    private $apiFactory = null;

    /**
     * Track A daily metric-aggregate definitions keyed by Klaviyo metric name.
     *
     * @var array<string, array{measurements: array<int, AggregatedMeasurement>, map: array<string, string>, by: array<int, array<int, string>>}>
     */
    private const METRIC_AGGREGATE_SPECS = [
        'Received Email' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'sends'],
            'by' => [['$message']],
        ],
        'Opened Email' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::unique],
            'map' => ['count' => 'opens_total', 'unique' => 'opens_unique'],
            'by' => [['$message']],
        ],
        'Clicked Email' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::unique],
            'map' => ['count' => 'clicks_total', 'unique' => 'clicks_unique'],
            'by' => [['$message']],
        ],
        'Bounced Email' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'bounces_total'],
            'by' => [['$message']],
        ],
        'Unsubscribed from Email' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'unsubscribes'],
            'by' => [['$message']],
        ],
        'Marked Email as Spam' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'spam_complaints'],
            'by' => [['$message']],
        ],
        'Received SMS' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'sms_sends'],
            'by' => [['$message']],
        ],
        'Clicked SMS' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'sms_clicks'],
            'by' => [['$message']],
        ],
        'Failed to Deliver SMS' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'sms_failed'],
            'by' => [['$message']],
        ],
        'Unsubscribed from SMS' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'sms_unsubscribes'],
            'by' => [['$message']],
        ],
        'Subscribed to List' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'list_subscribes'],
            'by' => [['List']],
        ],
        'Unsubscribed from List' => [
            'measurements' => [AggregatedMeasurement::count],
            'map' => ['count' => 'list_unsubscribes'],
            'by' => [['List']],
        ],
        'Placed Order' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'orders', 'sum_value' => 'revenue'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
            'currency' => true,
        ],
        'Started Checkout' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'checkouts_started', 'sum_value' => 'checkout_value'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
            'currency' => true,
        ],
        'Added to Cart' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'add_to_carts', 'sum_value' => 'cart_value'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
            'currency' => true,
        ],
        'Refunded Order' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'refunds', 'sum_value' => 'refund_amount'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
            'currency' => true,
        ],
        'Cancelled Order' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'cancellations', 'sum_value' => 'cancelled_amount'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
            'currency' => true,
        ],
    ];

    /**
     * Secondary breakdown passes splitting opens (human vs Apple MPP proxy) and bounces (hard vs soft).
     *
     * @var array<string, array{by: array<int, string>, primary_dim: string, split_map: array<string, string>}>
     */
    private const SPLIT_AGGREGATE_SPECS = [
        'Opened Email' => [
            'by' => ['$message', 'Apple Privacy Open'],
            'primary_dim' => 'message_id',
            'split_map' => [
                'true' => 'opens_proxy',
                '1' => 'opens_proxy',
                'false' => 'opens_standard',
                '0' => 'opens_standard',
            ],
        ],
        'Bounced Email' => [
            'by' => ['$message', 'Bounce Type'],
            'primary_dim' => 'message_id',
            'split_map' => [
                'hard' => 'bounces_hard',
                'soft' => 'bounces_soft',
            ],
        ],
    ];

    private const REPORT_STATISTICS = [
        'recipients',
        'opens',
        'opens_unique',
        'clicks',
        'clicks_unique',
        'bounced',
        'unsubscribes',
        'conversions',
        'conversion_value',
    ];

    public function __construct(?AuthProviderInterface $authProvider = null, ?LoggerInterface $logger = null)
    {
        $this->authProvider = $authProvider;
        $this->logger = $logger;
    }

    public static function getCommonConfigKey(): ?string
    {
        return 'klaviyo';
    }

    public static function storeCredentials(array $credentials): void
    {
        $auth = new KlaviyoAuthProvider();
        $accounts = is_array($credentials['accounts'] ?? null) ? $credentials['accounts'] : [];
        foreach ($accounts as $accountId => $creds) {
            if (is_array($creds)) {
                $auth->storeAccountCredentials((string) $accountId, $creds);
            }
        }
    }

    public static function getPublicResources(): array
    {
        return ['metrics' => 'klaviyo_metrics'];
    }

    public static function getFunnelRoles(): array
    {
        return [FunnelRole::CRM_MESSAGING];
    }

    public static function getFunnelStageSignals(): array
    {
        return [
            FunnelStage::MOFU->value => [
                'metrics' => ['clicks_unique', 'clicks', 'opens'],
                'primary_metric' => 'clicks_unique',
            ],
            FunnelStage::BOFU->value => [
                'metrics' => ['orders'],
                'value_metrics' => ['revenue'],
                'attribution_type' => 'platform_attributed',
            ],
            FunnelStage::RETENTION->value => [
                'metrics' => ['sends', 'unsubscribes', 'opens', 'clicks'],
            ],
        ];
    }

    public static function supportsObjectiveSplitting(): bool
    {
        return false;
    }

    public static function getIdentityBridgeCapabilities(): array
    {
        return [
            'participates_in_journeys' => true,
            'identity_keys' => ['email_hash', 'utm_campaign'],
            'role' => 'touchpoint',
        ];
    }

    public static function getChannelLabel(): string
    {
        return 'Klaviyo';
    }

    public static function getProviderLabel(): string
    {
        return 'Klaviyo';
    }

    public static function getProviderName(): string
    {
        return 'klaviyo';
    }

    public static function getChannelIcon(): string
    {
        return 'K';
    }

    public static function getDefaultMaxWorkers(): int
    {
        return 1;
    }

    public static function getInstanceRules(): array
    {
        return [
            'history_months' => 6,
            'entities_sync' => 'entities',
            'metrics_sync' => true,
            'recent_cron_hour' => 10,
            'recent_cron_minute' => 0,
        ];
    }

    public static function getPlatformEntityIdField(): string
    {
        return 'platform_id';
    }

    public static function getAggregationProfiles(): array
    {
        return [
            AggregationProfileTemplates::flowCampaignProfile(
                channel: 'klaviyo',
                key: 'klaviyo_flow_campaign',
                label: 'Klaviyo Flow & Campaign Analysis'
            ),
        ];
    }

    public static function getCanonicalMetricDictionary(): array
    {
        return [
            'sends' => ['sends'],
            'opens' => ['opens_total'],
            'opens_unique' => ['opens_unique'],
            'opens_standard' => ['opens_standard'],
            'opens_proxy' => ['opens_proxy'],
            'clicks' => ['clicks_total'],
            'clicks_unique' => ['clicks_unique'],
            'bounces' => ['bounces_total'],
            'bounces_hard' => ['bounces_hard'],
            'bounces_soft' => ['bounces_soft'],
            'unsubscribes' => ['unsubscribes'],
            'spam_complaints' => ['spam_complaints'],
            'sms_sends' => ['sms_sends'],
            'sms_clicks' => ['sms_clicks'],
            'sms_failed' => ['sms_failed'],
            'sms_unsubscribes' => ['sms_unsubscribes'],
            'list_subscribes' => ['list_subscribes'],
            'list_unsubscribes' => ['list_unsubscribes'],
            'orders' => ['orders'],
            'orders_count' => ['orders_count'],
            'revenue' => ['revenue'],
            'total_revenue' => ['revenue'],
            'checkouts_started' => ['checkouts_started'],
            'checkout_value' => ['checkout_value'],
            'add_to_carts' => ['add_to_carts'],
            'cart_value' => ['cart_value'],
            'refunds' => ['refunds'],
            'refund_amount' => ['refund_amount'],
            'cancellations' => ['cancellations'],
            'cancelled_amount' => ['cancelled_amount'],
        ];
    }

    public static function getPreAggregationRules(): array
    {
        return [
            'placed_order_events' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'orders' => ['condition' => ['action' => 'placed_order'], 'reducer' => 'count'],
                    'revenue' => ['condition' => ['action' => 'placed_order'], 'field' => 'revenue', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'started_checkout_events' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'checkouts_started' => ['condition' => ['action' => 'started_checkout'], 'reducer' => 'count'],
                    'checkout_value' => ['condition' => ['action' => 'started_checkout'], 'field' => 'revenue', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'added_to_cart_events' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'add_to_carts' => ['condition' => ['action' => 'added_to_cart'], 'reducer' => 'count'],
                    'cart_value' => ['condition' => ['action' => 'added_to_cart'], 'field' => 'revenue', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'refunded_order_events' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'refunds' => ['condition' => ['action' => 'refunded_order'], 'reducer' => 'count'],
                    'refund_amount' => ['condition' => ['action' => 'refunded_order'], 'field' => 'revenue', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'cancelled_order_events' => [
                'source_entity' => 'channeled_events',
                'scope_field' => 'campaign_id',
                'metrics' => [
                    'cancellations' => ['condition' => ['action' => 'cancelled_order'], 'reducer' => 'count'],
                    'cancelled_amount' => ['condition' => ['action' => 'cancelled_order'], 'field' => 'revenue', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'timestamp',
                ],
            ],
            'store_conversions' => [
                'source_entity' => 'channeled_orders',
                'scope_field' => 'store_id',
                'identity_dimensions' => ['store_id' => 'store_platform_id', 'currency' => 'currency'],
                'identity_dimension_rules' => ['currency' => ['uppercase' => true, 'pattern' => '/^[A-Z]{3}$/D']],
                'account_platform_id_field' => 'account_id',
                'require_source_date' => true,
                'record_identity_field' => '_order_platform_id',
                'refresh_all_source_dates' => true,
                'required_fields' => ['total_amount'],
                'account_relationship' => [
                    'table' => 'channeled_stores',
                    'foreign_key' => 'channeled_store_id',
                    'account_column' => 'channeled_account_id',
                ],
                'metrics' => [
                    'orders_count' => ['field' => 'platform_id', 'reducer' => 'count_distinct'],
                    'revenue' => ['field' => 'total_amount', 'reducer' => 'sum'],
                ],
                'attribution' => [
                    'identity_field' => 'identity_hash',
                    'timestamp_field' => 'created_at',
                ],
            ],
        ];
    }

    public static function getDefaultAttributionWindowDays(): int
    {
        return 30;
    }

    public static function getEnvMapping(): array
    {
        return [
            'klaviyo' => [
                'KLAVIYO_TOKEN_PATH' => 'token_path',
            ],
        ];
    }

    public function getUpdatableCredentials(): array
    {
        return ['accounts'];
    }

    public static function getRoutes(): array
    {
        return [];
    }

    public static function getAssetPatterns(): array
    {
        return [
            'klaviyo_account' => [
                'prefix' => 'kv:account',
                'hostnames' => ['klaviyo.com'],
                'url_id_regex' => null,
            ],
        ];
    }

    public static function getPageTypes(): array
    {
        return [
            'klaviyo_account' => 'Klaviyo Account',
        ];
    }

    public static function getAccountTypes(): array
    {
        return [
            'klaviyo_account' => 'Klaviyo Account',
        ];
    }

    public static function getEntityPaths(): array
    {
        return [];
    }

    public static function getChanneledAccounts(array $asset): array
    {
        $platformId = self::getChanneledAccountPlatformId($asset);
        if ($platformId === '') {
            return [];
        }

        $platformCreatedAt = self::getChanneledAccountPlatformCreatedAt($asset);

        return [
            [
                'platformId' => $platformId,
                'platformCreatedAt' => $platformCreatedAt !== '' ? $platformCreatedAt : null,
                'name' => self::getChanneledAccountName($asset),
                'type' => self::getChanneledAccountType(),
                'enabled' => filter_var($asset['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                'data' => self::getChanneledAccountData($asset),
            ],
        ];
    }

    public static function getChanneledAccountPlatformId(array $asset, ?string $key = null): string
    {
        return (string) ($asset['platform_id'] ?? $asset['id'] ?? '');
    }

    public static function getChanneledAccountPlatformCreatedAt(array $asset, ?string $key = null): string
    {
        return (string) ($asset['created'] ?? $asset['platformCreatedAt'] ?? '');
    }

    public static function getChanneledAccountName(array $asset, ?string $key = null): string
    {
        return (string) ($asset['name'] ?? '');
    }

    public static function getChanneledAccountType(): string
    {
        return 'klaviyo_account';
    }

    public static function getChanneledAccountData(array $asset, ?string $key = null): array
    {
        return is_array($asset['data'] ?? null) ? $asset['data'] : [];
    }

    public function getChannel(): string
    {
        return 'klaviyo';
    }

    public function setAuthProvider(AuthProviderInterface $provider): void
    {
        $this->authProvider = $provider;
    }

    public function getAuthProvider(): ?AuthProviderInterface
    {
        return $this->authProvider;
    }

    public function setDataProcessor(callable $processor): void
    {
        $this->dataProcessor = $processor;
    }

    /**
     * Injects a custom KlaviyoApi factory fn(string $apiKey, string $accountId): KlaviyoApi (used in tests).
     */
    public function setApiFactory(?callable $factory): void
    {
        $this->apiFactory = $factory;
    }

    public function getApi(array $config = []): KlaviyoApi
    {
        $auth = $this->resolveAuthProvider();
        $accountId = (string) ($config['account_id'] ?? $auth->getActiveAccountId());
        $credentials = $auth instanceof MultiAccountAuthProviderInterface
            ? $auth->getCredentialsForAccount($accountId)
            : null;

        $apiKey = (string) ($credentials['api_key'] ?? ($credentials['access_token'] ?? $auth->getAccessToken()));
        if ($apiKey === '') {
            throw new Exception('Klaviyo credentials not configured.');
        }

        if ($this->apiFactory !== null) {
            return ($this->apiFactory)($apiKey, $accountId);
        }

        return new KlaviyoApi(apiKey: $apiKey, logger: $this->logger);
    }

    public function validateAuthentication(): array
    {
        $auth = $this->resolveAuthProvider();
        $accounts = $auth instanceof MultiAccountAuthProviderInterface ? $auth->getAccounts() : [];

        if ($accounts === []) {
            return [
                'success' => false,
                'message' => 'No Klaviyo accounts configured.',
                'details' => [],
            ];
        }

        $factory = $this->apiFactory !== null
            ? fn (string $apiKey): KlaviyoApi => ($this->apiFactory)($apiKey, '')
            : null;

        $report = $auth instanceof KlaviyoAuthProvider
            ? $auth->validateAuthentication($factory)
            : [];

        $allValid = $report !== [] && !in_array(false, array_column($report, 'valid'), true);

        return [
            'success' => $allValid,
            'message' => $allValid
                ? 'All Klaviyo accounts authenticated successfully.'
                : 'One or more Klaviyo accounts failed authentication.',
            'details' => $report,
        ];
    }

    public function fetchAvailableAssets(bool $throwOnError = false): array
    {
        $auth = $this->resolveAuthProvider();
        $accounts = $auth instanceof MultiAccountAuthProviderInterface ? $auth->getAccounts() : [];
        $assets = [];

        foreach ($accounts as $accountId => $acc) {
            if (empty($acc['is_valid'])) {
                continue;
            }
            try {
                $api = $this->getApi(['account_id' => $accountId]);
                $response = $api->getAccounts();
                foreach ($response['data'] ?? [] as $remoteAccount) {
                    $attrs = is_array($remoteAccount['attributes'] ?? null) ? $remoteAccount['attributes'] : [];
                    $contact = is_array($attrs['contact_information'] ?? null) ? $attrs['contact_information'] : [];
                    $remoteId = (string) ($remoteAccount['id'] ?? $accountId);
                    $assets[] = [
                        'account_id' => (string) $accountId,
                        'platform_id' => $remoteId,
                        'name' => (string) ($contact['organization_name'] ?? $acc['name'] ?? $remoteId),
                        'type' => 'klaviyo_account',
                        'timezone' => (string) ($attrs['timezone'] ?? 'UTC'),
                        'currency' => $attrs['preferred_currency'] ?? null,
                    ];
                }
            } catch (Exception $e) {
                if ($throwOnError) {
                    throw $e;
                }
            }
        }

        return $assets;
    }

    public function getConfigSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'enabled' => ['type' => 'boolean', 'default' => false],
                'cache_history_range' => ['type' => 'string', 'default' => '6 months'],
                'token_path' => ['type' => 'string'],
                'accounts' => ['type' => 'array'],
                'selected_accounts' => ['type' => 'array'],
                'sync_reporting_snapshots' => ['type' => 'boolean', 'default' => true],
                'preferred_integration' => ['type' => 'string', 'default' => null],
            ],
        ];
    }

    public function validateConfig(array $config): array
    {
        return $config;
    }

    /**
     * Supports both nested (`channels.klaviyo`) and flat config structures.
     * Unpacks `assets.accounts` into `selected_accounts` while preserving stored `accounts` credentials.
     */
    public function updateConfiguration(array $newData, array $currentConfig): array
    {
        $selectedAccounts = $newData['assets']['accounts'] ?? null;

        if ($selectedAccounts === [] && isset($newData['type']) && $newData['type'] !== 'global') {
            $this->logger?->warning('Received empty accounts payload for Klaviyo, skipping update to prevent wipe.');
            return $currentConfig;
        }

        $isNested = isset($currentConfig['channels']['klaviyo']);
        $targetConfig = $isNested ? $currentConfig['channels']['klaviyo'] : $currentConfig;
        $existingCredentials = $targetConfig['accounts'] ?? null;

        $merged = array_merge($targetConfig, $newData);

        // Preserve stored credential accounts unless explicitly provided in $newData['accounts']
        if ($existingCredentials !== null && !array_key_exists('accounts', $newData)) {
            $merged['accounts'] = $existingCredentials;
        } elseif (is_array($existingCredentials) && is_array($newData['accounts'] ?? null)) {
            $merged['accounts'] = array_replace_recursive($existingCredentials, $newData['accounts']);
        }

        if ($selectedAccounts !== null) {
            $merged['selected_accounts'] = $selectedAccounts;
        }
        unset($merged['assets']);

        if ($isNested) {
            $currentConfig['channels']['klaviyo'] = $merged;
            return $currentConfig;
        }

        return $merged;
    }

    public function prepareUiConfig(array $channelConfig): array
    {
        return [
            'enabled' => (bool) ($channelConfig['enabled'] ?? false),
            'selected_accounts' => $channelConfig['selected_accounts'] ?? [],
            'sync_reporting_snapshots' => (bool) ($channelConfig['sync_reporting_snapshots'] ?? true),
            'preferred_integration' => $channelConfig['preferred_integration'] ?? null,
        ];
    }

    public function syncEntities(array $config = [], ?callable $shouldContinue = null): Response
    {
        if (!$this->dataProcessor) {
            throw new Exception('DataProcessor not set for KlaviyoDriver');
        }

        $auth = $this->resolveAuthProvider();
        $accounts = $auth instanceof MultiAccountAuthProviderInterface ? $auth->getAccounts() : [];

        foreach ($accounts as $accountId => $accountDescriptor) {
            $this->assertShouldContinue($shouldContinue);
            $remoteHint = is_array($accountDescriptor) ? (string) ($accountDescriptor['remote_account_id'] ?? '') : '';
            if (
                empty($accountDescriptor['is_valid'])
                || !$this->matchesTargetAccount((string) $accountId, $remoteHint, $config)
                || !$this->accountEnabled((string) $accountId, $config, $remoteHint)
            ) {
                continue;
            }

            $api = $this->getApi(['account_id' => $accountId]);

            // 1. Account & synthetic Store entity (enables cross-channel store/order/product reconciliation)
            $accountsResp = $api->getAccounts();
            $accountData = is_array($accountsResp['data'] ?? null) ? $accountsResp['data'] : [];
            $firstAccount = is_array($accountData[0] ?? null) ? $accountData[0] : [];
            $remoteAccountId = (string) ($firstAccount['id'] ?? $accountId);
            $storePlatformId = KlaviyoConvert::storePlatformId($remoteAccountId);
            $accountCollection = KlaviyoConvert::accounts($accountData, $remoteAccountId);
            if ($accountCollection->count() > 0) {
                ($this->dataProcessor)($accountCollection, 'account');
            }
            $storeCollection = KlaviyoConvert::store($firstAccount, $remoteAccountId);
            if ($storeCollection->count() > 0) {
                ($this->dataProcessor)($storeCollection, 'store');
            }

            // 2. Omnichannel Campaigns + Campaign Messages (rev 2026-10-15 omits messages.channel filter)
            $this->assertShouldContinue($shouldContinue);
            $api->getAllCampaignsAndProcess(
                channel: null,
                callback: function (array $campaigns, array $included) use ($remoteAccountId): void {
                    $includedMessages = [];
                    foreach ($included as $inc) {
                        if (($inc['type'] ?? '') === 'campaign-message' && !empty($inc['id'])) {
                            $includedMessages[(string) $inc['id']] = $inc;
                        }
                    }

                    $campCollection = KlaviyoConvert::campaigns($campaigns, $remoteAccountId, 'email');
                    if ($campCollection->count() > 0) {
                        ($this->dataProcessor)($campCollection, 'campaign');
                    }

                    foreach ($campaigns as $campaign) {
                        $campaignId = (string) ($campaign['id'] ?? '');
                        $msgRefs = $campaign['relationships']['campaign-messages']['data'] ?? [];
                        $msgs = [];
                        foreach ($msgRefs as $ref) {
                            $mid = (string) ($ref['id'] ?? '');
                            if ($mid !== '' && isset($includedMessages[$mid])) {
                                $msgs[] = $includedMessages[$mid];
                            }
                        }
                        if ($campaignId !== '' && $msgs !== []) {
                            $msgCollection = KlaviyoConvert::messages($msgs, $campaignId, $remoteAccountId, 'campaign_message');
                            if ($msgCollection->count() > 0) {
                                ($this->dataProcessor)($msgCollection, 'unit');
                            }
                        }
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 3. Flows + Flow Actions + Flow Messages
            $this->assertShouldContinue($shouldContinue);
            $api->getAllFlowsAndProcess(
                callback: function (array $flows) use ($api, $remoteAccountId, $shouldContinue): void {
                    $flowCollection = KlaviyoConvert::flows($flows, $remoteAccountId);
                    if ($flowCollection->count() > 0) {
                        ($this->dataProcessor)($flowCollection, 'campaign');
                    }

                    foreach ($flows as $flow) {
                        $flowId = (string) ($flow['id'] ?? '');
                        if ($flowId === '') {
                            continue;
                        }
                        $api->getAllFlowActionsAndProcess(
                            flowId: $flowId,
                            callback: function (array $actions) use ($api, $flowId, $remoteAccountId, $shouldContinue): void {
                                foreach ($actions as $action) {
                                    $actionId = (string) ($action['id'] ?? '');
                                    if ($actionId === '') {
                                        continue;
                                    }
                                    $api->getAllFlowMessagesAndProcess(
                                        flowActionId: $actionId,
                                        callback: function (array $messages) use ($flowId, $remoteAccountId): void {
                                            $msgCollection = KlaviyoConvert::messages($messages, $flowId, $remoteAccountId, 'flow_message');
                                            if ($msgCollection->count() > 0) {
                                                ($this->dataProcessor)($msgCollection, 'unit');
                                            }
                                        },
                                        shouldContinue: $shouldContinue,
                                    );
                                }
                            },
                            shouldContinue: $shouldContinue,
                        );
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 4. Lists & Segments (metadata only)
            $this->assertShouldContinue($shouldContinue);
            $api->getAllListsAndProcess(
                callback: function (array $lists) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::lists($lists, $remoteAccountId, 'list');
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'list');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            $this->assertShouldContinue($shouldContinue);
            $api->getAllSegmentsAndProcess(
                callback: function (array $segments) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::lists($segments, $remoteAccountId, 'segment');
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'list');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 5. Catalog (collect variants via include=item AND catalog-items?include=variants so variants always link)
            $this->assertShouldContinue($shouldContinue);
            $variantsByItem = [];
            $variantsById = [];
            $api->getAllCatalogVariantsAndProcess(
                callback: function (array $variants) use (&$variantsByItem, &$variantsById): void {
                    foreach ($variants as $variant) {
                        $varId = (string) ($variant['id'] ?? '');
                        if ($varId !== '') {
                            $variantsById[$varId] = $variant;
                        }
                        $parentItemId = (string) ($variant['relationships']['item']['data']['id'] ?? '');
                        if ($parentItemId !== '') {
                            $variantsByItem[$parentItemId][$varId !== '' ? $varId : count($variantsByItem[$parentItemId] ?? [])] = $variant;
                        }
                    }
                },
                shouldContinue: $shouldContinue,
            );

            $this->assertShouldContinue($shouldContinue);
            $catalogDomains = [];
            $itemCallback = function (array $items, array $included = []) use ($remoteAccountId, $storePlatformId, &$variantsByItem, &$variantsById, &$catalogDomains): void {
                foreach ($included as $inc) {
                    if (($inc['type'] ?? '') === 'catalog-variant' && !empty($inc['id'])) {
                        $variantsById[(string) $inc['id']] = $inc;
                    }
                }
                foreach ($items as $item) {
                    $itemId = (string) ($item['id'] ?? '');
                    $host = KlaviyoConvert::extractHost(isset($item['attributes']['url']) ? (string) $item['attributes']['url'] : null);
                    if ($host !== null) {
                        $catalogDomains[$host] = $host;
                    }
                    $relVariants = $item['relationships']['variants']['data'] ?? [];
                    if ($itemId !== '' && is_array($relVariants)) {
                        foreach ($relVariants as $ref) {
                            $vId = (string) ($ref['id'] ?? '');
                            if ($vId !== '' && isset($variantsById[$vId])) {
                                $variantsByItem[$itemId][$vId] = $variantsById[$vId];
                            }
                        }
                    }
                }
                $normalizedVariantsByItem = [];
                foreach ($variantsByItem as $itemId => $vList) {
                    $normalizedVariantsByItem[$itemId] = array_values($vList);
                }
                $collection = KlaviyoConvert::products($items, $remoteAccountId, $storePlatformId, $normalizedVariantsByItem);
                if ($collection->count() > 0) {
                    ($this->dataProcessor)($collection, 'product');
                }
            };

            $itemRef = new \ReflectionMethod($api, 'getAllCatalogItemsAndProcess');
            if ($itemRef->getNumberOfParameters() >= 5) {
                $api->getAllCatalogItemsAndProcess(
                    callback: $itemCallback,
                    shouldContinue: $shouldContinue,
                    include: ['variants'],
                );
            } else {
                $api->getAllCatalogItemsAndProcess(
                    callback: $itemCallback,
                    shouldContinue: $shouldContinue,
                );
            }

            if ($catalogDomains !== []) {
                $enrichedStore = KlaviyoConvert::store($firstAccount, $remoteAccountId, null, array_values($catalogDomains));
                if ($enrichedStore->count() > 0) {
                    ($this->dataProcessor)($enrichedStore, 'store');
                }
            }

            $this->assertShouldContinue($shouldContinue);
            $api->getAllCatalogCategoriesAndProcess(
                callback: function (array $categories) use ($remoteAccountId, $storePlatformId): void {
                    $collection = KlaviyoConvert::productCategories($categories, $remoteAccountId, $storePlatformId);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'product_category');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 6. Profiles -> ChanneledCustomer (with identity_hash & store link)
            $this->assertShouldContinue($shouldContinue);
            $api->getAllProfilesAndProcess(
                callback: function (array $profiles) use ($remoteAccountId, $storePlatformId): void {
                    $collection = KlaviyoConvert::customers($profiles, $remoteAccountId, $storePlatformId);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'customer');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 7. Reporting API snapshots (budget <= 10 calls/account/day; skip gracefully on quota)
            $channelConfig = $config['channels']['klaviyo'] ?? $config;
            $syncSnapshots = filter_var($channelConfig['sync_reporting_snapshots'] ?? true, FILTER_VALIDATE_BOOLEAN);
            if ($syncSnapshots) {
                $this->syncReportingSnapshots($api, $remoteAccountId, $channelConfig, $shouldContinue);
            }
        }

        return new Response(
            json_encode(['status' => 'success', 'message' => 'Klaviyo entities synced']),
            200,
            ['Content-Type' => 'application/json']
        );
    }

    public function sync(
        DateTime $startDate,
        DateTime $endDate,
        array $config = [],
        ?callable $shouldContinue = null,
        ?callable $identityMapper = null
    ): Response {
        if (!$this->dataProcessor) {
            throw new Exception('DataProcessor not set for KlaviyoDriver');
        }

        if (($config['entity'] ?? null) === 'entities') {
            return $this->syncEntities($config, $shouldContinue);
        }

        $auth = $this->resolveAuthProvider();
        $accounts = $auth instanceof MultiAccountAuthProviderInterface ? $auth->getAccounts() : [];
        $channelConfig = $config['channels']['klaviyo'] ?? $config;
        $preferredIntegration = isset($channelConfig['preferred_integration']) && is_string($channelConfig['preferred_integration'])
            ? $channelConfig['preferred_integration']
            : null;

        $chunks = $this->chunkDateRange($startDate, $endDate, 365);

        foreach ($accounts as $accountId => $accountDescriptor) {
            $this->assertShouldContinue($shouldContinue);
            $remoteHint = is_array($accountDescriptor) ? (string) ($accountDescriptor['remote_account_id'] ?? '') : '';
            if (
                empty($accountDescriptor['is_valid'])
                || !$this->matchesTargetAccount((string) $accountId, $remoteHint, $config)
                || !$this->accountEnabled((string) $accountId, $config, $remoteHint)
            ) {
                continue;
            }

            $api = $this->getApi(['account_id' => $accountId]);
            $accountsResp = $api->getAccounts();
            $firstAccount = $accountsResp['data'][0] ?? [];
            $remoteAccountId = (string) ($firstAccount['id'] ?? $accountId);
            $timezone = (string) ($firstAccount['attributes']['timezone'] ?? 'UTC');
            $currency = isset($firstAccount['attributes']['preferred_currency'])
                ? (string) $firstAccount['attributes']['preferred_currency']
                : null;

            $metricIdGroups = $this->resolveMetricIdGroups(
                $api,
                array_keys(self::METRIC_AGGREGATE_SPECS),
                $preferredIntegration
            );

            // Track A: Daily Metric Aggregates (chunked <= 365 days)
            foreach ($chunks as [$chunkStart, $chunkEnd]) {
                $this->assertShouldContinue($shouldContinue);
                $dateFilters = [
                    KlaviyoFilter::greaterOrEqual('datetime', $chunkStart),
                    KlaviyoFilter::lessThan('datetime', $chunkEnd),
                ];

                foreach (self::METRIC_AGGREGATE_SPECS as $metricName => $spec) {
                    $resolvedIds = $metricIdGroups[$metricName] ?? [];
                    if ($resolvedIds === []) {
                        continue;
                    }

                    $useCurrency = !empty($spec['currency']);
                    foreach ($spec['by'] as $groupBy) {
                        $this->assertShouldContinue($shouldContinue);

                        if (count($resolvedIds) === 1) {
                            $api->getAllMetricAggregatesAndProcess(
                                metricId: $resolvedIds[0],
                                measurements: $spec['measurements'],
                                interval: Interval::day,
                                filter: $dateFilters,
                                callback: function (array $page) use ($remoteAccountId, $spec, $groupBy, $currency, $useCurrency): void {
                                    $collection = KlaviyoConvert::metricAggregates(
                                        response: $page,
                                        accountId: $remoteAccountId,
                                        measurementToMetricMap: $spec['map'],
                                        groupBy: $groupBy,
                                        currency: $useCurrency ? $currency : null,
                                    );
                                    if ($collection->count() > 0) {
                                        ($this->dataProcessor)($collection, 'metric');
                                    }
                                },
                                by: $groupBy,
                                timezone: $timezone,
                                shouldContinue: $shouldContinue,
                            );
                        } else {
                            // Multiple integrations share this metric name (e.g. WooCommerce + API):
                            // sum daily measurements per (date, dimensions) before emitting so rows never overwrite.
                            $collectedPages = [];
                            foreach ($resolvedIds as $metricId) {
                                $this->assertShouldContinue($shouldContinue);
                                $api->getAllMetricAggregatesAndProcess(
                                    metricId: $metricId,
                                    measurements: $spec['measurements'],
                                    interval: Interval::day,
                                    filter: $dateFilters,
                                    callback: static function (array $page) use (&$collectedPages): void {
                                        $collectedPages[] = $page;
                                    },
                                    by: $groupBy,
                                    timezone: $timezone,
                                    shouldContinue: $shouldContinue,
                                );
                            }
                            $merged = $this->mergeMetricAggregatePages($collectedPages);
                            if ($merged !== []) {
                                $collection = KlaviyoConvert::metricAggregates(
                                    response: $merged,
                                    accountId: $remoteAccountId,
                                    measurementToMetricMap: $spec['map'],
                                    groupBy: $groupBy,
                                    currency: $useCurrency ? $currency : null,
                                );
                                if ($collection->count() > 0) {
                                    ($this->dataProcessor)($collection, 'metric');
                                }
                            }
                        }
                    }

                    // Secondary split breakdown passes (Apple MPP proxy opens, hard/soft bounces)
                    if (isset(self::SPLIT_AGGREGATE_SPECS[$metricName])) {
                        $splitSpec = self::SPLIT_AGGREGATE_SPECS[$metricName];
                        $this->assertShouldContinue($shouldContinue);
                        try {
                            $api->getAllMetricAggregatesAndProcess(
                                metricId: $resolvedIds[0],
                                measurements: [AggregatedMeasurement::count],
                                interval: Interval::day,
                                filter: $dateFilters,
                                callback: function (array $page) use ($remoteAccountId, $splitSpec): void {
                                    $collection = KlaviyoConvert::splitMetricAggregates(
                                        response: $page,
                                        accountId: $remoteAccountId,
                                        primaryDimKey: $splitSpec['primary_dim'],
                                        splitValueToMetricMap: $splitSpec['split_map'],
                                    );
                                    if ($collection->count() > 0) {
                                        ($this->dataProcessor)($collection, 'metric');
                                    }
                                },
                                by: $splitSpec['by'],
                                timezone: $timezone,
                                shouldContinue: $shouldContinue,
                            );
                        } catch (\Throwable $e) {
                            $this->logger?->warning("Skipping Klaviyo {$metricName} split breakdown: " . $e->getMessage());
                        }
                    }
                }
            }

            // Track B: Atomic Placed Order events -> ChanneledEvent + ChanneledOrder (reconciled via CommerceProcessor)
            $placedOrderMetricIds = $metricIdGroups['Placed Order'] ?? [];
            foreach ($placedOrderMetricIds as $placedOrderMetricId) {
                $this->assertShouldContinue($shouldContinue);
                $storePlatformId = KlaviyoConvert::storePlatformId($remoteAccountId);
                $eventDomains = [];
                $startUtc = DateTimeImmutable::createFromInterface($startDate)->setTimezone(new DateTimeZone('UTC'));
                $endUtc = DateTimeImmutable::createFromInterface($endDate)->setTimezone(new DateTimeZone('UTC'));
                $api->getAllEventsAndProcess(
                    callback: function (array $events, array $included) use ($remoteAccountId, $storePlatformId, $currency, $firstAccount, &$eventDomains): void {
                        foreach ($events as $ev) {
                            $props = is_array($ev['attributes']['event_properties'] ?? null) ? $ev['attributes']['event_properties'] : [];
                            $extra = is_array($props['$extra'] ?? null) ? $props['$extra'] : [];
                            $candidates = [
                                $extra['order_status_url'] ?? null,
                                $extra['landing_site'] ?? null,
                                $props['Website'] ?? null,
                                $props['Items'][0]['ProductURL'] ?? null,
                            ];
                            foreach ($candidates as $urlCandidate) {
                                $host = KlaviyoConvert::extractHost(is_string($urlCandidate) ? $urlCandidate : null);
                                if ($host !== null) {
                                    $eventDomains[$host] = $host;
                                }
                            }
                        }

                        if ($eventDomains !== []) {
                            $storeColl = KlaviyoConvert::store($firstAccount, $remoteAccountId, null, array_values($eventDomains));
                            if ($storeColl->count() > 0) {
                                ($this->dataProcessor)($storeColl, 'store');
                            }
                        }

                        $collection = KlaviyoConvert::events($events, $included, $remoteAccountId, 'placed_order');
                        if ($collection->count() > 0) {
                            ($this->dataProcessor)($collection, 'event');
                        }

                        $priceRuleCollection = KlaviyoConvert::priceRulesFromEvents($events, $remoteAccountId, $storePlatformId);
                        if ($priceRuleCollection->count() > 0) {
                            ($this->dataProcessor)($priceRuleCollection, 'price_rule');
                        }

                        $orderCollection = KlaviyoConvert::ordersFromEvents($events, $included, $remoteAccountId, $storePlatformId, $currency);
                        if ($orderCollection->count() > 0) {
                            ($this->dataProcessor)($orderCollection, 'order');
                        }
                    },
                    filter: [
                        KlaviyoFilter::equals('metric_id', $placedOrderMetricId),
                        KlaviyoFilter::greaterOrEqual('datetime', $startUtc),
                        KlaviyoFilter::lessThan('datetime', $endUtc),
                    ],
                    include: ['profile'],
                    shouldContinue: $shouldContinue,
                );
            }

            // Track B2: Started Checkout / Added to Cart events -> ChanneledEvent + ChanneledCart
            foreach (['Started Checkout' => 'started_checkout', 'Added to Cart' => 'added_to_cart'] as $cartMetricName => $eventKey) {
                foreach ($metricIdGroups[$cartMetricName] ?? [] as $cartMetricId) {
                    $this->assertShouldContinue($shouldContinue);
                    $storePlatformId = KlaviyoConvert::storePlatformId($remoteAccountId);
                    $startUtc = DateTimeImmutable::createFromInterface($startDate)->setTimezone(new DateTimeZone('UTC'));
                    $endUtc = DateTimeImmutable::createFromInterface($endDate)->setTimezone(new DateTimeZone('UTC'));
                    $api->getAllEventsAndProcess(
                        callback: function (array $events, array $included) use ($remoteAccountId, $storePlatformId, $currency, $eventKey): void {
                            $eventCollection = KlaviyoConvert::events($events, $included, $remoteAccountId, $eventKey);
                            if ($eventCollection->count() > 0) {
                                ($this->dataProcessor)($eventCollection, 'event');
                            }

                            $cartCollection = KlaviyoConvert::cartsFromEvents($events, $included, $remoteAccountId, $storePlatformId, $currency);
                            if ($cartCollection->count() > 0) {
                                ($this->dataProcessor)($cartCollection, 'cart');
                            }
                        },
                        filter: [
                            KlaviyoFilter::equals('metric_id', $cartMetricId),
                            KlaviyoFilter::greaterOrEqual('datetime', $startUtc),
                            KlaviyoFilter::lessThan('datetime', $endUtc),
                        ],
                        include: ['profile'],
                        shouldContinue: $shouldContinue,
                    );
                }
            }

            // Track B3: Refunded Order / Cancelled Order atomic events -> ChanneledEvent
            foreach (['Refunded Order' => 'refunded_order', 'Cancelled Order' => 'cancelled_order'] as $adjMetricName => $eventKey) {
                foreach ($metricIdGroups[$adjMetricName] ?? [] as $adjMetricId) {
                    $this->assertShouldContinue($shouldContinue);
                    $startUtc = DateTimeImmutable::createFromInterface($startDate)->setTimezone(new DateTimeZone('UTC'));
                    $endUtc = DateTimeImmutable::createFromInterface($endDate)->setTimezone(new DateTimeZone('UTC'));
                    $api->getAllEventsAndProcess(
                        callback: function (array $events, array $included) use ($remoteAccountId, $eventKey): void {
                            $eventCollection = KlaviyoConvert::events($events, $included, $remoteAccountId, $eventKey);
                            if ($eventCollection->count() > 0) {
                                ($this->dataProcessor)($eventCollection, 'event');
                            }
                        },
                        filter: [
                            KlaviyoFilter::equals('metric_id', $adjMetricId),
                            KlaviyoFilter::greaterOrEqual('datetime', $startUtc),
                            KlaviyoFilter::lessThan('datetime', $endUtc),
                        ],
                        include: ['profile'],
                        shouldContinue: $shouldContinue,
                    );
                }
            }
        }

        return new Response(
            json_encode(['status' => 'success', 'message' => 'Klaviyo metrics and events synced']),
            200,
            ['Content-Type' => 'application/json']
        );
    }

    public function seedDemoData(SeederInterface $seeder, array $config = []): void
    {
        // Implemented via SeedKlaviyoMetricsCommand in Stage 3 (apis-hub)
    }

    public function boot(): void
    {
    }

    public function initializeEntities(array $config = []): array
    {
        return ['initialized' => 0, 'skipped' => 0];
    }

    public function reset(string $mode = 'all', array $config = []): array
    {
        $manager = $config['manager'] ?? Helpers::getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new Exception('EntityManagerInterface required for KlaviyoDriver reset.');
        }

        $resetter = new KlaviyoResetService($manager);

        return $resetter->reset($this->getChannel(), $mode);
    }

    public function getDateFilterMapping(): array
    {
        return [
            'start' => 'createdAtMin',
            'end' => 'createdAtMax',
        ];
    }

    private function syncReportingSnapshots(
        KlaviyoApi $api,
        string $accountId,
        array $channelConfig,
        ?callable $shouldContinue,
    ): void {
        $preferredIntegration = isset($channelConfig['preferred_integration']) && is_string($channelConfig['preferred_integration'])
            ? $channelConfig['preferred_integration']
            : null;
        $metricGroups = $this->resolveMetricIdGroups($api, ['Placed Order'], $preferredIntegration);
        $conversionMetricIds = $metricGroups['Placed Order'] ?? [];

        if ($conversionMetricIds === []) {
            return;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $snapshotDate = $now->format('Y-m-d');
        $timeframe30d = [
            'start' => $now->sub(new DateInterval('P30D'))->format('Y-m-d\TH:i:s\Z'),
            'end' => $now->format('Y-m-d\TH:i:s\Z'),
        ];

        foreach ($conversionMetricIds as $conversionMetricId) {
            $calls = [
                ['campaign_values_email', fn (): array => $api->getCampaignValuesReport(
                    self::REPORT_STATISTICS,
                    $timeframe30d,
                    $conversionMetricId,
                    KlaviyoFilter::equals('send_channel', 'email')
                )],
                ['campaign_values_sms', fn (): array => $api->getCampaignValuesReport(
                    self::REPORT_STATISTICS,
                    $timeframe30d,
                    $conversionMetricId,
                    KlaviyoFilter::equals('send_channel', 'sms')
                )],
                ['flow_values', fn (): array => $api->getFlowValuesReport(
                    self::REPORT_STATISTICS,
                    $timeframe30d,
                    $conversionMetricId
                )],
                ['flow_series_daily', fn (): array => $api->getFlowSeriesReport(
                    self::REPORT_STATISTICS,
                    $timeframe30d,
                    'daily',
                    $conversionMetricId
                )],
            ];

            $succeeded = false;
            foreach ($calls as [$reportType, $invoke]) {
                $this->assertShouldContinue($shouldContinue);
                try {
                    $response = $invoke();
                    $succeeded = true;
                    $collection = KlaviyoConvert::reportSnapshots($response, $accountId, $reportType, $snapshotDate);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'report_snapshot');
                    }
                } catch (Exception $e) {
                    $classification = KlaviyoErrorClassifier::classify($e);
                    if ($classification['category'] === 'quota') {
                        $this->logger?->warning("Klaviyo Reporting API skipped during {$reportType} (quota): " . $e->getMessage());
                        return;
                    }
                    if ($classification['category'] === 'fatal_request') {
                        $this->logger?->warning("Klaviyo Reporting API rejected conversion_metric_id={$conversionMetricId} during {$reportType}: " . $e->getMessage());
                        break;
                    }
                    throw $e;
                }
            }

            if ($succeeded) {
                return;
            }
        }
    }

    /**
     * Resolves all matching metric IDs per name (uses resolveAllMetricIds when available on the SDK).
     *
     * @param array<int, string> $names
     * @return array<string, array<int, string>>
     */
    private function resolveMetricIdGroups(KlaviyoApi $api, array $names, ?string $preferredIntegration): array
    {
        $normalizedPreferred = $preferredIntegration !== null ? strtolower(trim($preferredIntegration)) : '';
        $effectivePreferred = ($normalizedPreferred !== '' && $normalizedPreferred !== 'all')
            ? $normalizedPreferred
            : null;

        if (method_exists($api, 'resolveAllMetricIds')) {
            return $api->resolveAllMetricIds($names, $effectivePreferred);
        }

        $wanted = array_values(array_unique(array_filter($names, static fn ($n): bool => is_string($n) && $n !== '')));
        if ($wanted === []) {
            return [];
        }

        $wantedLookup = array_fill_keys($wanted, true);
        $allByName = [];
        $preferredByName = [];

        $api->getAllMetricsAndProcess(
            callback: static function (array $items) use ($wantedLookup, $effectivePreferred, &$allByName, &$preferredByName): void {
                foreach ($items as $metric) {
                    $id = (string) ($metric['id'] ?? '');
                    $attributes = is_array($metric['attributes'] ?? null) ? $metric['attributes'] : [];
                    $name = (string) ($attributes['name'] ?? '');

                    if ($id === '' || $name === '' || !isset($wantedLookup[$name])) {
                        continue;
                    }

                    $allByName[$name][$id] = $id;

                    if ($effectivePreferred !== null) {
                        $integration = is_array($attributes['integration'] ?? null) ? $attributes['integration'] : [];
                        $integrationName = strtolower(trim((string) ($integration['name'] ?? '')));
                        $integrationKey = strtolower(trim((string) ($integration['key'] ?? '')));

                        if ($integrationName === $effectivePreferred || $integrationKey === $effectivePreferred) {
                            $preferredByName[$name][$id] = $id;
                        }
                    }
                }
            }
        );

        $resolved = [];
        foreach ($allByName as $name => $idsMap) {
            if (!empty($preferredByName[$name])) {
                $resolved[$name] = array_values($preferredByName[$name]);
            } else {
                $resolved[$name] = array_values($idsMap);
            }
        }

        return $resolved;
    }

    /**
     * Sums multiple metric-aggregate responses across metric IDs by (dimensions, date) so
     * multi-integration metrics (e.g. Placed Order from WooCommerce + API) combine additively.
     *
     * @param array<int, array<string, mixed>> $pages
     * @return array<string, mixed>
     */
    private function mergeMetricAggregatePages(array $pages): array
    {
        $dateSet = [];
        $buckets = [];

        foreach ($pages as $page) {
            $attrs = is_array($page['data']['attributes'] ?? null) ? $page['data']['attributes'] : $page;
            $dates = is_array($attrs['dates'] ?? null) ? $attrs['dates'] : [];
            $seriesList = is_array($attrs['data'] ?? null) ? $attrs['data'] : [];

            foreach ($dates as $d) {
                $day = substr((string) $d, 0, 10);
                if ($day !== '') {
                    $dateSet[$day] = $day;
                }
            }

            foreach ($seriesList as $series) {
                $dims = is_array($series['dimensions'] ?? null) ? array_values($series['dimensions']) : [];
                $dimKey = json_encode($dims, JSON_THROW_ON_ERROR);
                if (!isset($buckets[$dimKey])) {
                    $buckets[$dimKey] = ['dimensions' => $dims, 'measurements' => []];
                }

                $measurements = is_array($series['measurements'] ?? null) ? $series['measurements'] : [];
                foreach ($measurements as $mKey => $values) {
                    if (!is_array($values)) {
                        continue;
                    }
                    foreach ($dates as $idx => $d) {
                        $day = substr((string) $d, 0, 10);
                        if ($day === '' || !array_key_exists($idx, $values) || $values[$idx] === null) {
                            continue;
                        }
                        $prev = $buckets[$dimKey]['measurements'][$mKey][$day] ?? 0.0;
                        $buckets[$dimKey]['measurements'][$mKey][$day] = $prev + (is_numeric($values[$idx]) ? (float) $values[$idx] : 0.0);
                    }
                }
            }
        }

        if ($dateSet === [] || $buckets === []) {
            return [];
        }

        ksort($dateSet);
        $sortedDates = array_values($dateSet);
        $mergedSeries = [];

        foreach ($buckets as $bucket) {
            $outMeasurements = [];
            foreach ($bucket['measurements'] as $mKey => $dayMap) {
                $arr = [];
                foreach ($sortedDates as $day) {
                    $arr[] = $dayMap[$day] ?? 0.0;
                }
                $outMeasurements[$mKey] = $arr;
            }
            $mergedSeries[] = [
                'dimensions' => $bucket['dimensions'],
                'measurements' => $outMeasurements,
            ];
        }

        return [
            'data' => [
                'type' => 'metric-aggregate',
                'attributes' => [
                    'dates' => $sortedDates,
                    'data' => $mergedSeries,
                ],
            ],
        ];
    }

    /**
     * Splits [startDate, endDate] into chunks of at most $maxDays days.
     *
     * @return array<int, array{0: DateTimeImmutable, 1: DateTimeImmutable}>
     */
    private function chunkDateRange(DateTime $startDate, DateTime $endDate, int $maxDays = 365): array
    {
        $cursor = DateTimeImmutable::createFromInterface($startDate)->setTimezone(new DateTimeZone('UTC'));
        $end = DateTimeImmutable::createFromInterface($endDate)->setTimezone(new DateTimeZone('UTC'));

        if ($cursor >= $end) {
            return [[$cursor, $end]];
        }

        $chunks = [];
        $step = new DateInterval('P' . $maxDays . 'D');
        while ($cursor < $end) {
            $next = $cursor->add($step);
            if ($next > $end) {
                $next = $end;
            }
            $chunks[] = [$cursor, $next];
            $cursor = $next;
        }

        return $chunks;
    }

    private function resolveAuthProvider(): AuthProviderInterface
    {
        if ($this->authProvider === null) {
            $this->authProvider = new KlaviyoAuthProvider();
        }

        return $this->authProvider;
    }

    private function normalizeAccountIdentifier(string $id): string
    {
        $trimmed = trim($id);

        return str_starts_with($trimmed, 'kv_') ? substr($trimmed, 3) : $trimmed;
    }

    private function matchesTargetAccount(string $accountId, string $remoteAccountId, array $config): bool
    {
        $target = trim((string) ($config['account_id'] ?? ''));
        if ($target === '') {
            return true;
        }

        $normalizedTarget = $this->normalizeAccountIdentifier($target);
        $candidates = array_filter([
            $accountId,
            $this->normalizeAccountIdentifier($accountId),
            $remoteAccountId,
            $remoteAccountId !== '' ? $this->normalizeAccountIdentifier($remoteAccountId) : '',
        ]);

        return in_array($target, $candidates, true) || in_array($normalizedTarget, $candidates, true);
    }

    private function accountEnabled(string $accountId, array $config, string $remoteAccountId = ''): bool
    {
        $channel = $config['channels']['klaviyo'] ?? $config;
        $normalizedId = $this->normalizeAccountIdentifier($accountId);
        $candidateIds = array_values(array_unique(array_filter([
            $accountId,
            $normalizedId,
            $remoteAccountId,
            $remoteAccountId !== '' ? $this->normalizeAccountIdentifier($remoteAccountId) : '',
        ])));

        foreach ($candidateIds as $candidate) {
            if (filter_var($channel['sync_paused_assets'][$candidate] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return false;
            }
        }

        if (!array_key_exists('selected_accounts', $channel) || !is_array($channel['selected_accounts'])) {
            return true;
        }

        foreach ($channel['selected_accounts'] as $selected) {
            if (is_array($selected)) {
                $selectedIds = array_filter([
                    (string) ($selected['id'] ?? ''),
                    (string) ($selected['platform_id'] ?? ''),
                    (string) ($selected['account_id'] ?? ''),
                ]);
                $matched = false;
                foreach ($selectedIds as $selId) {
                    if (in_array($selId, $candidateIds, true) || in_array($this->normalizeAccountIdentifier($selId), $candidateIds, true)) {
                        $matched = true;
                        break;
                    }
                }
                if ($matched) {
                    return filter_var($selected['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN);
                }
            } else {
                $selId = (string) $selected;
                if (in_array($selId, $candidateIds, true) || in_array($this->normalizeAccountIdentifier($selId), $candidateIds, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function assertShouldContinue(?callable $shouldContinue): void
    {
        if ($shouldContinue !== null && !$shouldContinue()) {
            throw new Exception('Sync aborted by orchestrator.');
        }
    }
}
