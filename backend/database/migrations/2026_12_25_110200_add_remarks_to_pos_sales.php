<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The remarks typed on a credit bill at the till. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('pos_sales', 'remarks')) {
            Schema::table('pos_sales', fn (Blueprint $table) => $table->string('remarks', 500)->nullable()->after('is_credit'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pos_sales', 'remarks')) {
            Schema::table('pos_sales', fn (Blueprint $table) => $table->dropColumn('remarks'));
        }
    }
};
