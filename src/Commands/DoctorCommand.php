<?php

namespace Mak8Tech\MobileWalletZm\Commands;

use Illuminate\Console\Command;
use Mak8Tech\MobileWalletZm\Capabilities\Capability;
use Mak8Tech\MobileWalletZm\Configuration\ProviderConfiguration;
use Mak8Tech\MobileWalletZm\MobileWalletManager;

class DoctorCommand extends Command
{
    protected $signature = 'mobile-wallet:doctor {provider? : Driver name; defaults to configured driver} {--all : Inspect all registered drivers}';

    protected $description = 'Check local provider configuration only; never sends an API request';

    public function handle(MobileWalletManager $manager, ProviderConfiguration $configuration): int
    {
        $provider = $this->argument('provider') ?? $manager->getDefaultProvider();
        if (! $this->option('all') && ! in_array($provider, $manager->providers(), true)) {
            $this->error('Unknown provider.');

            return self::FAILURE;
        }

        $failed = false;
        foreach ($this->option('all') ? $manager->providers() : [$provider] as $name) {
            $this->line("Provider: {$name}");
            if (! in_array($name, ['mtn', 'airtel', 'zamtel'], true)) {
                $this->warn('Custom driver: configuration must be validated by its maintainer.');
                $failed = true;

                continue;
            }
            $issues = $configuration->issues($name);
            foreach ($issues as $issue) {
                $this->error($issue);
            }
            $failed = $failed || $issues !== [];
            if ($issues === []) {
                $this->info('Local configuration valid.');
            }
            $capability = $manager->capabilities($name)[Capability::COLLECTION->value];
            $this->line('Collection: '.$capability->status->value.' — '.$capability->reason);
            if (! $capability->available()) {
                $failed = true;
            }
        }

        $this->line('No provider requests made. This is not a live readiness or certification check.');

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
