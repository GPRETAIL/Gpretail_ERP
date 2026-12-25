<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a price or cost already has this tax in it. Off for every tax there is, so nothing changes until it is ticked.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('taxes', 'sales_price_includes_tax')) {
            Schema::table('taxes', fn (Blueprint $table) => $table->boolean('sales_price_includes_tax')->default(false));
        }
        if (! Schema::hasColumn('taxes', 'purchase_cost_includes_tax')) {
            Schema::table('taxes', fn (Blueprint $table) => $table->boolean('purchase_cost_includes_tax')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('taxes', 'sales_price_includes_tax')) {
            Schema::table('taxes', fn (Blueprint $table) => $table->dropColumn('sales_price_includes_tax'));
        }
        if (Schema::hasColumn('taxes', 'purchase_cost_includes_tax')) {
            Schema::table('taxes', fn (Blueprint $table) => $table->dropColumn('purchase_cost_includes_tax'));
        }
    }
};
