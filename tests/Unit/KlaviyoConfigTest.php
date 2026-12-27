<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use Anibalealvarezs\KlaviyoHubDriver\Auth\KlaviyoAuthProvider;
use Anibalealvarezs\KlaviyoHubDriver\Drivers\KlaviyoDriver;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class KlaviyoConfigTest extends TestCase
{
    private string $tempTokenFile;

    protected function setUp(): void
    {
        $this->tempTokenFile = sys_get_temp_dir() . '/klaviyo_tokens_test_' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempTokenFile)) {
            @unlink($this->tempTokenFile);
        }
    }

    public function testUpdateConfigurationSupportsNestedAndFlatAndPreservesCredentials(): void
    {
        $driver = new KlaviyoDriver();

        // Nested structure
        $nestedCurrent = [
            'channels' => [
                'klaviyo' => [
                    'enabled' => true,
                    'accounts' => [
                        'acc_1' => ['api_key' => 'pk_secret_1', 'account_name' => 'Store 1'],
                    ],
                ],
            ],
        ];
        $updatedNested = $driver->updateConfiguration([
            'enabled' => true,
            'assets' => [
                'accounts' => [
                    ['id' => 'acc_1', 'enabled' => true],
                ],
            ],
        ], $nestedCurrent);

        $this->assertSame('pk_secret_1', $updatedNested['channels']['klaviyo']['accounts']['acc_1']['api_key']);
        $this->assertSame([['id' => 'acc_1', 'enabled' => true]], $updatedNested['channels']['klaviyo']['selected_accounts']);
        $this->assertArrayNotHasKey('assets', $updatedNested['channels']['klaviyo']);

        // Flat structure
        $flatCurrent = [
            'enabled' => false,
            'accounts' => [
                'acc_2' => ['api_key' => 'pk_secret_2'],
            ],
        ];
        $updatedFlat = $driver->updateConfiguration([
            'enabled' => true,
            'assets' => [
                'accounts' => [['id' => 'acc_2', 'enabled' => true]],
            ],
        ], $flatCurrent);

        $this->assertTrue($updatedFlat['enabled']);
        $this->assertSame('pk_secret_2', $updatedFlat['accounts']['acc_2']['api_key']);
        $this->assertSame([['id' => 'acc_2', 'enabled' => true]], $updatedFlat['selected_accounts']);
    }

    public function testMultiAccountAuthProviderStoreNormalizeAndValidate(): void
    {
        $auth = new KlaviyoAuthProvider($this->tempTokenFile);
        $this->assertFalse($auth->hasCredentials());

        $auth->storeAccountCredentials('acc_1', ['api_key' => 'pk_live_1', 'account_name' => 'Acme']);
        $auth->storeAccountCredentials('acc_2', ['api_key' => 'pk_live_2', 'account_name' => 'Beta']);

        $this->assertTrue($auth->hasCredentials());
        $this->assertCount(2, $auth->getAccounts());
        $this->assertSame('acc_1', $auth->getActiveAccountId());
        $this->assertSame('pk_live_1', $auth->getAccessToken());

        $auth->setActiveAccountId('acc_2');
        $this->assertSame('pk_live_2', $auth->getAccessToken());

        $report = $auth->validateAuthentication(static function (string $apiKey): KlaviyoApi {
            $mock = new MockHandler([
                new Response(200, [], json_encode([
                    'data' => [[
                        'id' => 'REMOTE_' . $apiKey,
                        'attributes' => [
                            'contact_information' => ['organization_name' => 'Org ' . $apiKey],
                        ],
                    ]],
                ])),
            ]);
            return new KlaviyoApi($apiKey, new GuzzleClient(['handler' => HandlerStack::create($mock)]));
        });

        $this->assertTrue($report['acc_1']['valid']);
        $this->assertSame('REMOTE_pk_live_1', $report['acc_1']['account_id']);
        $this->assertTrue($report['acc_2']['valid']);
    }

    public function testDriverStaticRulesAndConcurrencyCap(): void
    {
        $this->assertSame(1, KlaviyoDriver::getDefaultMaxWorkers());
        $rules = KlaviyoDriver::getInstanceRules();
        $this->assertSame('entities', $rules['entities_sync']);
        $this->assertTrue($rules['metrics_sync']);
        $this->assertSame('klaviyo_account', KlaviyoDriver::getChanneledAccountType());
    }
}
