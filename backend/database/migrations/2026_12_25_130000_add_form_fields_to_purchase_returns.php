<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the Purchase Return page asks for, and the parts of its Total. tax_amount is all the GST of the return
 * (goods and packing) and is part of total_amount. Without a tax_amount it is a return from before this: its
 * total_amount is quantity x rate, and any GST on its lines comes on top.
 */
return new class extends Migration
{
    /** @return array<string, Closure(Blueprint): mixed> */
    private function header(): array
    {
        return [
            'type' => fn (Blueprint $table) => $table->string('type', 50)->nullable(),
            'mode' => fn (Blueprint $table) => $table->string('mode', 20)->nullable(),
            'stock_location' => fn (Blueprint $table) => $table->string('stock_location')->nullable(),
            'ship_to_store_id' => fn (Blueprint $table) => $table->foreignId('ship_to_store_id')->nullable()->constrained('stores')->nullOnDelete(),
            'agent_id' => fn (Blueprint $table) => $table->foreignId('agent_id')->nullable()->constrained('agents')->nullOnDelete(),
            'transport_id' => fn (Blueprint $table) => $table->foreignId('transport_id')->nullable()->constrained('transports')->nullOnDelete(),
            'tax_id' => fn (Blueprint $table) => $table->foreignId('tax_id')->nullable()->constrained('taxes')->nullOnDelete(),
            'lr_no' => fn (Blueprint $table) => $table->string('lr_no', 100)->nullable(),
            'lr_date' => fn (Blueprint $table) => $table->date('lr_date')->nullable(),
            'subtotal' => fn (Blueprint $table) => $table->decimal('subtotal', 15, 2)->nullable(),
            'discount_amount' => fn (Blueprint $table) => $table->decimal('discount_amount', 15, 2)->nullable(),
            'packing_price' => fn (Blueprint $table) => $table->decimal('packing_price', 15, 2)->nullable(),
            'packing_tax_amount' => fn (Blueprint $table) => $table->decimal('packing_tax_amount', 15, 2)->nullable(),
            'tax_amount' => fn (Blueprint $table) => $table->decimal('tax_amount', 15, 2)->nullable(),
        ];
    }

    /** @return array<string, Closure(Blueprint): mixed> */
    private function lines(): array
    {
        return [
            'discount_perc' => fn (Blueprint $table) => $table->decimal('discount_perc', 8, 2)->nullable(),
            'discount_amount' => fn (Blueprint $table) => $table->decimal('discount_amount', 15, 2)->nullable(),
            'tax_perc' => fn (Blueprint $table) => $table->decimal('tax_perc', 8, 2)->nullable(),
        ];
    }

    public function up(): void
    {
        foreach (['purchase_returns' => $this->header(), 'purchase_return_items' => $this->lines()] as $name => $columns) {
            $missing = array_filter($columns, fn (string $column) => ! Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);
            if ($missing) {
                Schema::table($name, function (Blueprint $table) use ($missing) {
                    foreach ($missing as $add) {
                        $add($table);
                    }
                });
            }
        }
        // A run that stopped between a column and its key leaves the key out.
        $linked = array_merge(...array_column(Schema::getForeignKeys('purchase_returns'), 'columns') ?: [[]]);
        foreach (['ship_to_store_id' => 'stores', 'agent_id' => 'agents', 'transport_id' => 'transports', 'tax_id' => 'taxes'] as $column => $on) {
            if (! in_array($column, $linked, true)) {
                Schema::table('purchase_returns', fn (Blueprint $table) => $table->foreign($column)->references('id')->on($on)->nullOnDelete());
            }
        }
    }

    public function down(): void
    {
        foreach (['purchase_return_items' => $this->lines(), 'purchase_returns' => $this->header()] as $name => $columns) {
            $present = array_filter(array_keys($columns), fn (string $column) => Schema::hasColumn($name, $column));
            Schema::table($name, function (Blueprint $table) use ($present) {
                foreach ($present as $column) {
                    str_ends_with($column, '_id') ? $table->dropConstrainedForeignId($column) : $table->dropColumn($column);
                }
            });
        }
    }
};
