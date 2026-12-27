<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\KlaviyoHubDriver\Conversions\KlaviyoConvert;
use PHPUnit\Framework\TestCase;

final class KlaviyoMetricConvertTest extends TestCase
{
    public function testFlattensMetricAggregatesIntoDailyMetrics(): void
    {
        $response = [
            'data' => [
                'type' => 'metric-aggregate',
                'attributes' => [
                    'dates' => ['2026-05-01T00:00:00+00:00', '2026-05-02T00:00:00+00:00'],
                    'data' => [
                        [
                            'dimensions' => ['MSG_1'],
                            'measurements' => [
                                'count' => [120, 85],
                                'unique' => [95, 70],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $collection = KlaviyoConvert::metricAggregates(
            response: $response,
            accountId: 'ACC1',
            measurementToMetricMap: ['count' => 'opens_total', 'unique' => 'opens_unique'],
            groupBy: ['$message'],
        );

        // 2 dates x 2 measurements = 4 metric rows
        $this->assertCount(4, $collection);

        $names = [];
        foreach ($collection as $metric) {
            $names[] = $metric->name;
            $this->assertSame('ACC1', $metric->channeledAccountPlatformId);
        }
        $this->assertSame(['opens_total', 'opens_unique', 'opens_total', 'opens_unique'], $names);
    }

    public function testConvertsReportingApiSnapshots(): void
    {
        $response = [
            'data' => [
                'type' => 'campaign-values-report',
                'attributes' => [
                    'results' => [
                        [
                            'groupings' => [
                                'campaign_id' => 'C1',
                                'campaign_message_id' => 'M1',
                                'send_channel' => 'email',
                            ],
                            'statistics' => [
                                'recipients' => 1000,
                                'opens' => 420,
                                'conversion_value' => 1850.5,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $snapshots = KlaviyoConvert::reportSnapshots($response, 'ACC1', 'campaign_values_email', '2026-05-02');

        $this->assertCount(1, $snapshots);
        $this->assertSame('campaign_values_email', $snapshots->first()->report_type);
        $this->assertSame('C1', $snapshots->first()->campaign_id);
        $this->assertSame(1850.5, $snapshots->first()->statistics['conversion_value']);
    }
}
