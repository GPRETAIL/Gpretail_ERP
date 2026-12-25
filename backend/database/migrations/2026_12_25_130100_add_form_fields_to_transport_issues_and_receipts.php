<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What the Transport Issue and Transport Receipt pages ask for. The employee's name is kept beside the number. */
return new class extends Migration
{
    /** @return array<string, array<string, Closure(Blueprint): mixed>> */
    private function columns(): array
    {
        $money = fn (string $name) => fn (Blueprint $table) => $table->decimal($name, 15, 2)->nullable();

        return [
            'transport_issues' => [
                'collected_by_id' => fn (Blueprint $table) => $table->unsignedBigInteger('collected_by_id')->nullable(),
                'items' => fn (Blueprint $table) => $table->json('items')->nullable(),
            ],
            'transport_receipts' => [
                'received_by_id' => fn (Blueprint $table) => $table->unsignedBigInteger('received_by_id')->nullable(),
                'security_inward_no' => fn (Blueprint $table) => $table->string('security_inward_no', 100)->nullable(),
                'security_inward_date' => fn (Blueprint $table) => $table->date('security_inward_date')->nullable(),
                'bundles' => fn (Blueprint $table) => $table->decimal('bundles', 12, 2)->nullable(),
                'boxes' => fn (Blueprint $table) => $table->decimal('boxes', 12, 2)->nullable(),
                'weight' => fn (Blueprint $table) => $table->decimal('weight', 12, 3)->nullable(),
                'freight' => $money('freight'),
                'loading_charge_amount' => $money('loading_charge_amount'),
                'loading_charge_paid' => fn (Blueprint $table) => $table->boolean('loading_charge_paid')->nullable(),
                'freight_charge_amount' => $money('freight_charge_amount'),
                'freight_charge_paid' => fn (Blueprint $table) => $table->boolean('freight_charge_paid')->nullable(),
                'other_charges' => $money('other_charges'),
                'total_charges' => $money('total_charges'),
                'items' => fn (Blueprint $table) => $table->json('items')->nullable(),
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->columns() as $name => $columns) {
            $missing = array_filter($columns, fn (string $column) => ! Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);
            if ($missing) {
                Schema::table($name, function (Blueprint $table) use ($missing) {
                    foreach ($missing as $add) {
                        $add($table);
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach ($this->columns() as $name => $columns) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(array_values(array_filter(array_keys($columns), fn (string $column) => Schema::hasColumn($name, $column)))));
        }
    }
};
