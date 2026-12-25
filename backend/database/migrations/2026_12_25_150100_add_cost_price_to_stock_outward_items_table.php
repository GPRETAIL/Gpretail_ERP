<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the transferred goods cost the sending store: the value the transfer is booked at in both stores and the cost
 * the goods get in the receiving store. unit_price stays the selling price. Null on transfers received before this,
 * which keep the value they were booked at.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_outward_items', 'cost_price')) {
            Schema::table('stock_outward_items', fn (Blueprint $table) => $table->decimal('cost_price', 15, 2)->nullable()->after('unit_price'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_outward_items', 'cost_price')) {
            Schema::table('stock_outward_items', fn (Blueprint $table) => $table->dropColumn('cost_price'));
        }
    }
};
