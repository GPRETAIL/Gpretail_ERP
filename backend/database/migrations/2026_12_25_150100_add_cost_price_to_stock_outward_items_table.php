<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the transferred goods cost the sending store: the value the transfer is booked at in both stores and the cost
 * the goods get in the receiving store. unit_price stays the selling price. Null on transfers received before this,
 * which keep the value they were booked at. Six decimals, because the pieces of one line can come from purchases at
 * different prices: 3 pieces for 200 cost 66.666667 each, and with two decimals they would add up to 200.01.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('stock_outward_items', 'cost_price')) {
            Schema::table('stock_outward_items', fn (Blueprint $table) => $table->decimal('cost_price', 15, 6)->nullable()->after('unit_price'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('stock_outward_items', 'cost_price')) {
            Schema::table('stock_outward_items', fn (Blueprint $table) => $table->dropColumn('cost_price'));
        }
    }
};
