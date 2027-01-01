<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\KlaviyoHubDriver\Drivers\KlaviyoDriver;
use PHPUnit\Framework\TestCase;

final class KlaviyoDriverCanonicalMetricDictionaryTest extends TestCase
{
    public function testExposesStrictlyOneToOneMailchimpAlignedDictionary(): void
    {
        $dictionary = KlaviyoDriver::getCanonicalMetricDictionary();

        $expected = [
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

        $this->assertSame($expected, $dictionary);

        // Enforce Disambiguation Rule: every canonical key maps to exactly 1 raw metric
        foreach ($dictionary as $canonical => $rawKeys) {
            $this->assertCount(1, $rawKeys, "Canonical key {$canonical} must map 1:1.");
        }

        // Derived rates must never be present in canonical dictionary
        $this->assertArrayNotHasKey('conversion_rate', $dictionary);
        $this->assertArrayNotHasKey('roas_purchase', $dictionary);
        $this->assertArrayNotHasKey('open_rate', $dictionary);
    }
}
