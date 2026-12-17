<?php

namespace Mak8Tech\MobileWalletZm\Commands;

use Illuminate\Console\Command;
use Mak8Tech\MobileWalletZm\MobileWalletManager;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction;

class ReconcileCommand extends Command
{
    protected $signature = 'mobile-wallet:reconcile {transaction? : Internal transaction UUID} {--limit=50}';

    protected $description = 'Check outstanding collections without submitting another payment';

    public function handle(): int
    {
        $query = WalletTransaction::query()->where('status', 'pending');
        if ($id = $this->argument('transaction')) {
            $query->where('transaction_id', $id);
        } else {
            $query->whereNotNull('provider_transaction_id')
                ->where('updated_at', '<', now()->subMinute());
        }

        $rows = $query->orderBy('updated_at')->orderBy('id')
            ->limit(max(1, min(500, (int) $this->option('limit'))))->get();

        if ($id && $rows->isEmpty()) {
            $this->error('No pending collection with this identifier.');

            return self::FAILURE;
        }

        $errors = 0;
        /** @var MobileWalletManager $manager */
        $manager = app('mobile-wallet');
        foreach ($rows as $row) {
            try {
                $manager->provider($row->provider)->checkTransactionStatus($row->transaction_id);
            } catch (\Throwable $e) {
                $errors++;
                $this->warn("Unable to verify collection {$row->transaction_id}.");
            } finally {
                // Rotate unresolved rows to the back of the next batch.
                $row->touch();
            }
        }

        $this->info("Checked {$rows->count()} collections. Verification errors: {$errors}.");

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
