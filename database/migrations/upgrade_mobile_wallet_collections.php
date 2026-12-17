<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection(config('mobile_wallet.database.connection'));
        $name = config('mobile_wallet.database.table', 'mobile_wallet_transactions');

        $schema->table($name, function (Blueprint $table) {
            $table->unsignedBigInteger('transactionable_id')->nullable()->change();
            $table->string('transactionable_type')->nullable()->change();
        });

        if ($schema->hasColumn($name, 'collection_key')) {
            return;
        }

        $schema->table($name, function (Blueprint $table) {
            $table->char('collection_key', 64)->nullable()->unique();
            $table->char('collection_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        // Retain nullable links and deduplication history on application rollback.
        // Dropping the original table on a full rollback removes these fields too.
    }
};
