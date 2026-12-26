<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Goods received by transfer cost what they cost the sending store, which can be a part of a paisa for each piece. Six
 * decimals keep the value of the whole transfer the same in both stores. Costs already saved do not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_batches', fn (Blueprint $table) => $table->decimal('cost_price', 15, 6)->default(0)->change());
    }

    public function down(): void
    {
        Schema::table('stock_batches', fn (Blueprint $table) => $table->decimal('cost_price', 15, 2)->default(0)->change());
    }
};
