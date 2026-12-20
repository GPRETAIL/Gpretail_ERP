<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a direct purchase is paid: CREDIT (the default, as before), CASH, CHEQUE, UPI, BANK_TRANSFER or PART
 * (some paid now, the rest on credit), with the supplier's credit days and the due date they give.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('direct_purchases', function (Blueprint $table) {
            if (! Schema::hasColumn('direct_purchases', 'payment_type')) {
                $table->string('payment_type', 16)->nullable()->after('payment_status');
            }
            if (! Schema::hasColumn('direct_purchases', 'credit_days')) {
                $table->unsignedSmallInteger('credit_days')->nullable()->after('payment_type');
            }
            if (! Schema::hasColumn('direct_purchases', 'due_date')) {
                $table->date('due_date')->nullable()->after('credit_days');
            }
        });
    }

    public function down(): void
    {
        Schema::table('direct_purchases', function (Blueprint $table) {
            foreach (['due_date', 'credit_days', 'payment_type'] as $column) {
                if (Schema::hasColumn('direct_purchases', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
