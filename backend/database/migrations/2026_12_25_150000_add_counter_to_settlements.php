<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The counter whose drawer took the money of a Settlement, so Cash Closing expects it there. Null on settlements from
 * before this: CashRegisterService then uses the counter of who collected it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('settlements', 'counter_id')) {
            Schema::table('settlements', fn (Blueprint $table) => $table->unsignedBigInteger('counter_id')->nullable()->after('settled_by'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('settlements', 'counter_id')) {
            Schema::table('settlements', fn (Blueprint $table) => $table->dropColumn('counter_id'));
        }
    }
};
