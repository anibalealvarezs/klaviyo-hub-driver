<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\KlaviyoHubDriver\Conversions\KlaviyoConvert;
use PHPUnit\Framework\TestCase;

final class KlaviyoEntityConvertTest extends TestCase
{
    public function testConvertsAccountCampaignFlowMessageAndList(): void
    {
        $accounts = KlaviyoConvert::accounts([[
            'id' => 'ACC1',
            'attributes' => [
                'contact_information' => ['organization_name' => 'Acme Co'],
                'timezone' => 'America/New_York',
                'preferred_currency' => 'USD',
            ],
        ]], 'ACC1');
        $this->assertCount(1, $accounts);
        $this->assertSame('ACC1', $accounts->first()->platformId);
        $this->assertSame('Acme Co', $accounts->first()->title);
        $this->assertSame('USD', $accounts->first()->currency);

        $campaigns = KlaviyoConvert::campaigns([[
            'id' => 'CAMP1',
            'attributes' => ['name' => 'Spring Sale', 'status' => 'Sent', 'send_time' => '2026-03-01T12:00:00Z'],
        ]], 'ACC1', 'email');
        $this->assertCount(1, $campaigns);
        $this->assertSame('regular', $campaigns->first()->type);
        $this->assertSame('email', $campaigns->first()->message_channel);

        $flows = KlaviyoConvert::flows([[
            'id' => 'FLOW1',
            'attributes' => ['name' => 'Welcome Series', 'status' => 'live', 'trigger_type' => 'List'],
        ]], 'ACC1');
        $this->assertCount(1, $flows);
        $this->assertSame('automation', $flows->first()->type);

        $messages = KlaviyoConvert::messages([[
            'id' => 'MSG1',
            'attributes' => ['label' => 'Email #1', 'channel' => 'email', 'content' => ['subject' => 'Welcome!']],
        ]], 'FLOW1', 'ACC1', 'flow_message');
        $this->assertCount(1, $messages);
        $this->assertSame('FLOW1', $messages->first()->campaign_id);
        $this->assertSame('Welcome!', $messages->first()->subject);

        $lists = KlaviyoConvert::lists([['id' => 'LIST1', 'attributes' => ['name' => 'VIPs']]], 'ACC1', 'list');
        $this->assertCount(1, $lists);
        $this->assertSame('VIPs', $lists->first()->title);
    }

    public function testConvertsCustomersWithNormalizedIdentityHashAndEvents(): void
    {
        $customers = KlaviyoConvert::customers([[
            'id' => 'PROF1',
            'attributes' => [
                'email' => '  Alice@Example.COM ',
                'first_name' => 'Alice',
                'last_name' => 'Smith',
                'predictive_analytics' => ['historic_clv' => 450.5],
            ],
        ]], 'ACC1');

        $this->assertCount(1, $customers);
        $this->assertSame('alice@example.com', $customers->first()->email);
        $this->assertSame(md5('alice@example.com'), $customers->first()->identity_hash);

        $events = KlaviyoConvert::events(
            events: [[
                'id' => 'EVT1',
                'attributes' => [
                    'datetime' => '2026-04-01T15:00:00Z',
                    'event_properties' => [
                        '$event_id' => 'ORD-99',
                        '$value' => 129.99,
                        '$currency_code' => 'USD',
                        '$attributed_message' => 'MSG1',
                    ],
                ],
                'relationships' => [
                    'profile' => ['data' => ['id' => 'PROF1', 'type' => 'profile']],
                ],
            ]],
            includedProfiles: [[
                'type' => 'profile',
                'id' => 'PROF1',
                'attributes' => ['email' => 'Alice@Example.com'],
            ]],
            accountId: 'ACC1',
            eventName: 'placed_order',
        );

        $this->assertCount(1, $events);
        $this->assertSame(md5('alice@example.com'), $events->first()->identity_hash);
        $this->assertSame(129.99, $events->first()->revenue);
        $this->assertSame('ORD-99', $events->first()->order_id);
        $this->assertSame('MSG1', $events->first()->attributed_message);
    }

    public function testCatalogEntitiesUseAccountScopedCommerceIds(): void
    {
        $item = ['id' => 'SKU-1', 'attributes' => ['title' => 'Shirt', 'external_id' => 'SKU-1', 'price' => 25.0]];
        $p1 = KlaviyoConvert::products([$item], 'ACC1')->first();
        $p2 = KlaviyoConvert::products([$item], 'ACC2')->first();

        $this->assertNotSame($p1->platformId, $p2->platformId);
        $this->assertSame('SKU-1', $p1->source_id);

        $v1 = KlaviyoConvert::productVariants([['id' => 'VAR-1', 'attributes' => ['sku' => 'S-RED', 'price' => 25.0]]], 'ACC1')->first();
        $this->assertSame('VAR-1', $v1->source_id);

        $c1 = KlaviyoConvert::productCategories([['id' => 'CAT-1', 'attributes' => ['name' => 'Apparel']]], 'ACC1')->first();
        $this->assertSame('Apparel', $c1->title);
    }
}
