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
        'Placed Order' => [
            'measurements' => [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            'map' => ['count' => 'orders', 'sum_value' => 'revenue'],
            'by' => [['$attributed_message'], ['$attributed_flow']],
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
            'clicks' => ['clicks_total'],
            'bounces' => ['bounces_total'],
            'unsubscribes' => ['unsubscribes'],
            'orders' => ['orders'],
            'revenue' => ['revenue'],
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

            // 1. Account entity
            $accountsResp = $api->getAccounts();
            $accountData = is_array($accountsResp['data'] ?? null) ? $accountsResp['data'] : [];
            $remoteAccountId = (string) ($accountData[0]['id'] ?? $accountId);
            $accountCollection = KlaviyoConvert::accounts($accountData, $remoteAccountId);
            if ($accountCollection->count() > 0) {
                ($this->dataProcessor)($accountCollection, 'account');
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

            // 5. Catalog (synced by default, mirroring Mailchimp commerce module)
            $this->assertShouldContinue($shouldContinue);
            $api->getAllCatalogItemsAndProcess(
                callback: function (array $items) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::products($items, $remoteAccountId);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'product');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            $this->assertShouldContinue($shouldContinue);
            $api->getAllCatalogVariantsAndProcess(
                callback: function (array $variants) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::productVariants($variants, $remoteAccountId);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'product_variant');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            $this->assertShouldContinue($shouldContinue);
            $api->getAllCatalogCategoriesAndProcess(
                callback: function (array $categories) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::productCategories($categories, $remoteAccountId);
                    if ($collection->count() > 0) {
                        ($this->dataProcessor)($collection, 'product_category');
                    }
                },
                shouldContinue: $shouldContinue,
            );

            // 6. Profiles -> ChanneledCustomer (with identity_hash)
            $this->assertShouldContinue($shouldContinue);
            $api->getAllProfilesAndProcess(
                callback: function (array $profiles) use ($remoteAccountId): void {
                    $collection = KlaviyoConvert::customers($profiles, $remoteAccountId);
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

            $metricIds = $api->resolveMetricIds(array_keys(self::METRIC_AGGREGATE_SPECS), $preferredIntegration);

            // Track A: Daily Metric Aggregates (chunked <= 365 days)
            foreach ($chunks as [$chunkStart, $chunkEnd]) {
                $this->assertShouldContinue($shouldContinue);
                $dateFilters = [
                    KlaviyoFilter::greaterOrEqual('datetime', $chunkStart),
                    KlaviyoFilter::lessThan('datetime', $chunkEnd),
                ];

                foreach (self::METRIC_AGGREGATE_SPECS as $metricName => $spec) {
                    $metricId = $metricIds[$metricName] ?? null;
                    if ($metricId === null || $metricId === '') {
                        continue;
                    }

                    foreach ($spec['by'] as $groupBy) {
                        $this->assertShouldContinue($shouldContinue);
                        $api->getAllMetricAggregatesAndProcess(
                            metricId: $metricId,
                            measurements: $spec['measurements'],
                            interval: Interval::day,
                            filter: $dateFilters,
                            callback: function (array $page) use ($remoteAccountId, $spec, $groupBy, $currency, $metricName): void {
                                $collection = KlaviyoConvert::metricAggregates(
                                    response: $page,
                                    accountId: $remoteAccountId,
                                    measurementToMetricMap: $spec['map'],
                                    groupBy: $groupBy,
                                    currency: $metricName === 'Placed Order' ? $currency : null,
                                );
                                if ($collection->count() > 0) {
                                    ($this->dataProcessor)($collection, 'metric');
                                }
                            },
                            by: $groupBy,
                            timezone: $timezone,
                            shouldContinue: $shouldContinue,
                        );
                    }
                }
            }

            // Track B: Atomic Placed Order events (for identity bridge & commerce matching)
            $placedOrderMetricId = $metricIds['Placed Order'] ?? null;
            if ($placedOrderMetricId !== null && $placedOrderMetricId !== '') {
                $this->assertShouldContinue($shouldContinue);
                $startUtc = DateTimeImmutable::createFromInterface($startDate)->setTimezone(new DateTimeZone('UTC'));
                $endUtc = DateTimeImmutable::createFromInterface($endDate)->setTimezone(new DateTimeZone('UTC'));
                $api->getAllEventsAndProcess(
                    callback: function (array $events, array $included) use ($remoteAccountId): void {
                        $collection = KlaviyoConvert::events($events, $included, $remoteAccountId, 'placed_order');
                        if ($collection->count() > 0) {
                            ($this->dataProcessor)($collection, 'event');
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
        $metricIds = $api->resolveMetricIds(['Placed Order'], $preferredIntegration);
        $conversionMetricId = $metricIds['Placed Order'] ?? null;

        if ($conversionMetricId === null || $conversionMetricId === '') {
            return;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $snapshotDate = $now->format('Y-m-d');
        $timeframe30d = [
            'start' => $now->sub(new DateInterval('P30D'))->format('Y-m-d\TH:i:s\Z'),
            'end' => $now->format('Y-m-d\TH:i:s\Z'),
        ];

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

        foreach ($calls as [$reportType, $invoke]) {
            $this->assertShouldContinue($shouldContinue);
            try {
                $response = $invoke();
                $collection = KlaviyoConvert::reportSnapshots($response, $accountId, $reportType, $snapshotDate);
                if ($collection->count() > 0) {
                    ($this->dataProcessor)($collection, 'report_snapshot');
                }
            } catch (Exception $e) {
                $classification = KlaviyoErrorClassifier::classify($e);
                if (in_array($classification['category'], ['quota', 'fatal_request'], true)) {
                    $this->logger?->warning("Klaviyo Reporting API skipped during {$reportType} ({$classification['category']}): " . $e->getMessage());
                    return;
                }
                throw $e;
            }
        }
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
