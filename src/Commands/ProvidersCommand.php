<?php

namespace Mak8Tech\MobileWalletZm\Commands;

use Illuminate\Console\Command;
use Mak8Tech\MobileWalletZm\MobileWalletManager;

class ProvidersCommand extends Command
{
    protected $signature = 'mobile-wallet:providers';

    protected $description = 'List registered drivers without contacting payment providers';

    public function handle(MobileWalletManager $manager): int
    {
        $this->table(['Provider', 'Default'], array_map(
            fn (string $name): array => [$name, $name === $manager->getDefaultProvider() ? 'yes' : 'no'],
            $manager->providers()
        ));

        return self::SUCCESS;
    }
}
