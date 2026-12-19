<?php

namespace Mak8Tech\MobileWalletZm\Capabilities;

use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;

final class ProviderCapabilities
{
    /** @var array<string, array<string, CapabilityReport>> */
    private array $custom = [];

    /** @param list<CapabilityReport> $reports */
    public function register(string $provider, array $reports): void
    {
        $this->custom[$provider] = [];
        foreach ($reports as $report) {
            $this->custom[$provider][$report->capability->value] = $report;
        }
    }

    public function __construct(private readonly ProviderConfiguration $configuration) {}

    /** @param array<string, mixed> $overrides
     * @return array<string, CapabilityReport>
     */
    public function forProvider(string $provider, array $overrides = []): array
    {
        $reports = [];
        $settings = array_replace($this->configuration->settings($provider), $overrides);
        $issues = $this->configuration->issues($provider, $overrides);
        if (! in_array($provider, ['mtn', 'airtel', 'zamtel'], true)) {
            foreach (Capability::cases() as $capability) {
                $reports[$capability->value] = $this->custom[$provider][$capability->value] ?? new CapabilityReport($capability, CapabilityStatus::UNVERIFIED, 'Custom driver has not declared this capability.', false);
            }

            return $reports;
        }

        foreach (Capability::cases() as $capability) {
            $implemented = in_array($capability, [Capability::COLLECTION, Capability::COLLECTION_STATUS, Capability::WEBHOOK, Capability::RECONCILIATION], true);
            if (! $implemented) {
                $report = new CapabilityReport($capability, CapabilityStatus::NOT_IMPLEMENTED, 'No package implementation; provider availability and entitlement may vary.', false);
            } elseif ($capability === Capability::COLLECTION && ($settings['collection_enabled'] ?? null) === false) {
                $report = new CapabilityReport($capability, CapabilityStatus::DISABLED, 'Merchant explicitly disabled new collections.', true);
            } elseif ($provider === 'zamtel' || $capability === Capability::WEBHOOK) {
                $report = new CapabilityReport($capability, CapabilityStatus::UNVERIFIED, 'Existing implementation; Zambia-specific contract or webhook protocol not verified.', true);
            } elseif ($issues !== []) {
                $report = new CapabilityReport($capability, CapabilityStatus::NOT_CONFIGURED, implode(' ', $issues), true);
            } elseif (($settings['collection_enabled'] ?? false) !== true) {
                $report = new CapabilityReport($capability, CapabilityStatus::UNVERIFIED, 'Collection product entitlement has not been confirmed by the merchant.', true);
            } else {
                $report = new CapabilityReport($capability, CapabilityStatus::AVAILABLE, 'Documented collection flow, valid local configuration and merchant-declared entitlement; not a live connectivity check.', true);
            }

            $reports[$capability->value] = $report;
        }

        return $reports;
    }
}
