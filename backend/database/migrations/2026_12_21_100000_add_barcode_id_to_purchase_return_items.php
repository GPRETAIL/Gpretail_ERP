<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Which labelled purchase line a supplier return came from, so the same goods cannot be sent back twice. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->foreignId('barcode_id')->nullable()->after('variant_id')->constrained('barcodes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('barcode_id');
        });
    }
};
