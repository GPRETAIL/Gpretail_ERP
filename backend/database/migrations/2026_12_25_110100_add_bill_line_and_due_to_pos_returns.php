<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which line of the bill a returned item came from, so two sizes of one product are refunded at their own price, and
 * how much of a refund was taken off what the customer still owed on the bill instead of being paid back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pos_returns', 'due_adjusted')) {
            Schema::table('pos_returns', function (Blueprint $table) {
                $table->decimal('due_adjusted', 15, 2)->default(0)->after('total_refund');
            });
        }
        if (! Schema::hasColumn('pos_return_items', 'pos_sale_item_id')) {
            Schema::table('pos_return_items', function (Blueprint $table) {
                // Null on returns saved before this: they are matched to the bill by barcode, size or product.
                $table->unsignedBigInteger('pos_sale_item_id')->nullable()->after('pos_return_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_return_items', 'pos_sale_item_id')) {
            Schema::table('pos_return_items', fn (Blueprint $table) => $table->dropColumn('pos_sale_item_id'));
        }
        if (Schema::hasColumn('pos_returns', 'due_adjusted')) {
            Schema::table('pos_returns', fn (Blueprint $table) => $table->dropColumn('due_adjusted'));
        }
    }
};
