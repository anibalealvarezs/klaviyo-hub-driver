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
            'clicks' => ['clicks_total'],
            'bounces' => ['bounces_total'],
            'unsubscribes' => ['unsubscribes'],
            'orders' => ['orders'],
            'revenue' => ['revenue'],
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
