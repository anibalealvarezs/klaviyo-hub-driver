<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use Anibalealvarezs\KlaviyoHubDriver\Auth\KlaviyoAuthProvider;
use Anibalealvarezs\KlaviyoHubDriver\Drivers\KlaviyoDriver;
use DateTime;
use Exception;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class KlaviyoDriverSyncTest extends TestCase
{
    private string $tempTokenFile;

    protected function setUp(): void
    {
        $this->tempTokenFile = sys_get_temp_dir() . '/klaviyo_sync_test_' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempTokenFile)) {
            @unlink($this->tempTokenFile);
        }
    }

    /**
     * @param array<int, Response> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function makeDriver(array $responses, array &$history = []): KlaviyoDriver
    {
        $auth = new KlaviyoAuthProvider($this->tempTokenFile);
        $auth->storeAccountCredentials('acc_1', ['api_key' => 'pk_test', 'account_name' => 'Test Store']);

        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $guzzle = new GuzzleClient(['handler' => $stack]);

        $driver = new KlaviyoDriver($auth);
        $driver->setApiFactory(static function (string $apiKey) use ($guzzle): KlaviyoApi {
            $api = new KlaviyoApi($apiKey, $guzzle);
            $api->setMaxBackoffSleepMicroseconds(100);
            $api->setMaxRetries(0);
            return $api;
        });

        return $driver;
    }

    public function testSyncEntitiesEmitsExplicitEntityTypesAndSkipsReportingOnQuota(): void
    {
        $history = [];
        $driver = $this->makeDriver([
            // 1. accounts
            new Response(200, [], json_encode(['data' => [['id' => 'ACC1', 'attributes' => ['contact_information' => ['organization_name' => 'Acme'], 'timezone' => 'UTC', 'preferred_currency' => 'USD']]]])),
            // 2a. email campaigns
            new Response(200, [], json_encode([
                'data' => [['id' => 'C1', 'attributes' => ['name' => 'Promo'], 'relationships' => ['campaign-messages' => ['data' => [['id' => 'CM1', 'type' => 'campaign-message']]]]]],
                'included' => [['id' => 'CM1', 'type' => 'campaign-message', 'attributes' => ['label' => 'Promo Msg', 'channel' => 'email']]],
            ])),
            // 2b. sms campaigns
            new Response(200, [], json_encode(['data' => []])),
            // 3. flows, actions, messages
            new Response(200, [], json_encode(['data' => [['id' => 'F1', 'attributes' => ['name' => 'Welcome']]]])),
            new Response(200, [], json_encode(['data' => [['id' => 'FA1']]])),
            new Response(200, [], json_encode(['data' => [['id' => 'FM1', 'attributes' => ['label' => 'Step 1']]]])),
            // 4. lists, segments
            new Response(200, [], json_encode(['data' => [['id' => 'L1', 'attributes' => ['name' => 'Main']]]])),
            new Response(200, [], json_encode(['data' => [['id' => 'S1', 'attributes' => ['name' => 'VIP']]]])),
            // 5. catalog items, variants, categories
            new Response(200, [], json_encode(['data' => [['id' => 'P1', 'attributes' => ['title' => 'Hat']]]])),
            new Response(200, [], json_encode(['data' => [['id' => 'V1', 'attributes' => ['sku' => 'HAT-S']]]])),
            new Response(200, [], json_encode(['data' => [['id' => 'CAT1', 'attributes' => ['name' => 'Hats']]]])),
            // 6. profiles
            new Response(200, [], json_encode(['data' => [['id' => 'PR1', 'attributes' => ['email' => 'u@example.com']]]])),
            // 7. reporting: resolveMetricIds -> Placed Order, then 429 daily quota on first report
            new Response(200, [], json_encode(['data' => [['id' => 'M_PO', 'attributes' => ['name' => 'Placed Order', 'integration' => ['name' => 'Shopify']]]]])),
            new Response(429, ['Retry-After' => '3600'], json_encode(['errors' => [['status' => 429, 'detail' => 'Daily limit exceeded']]])),
        ], $history);

        $processedTypes = [];
        $driver->setDataProcessor(static function ($collection, $entityType) use (&$processedTypes): void {
            $processedTypes[] = $entityType;
        });

        $response = $driver->sync(
            new DateTime('2026-01-01'),
            new DateTime('2026-01-31'),
            ['entity' => 'entities']
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([
            'account',
            'campaign',
            'unit',
            'campaign',
            'unit',
            'list',
            'list',
            'product',
            'product_variant',
            'product_category',
            'customer',
        ], $processedTypes);
    }

    public function testSyncMetricsChunksOverOneYearAndStreamsPlacedOrderEvents(): void
    {
        $history = [];
        $driver = $this->makeDriver([
            // accounts
            new Response(200, [], json_encode(['data' => [['id' => 'ACC1', 'attributes' => ['timezone' => 'UTC', 'preferred_currency' => 'USD']]]])),
            // metrics (only Received Email + Placed Order configured in mock)
            new Response(200, [], json_encode(['data' => [
                ['id' => 'M_SEND', 'attributes' => ['name' => 'Received Email', 'integration' => ['name' => 'Klaviyo']]],
                ['id' => 'M_PO', 'attributes' => ['name' => 'Placed Order', 'integration' => ['name' => 'Shopify']]],
            ]])),
            // Chunk 1 (365 days): Received Email ($message), Placed Order ($attributed_message), Placed Order ($attributed_flow)
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2025-01-01'], 'data' => [['dimensions' => ['MSG1'], 'measurements' => ['count' => [50]]]]]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2025-01-01'], 'data' => [['dimensions' => ['MSG1'], 'measurements' => ['count' => [2], 'sum_value' => [100.0]]]]]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2025-01-01'], 'data' => [['dimensions' => ['FLW1'], 'measurements' => ['count' => [1], 'sum_value' => [50.0]]]]]]])),
            // Chunk 2 (remaining days): same 3 calls
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2026-01-02'], 'data' => [['dimensions' => ['MSG1'], 'measurements' => ['count' => [25]]]]]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2026-01-02'], 'data' => [['dimensions' => ['MSG1'], 'measurements' => ['count' => [1], 'sum_value' => [75.0]]]]]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => ['2026-01-02'], 'data' => [['dimensions' => ['FLW1'], 'measurements' => ['count' => [0], 'sum_value' => [0.0]]]]]]])),
            // Track B: Placed Order atomic events
            new Response(200, [], json_encode([
                'data' => [['id' => 'E1', 'attributes' => ['datetime' => '2026-01-02T10:00:00Z', 'event_properties' => ['$value' => 75.0]], 'relationships' => ['profile' => ['data' => ['id' => 'P1', 'type' => 'profile']]]]],
                'included' => [['type' => 'profile', 'id' => 'P1', 'attributes' => ['email' => 'buyer@example.com']]],
            ])),
        ], $history);

        $processedTypes = [];
        $driver->setDataProcessor(static function ($collection, $entityType) use (&$processedTypes): void {
            $processedTypes[] = $entityType;
        });

        // 400-day range forces 2 chunks (<= 365 days each)
        $response = $driver->sync(new DateTime('2025-01-01'), new DateTime('2026-02-05'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['metric', 'metric', 'metric', 'metric', 'metric', 'metric', 'event'], $processedTypes);
    }

    public function testSyncAbortsWhenShouldContinueReturnsFalse(): void
    {
        $history = [];
        $driver = $this->makeDriver([], $history);
        $driver->setDataProcessor(static fn ($c, $t): null => null);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('aborted');

        try {
            $driver->sync(
                new DateTime('2026-01-01'),
                new DateTime('2026-01-02'),
                [],
                static fn (): bool => false
            );
        } finally {
            $this->assertCount(0, $history);
        }
    }
}
