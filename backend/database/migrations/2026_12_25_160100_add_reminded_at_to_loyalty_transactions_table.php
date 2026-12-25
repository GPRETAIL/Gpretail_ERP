<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** When the customer was told that these points expire, so a missed reminder is made up and none goes out twice. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('loyalty_transactions', 'reminded_at')) {
            Schema::table('loyalty_transactions', function (Blueprint $table) {
                $table->timestamp('reminded_at')->nullable()->after('expires_at');
            });
        }
        // Until now a reminder went out exactly 7 days before, at 01:30: these customers had theirs.
        $lastRun = now(config('app.business_timezone'))->subMinutes(90)->startOfDay();
        DB::table('loyalty_transactions')->whereNull('reminded_at')->whereNotNull('expires_at')->whereDate('expires_at', '<=', $lastRun->addDays(7)->toDateString())->update(['reminded_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('loyalty_transactions', 'reminded_at')) {
            Schema::table('loyalty_transactions', fn (Blueprint $table) => $table->dropColumn('reminded_at'));
        }
    }
};
