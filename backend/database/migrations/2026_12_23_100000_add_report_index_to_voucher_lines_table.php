<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Trial Balance, Profit & Loss and Balance Sheet total every entry of a store by date: this index holds all they read. */
return new class extends Migration
{
    private const INDEX = 'voucher_lines_store_date_totals_index';

    public function up(): void
    {
        if (! Schema::hasIndex('voucher_lines', self::INDEX)) {
            Schema::table('voucher_lines', fn (Blueprint $table) => $table->index(['store_id', 'voucher_date', 'ledger_account_id', 'debit', 'credit'], self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('voucher_lines', self::INDEX)) {
            Schema::table('voucher_lines', function (Blueprint $table) {
                // MySQL needs an index for the store foreign key: this one may have replaced it.
                if (! Schema::hasIndex('voucher_lines', 'voucher_lines_store_id_foreign')) {
                    $table->index('store_id', 'voucher_lines_store_id_foreign');
                }
                $table->dropIndex(self::INDEX);
            });
        }
    }
};
