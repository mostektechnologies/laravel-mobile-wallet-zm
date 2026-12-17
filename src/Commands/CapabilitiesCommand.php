<?php

namespace Mak8Tech\MobileWalletZm\Commands;

use Illuminate\Console\Command;
use Mak8Tech\MobileWalletZm\MobileWalletManager;

class CapabilitiesCommand extends Command
{
    protected $signature = 'mobile-wallet:capabilities {provider? : Driver name; omit to list all}';

    protected $description = 'Inspect declared capabilities and local readiness without network calls';

    public function handle(MobileWalletManager $manager): int
    {
        $provider = $this->argument('provider');
        if ($provider !== null && ! in_array($provider, $manager->providers(), true)) {
            $this->error('Unknown provider.');

            return self::FAILURE;
        }

        $rows = [];
        foreach ($provider === null ? $manager->providers() : [$provider] as $name) {
            foreach ($manager->capabilities($name) as $report) {
                $rows[] = [$name, $report->capability->value, $report->status->value, $report->reason];
            }
        }
        $this->table(['Provider', 'Capability', 'Status', 'Reason'], $rows);

        return self::SUCCESS;
    }
}
