<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The cost as typed with the tax in it. Null when the cost was typed without tax. `cost` is always the cost without tax.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('direct_purchase_items', 'entered_cost')) {
            Schema::table('direct_purchase_items', fn (Blueprint $table) => $table->decimal('entered_cost', 15, 2)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('direct_purchase_items', 'entered_cost')) {
            Schema::table('direct_purchase_items', fn (Blueprint $table) => $table->dropColumn('entered_cost'));
        }
    }
};
