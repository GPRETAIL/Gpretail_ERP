<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the sales user chose for the bill on Sales on Approval and the bill made from it needs: credit sale, IGST with
 * its place of supply, and the salesperson of each line.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'sales_approvals' => ['is_credit' => 'boolean', 'igst' => 'boolean', 'place_of_supply_state_id' => 'unsignedBigInteger'],
        'sales_approval_items' => ['sales_man_id' => 'unsignedBigInteger', 'sales_man_name' => 'string'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $type) {
                if (! Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->{$type}($column)->nullable());
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
                }
            }
        }
    }
};
