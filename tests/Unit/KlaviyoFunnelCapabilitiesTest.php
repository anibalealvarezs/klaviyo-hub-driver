<?php

declare(strict_types=1);

namespace Tests\Unit;

use Anibalealvarezs\ApiDriverCore\Classes\FunnelTruthPriorityRegistry;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelObjective;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelRole;
use Anibalealvarezs\ApiDriverCore\Enums\FunnelStage;
use Anibalealvarezs\ApiDriverCore\Interfaces\FunnelCapabilityProviderInterface;
use Anibalealvarezs\KlaviyoHubDriver\Drivers\KlaviyoDriver;
use PHPUnit\Framework\TestCase;

final class KlaviyoFunnelCapabilitiesTest extends TestCase
{
    public function testDeclaresCrmMessagingRoleAndPlatformAttributedBofu(): void
    {
        $this->assertTrue(is_subclass_of(KlaviyoDriver::class, FunnelCapabilityProviderInterface::class));
        $this->assertSame([FunnelRole::CRM_MESSAGING], KlaviyoDriver::getFunnelRoles());
        $this->assertFalse(KlaviyoDriver::supportsObjectiveSplitting());

        $signals = KlaviyoDriver::getFunnelStageSignals();
        $this->assertArrayHasKey(FunnelStage::MOFU->value, $signals);
        $this->assertContains('opens', $signals[FunnelStage::MOFU->value]['metrics']);
        $this->assertContains('clicks', $signals[FunnelStage::MOFU->value]['metrics']);

        $this->assertArrayHasKey(FunnelStage::BOFU->value, $signals);
        $this->assertSame(['orders'], $signals[FunnelStage::BOFU->value]['metrics']);
        $this->assertSame(['revenue'], $signals[FunnelStage::BOFU->value]['value_metrics']);
        $this->assertSame('platform_attributed', $signals[FunnelStage::BOFU->value]['attribution_type']);

        $this->assertArrayHasKey(FunnelStage::RETENTION->value, $signals);
        $this->assertContains('sends', $signals[FunnelStage::RETENTION->value]['metrics']);
        $this->assertContains('unsubscribes', $signals[FunnelStage::RETENTION->value]['metrics']);

        $bridge = KlaviyoDriver::getIdentityBridgeCapabilities();
        $this->assertTrue($bridge['participates_in_journeys']);
        $this->assertSame(['email_hash', 'utm_campaign'], $bridge['identity_keys']);
        $this->assertSame('touchpoint', $bridge['role']);

        // Verify Shopify (COMMERCE_STORE) outranks Klaviyo (CRM_MESSAGING) at BOFU
        $primary = FunnelTruthPriorityRegistry::resolvePrimaryRole(
            FunnelObjective::SALES_REVENUE,
            [FunnelRole::CRM_MESSAGING, FunnelRole::COMMERCE_STORE]
        );
        $this->assertSame(FunnelRole::COMMERCE_STORE, $primary);
    }
}
