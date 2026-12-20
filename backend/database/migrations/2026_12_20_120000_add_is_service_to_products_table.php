<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A service (stitching, alteration, repair) is sold like a product but has no stock. */
    public function up(): void
    {
        if (! Schema::hasColumn('products', 'is_service')) {
            Schema::table('products', function (Blueprint $table) {
                $table->boolean('is_service')->default(false)->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'is_service')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex(['is_service']);
                $table->dropColumn('is_service');
            });
        }
    }
};
