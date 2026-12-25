<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether this line's price had the tax in it when it was saved, so changing the tax later changes no saved document.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('dealer_invoice_return_items', 'tax_inclusive')) {
            Schema::table('dealer_invoice_return_items', fn (Blueprint $table) => $table->boolean('tax_inclusive')->default(false));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('dealer_invoice_return_items', 'tax_inclusive')) {
            Schema::table('dealer_invoice_return_items', fn (Blueprint $table) => $table->dropColumn('tax_inclusive'));
        }
    }
};
