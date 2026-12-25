<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The customer form's second phone number, which had no column. And its credit amount: the form saved it in
 * credit_amount while the alerts and dashboards read credit_limit, so it is carried over where no limit is set.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('customers', 'other_number')) {
            Schema::table('customers', fn (Blueprint $table) => $table->string('other_number', 50)->nullable()->after('phone'));
        }

        if (Schema::hasColumn('customers', 'credit_amount')) {
            DB::table('customers')->where('credit_amount', '>', 0)
                ->where(fn ($query) => $query->whereNull('credit_limit')->orWhere('credit_limit', 0))
                ->update(['credit_limit' => DB::raw('credit_amount')]);
        }
    }

    /** The limits that were carried over stay: credit_amount still holds the same figure. */
    public function down(): void
    {
        if (Schema::hasColumn('customers', 'other_number')) {
            Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('other_number'));
        }
    }
};
