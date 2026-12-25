<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What is typed for a purchase line on the Barcode page and has no column of its own: style, material, pattern,
 * sleeve, fit, type and the discount printed on its labels. A line split into sizes keeps these in jump_details.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('direct_purchase_items', 'label_details')) {
            Schema::table('direct_purchase_items', fn (Blueprint $table) => $table->json('label_details')->nullable()->after('jump_details'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('direct_purchase_items', 'label_details')) {
            Schema::table('direct_purchase_items', fn (Blueprint $table) => $table->dropColumn('label_details'));
        }
    }
};
