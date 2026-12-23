<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Store > Physical Stock Audit: count, review, approve. Counting never changes stock; approving changes it by the
 * difference found. physical_stock_counts keeps every scan with who made it; an undone scan is marked, not removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('physical_stocks', function (Blueprint $table) {
            $table->json('scope')->nullable()->after('status');              // {type, ids, label}; null = whole store
            $table->boolean('blind')->default(false)->after('scope');        // counters do not see the system stock
            $table->string('uncounted', 10)->nullable()->after('blind');     // keep | zero, chosen on approval
            $table->string('reason', 500)->nullable()->after('uncounted');
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->unsignedBigInteger('reversed_by')->nullable();
            $table->index(['store_id', 'status']);
        });
        Schema::table('physical_stock_items', function (Blueprint $table) {
            $table->string('line_key', 50)->nullable()->after('physical_stock_id');  // "product:variant"; variant 0 = none
            $table->unsignedBigInteger('last_movement_id')->default(0);      // newest stock movement when it was last counted
            $table->boolean('moved')->default(false);                        // sold or received between its first and last count
            $table->boolean('recount')->default(false);                      // sent back to be counted again
            $table->boolean('not_counted')->default(false);                  // nobody counted it; set to zero on approval
            $table->string('decision', 10)->nullable();                      // accept | skip, for a line the approver decided on
            $table->decimal('applied_qty', 15, 3)->nullable();               // what approval changed in stock
            $table->timestamp('reversed_at')->nullable();
            $table->unique(['physical_stock_id', 'line_key']);
        });
        Schema::create('physical_stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('physical_stock_id')->constrained('physical_stocks')->cascadeOnDelete();
            $table->foreignId('physical_stock_item_id')->constrained('physical_stock_items')->cascadeOnDelete();
            $table->unsignedBigInteger('barcode_id')->nullable();            // set for a single-piece label: counted once
            $table->decimal('quantity', 15, 3);
            $table->uuid('client_key');                                      // a retried scan is counted once
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->timestamps();
            $table->unique(['physical_stock_id', 'client_key']);
            $table->index(['physical_stock_item_id', 'voided_at']);
        });
        Schema::table('stores', function (Blueprint $table) {
            $table->json('stock_audit_settings')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn('stock_audit_settings'));
        Schema::dropIfExists('physical_stock_counts');
        Schema::table('physical_stock_items', function (Blueprint $table) {
            // The foreign key needs an index of its own before the combined one goes.
            $table->index('physical_stock_id');
            $table->dropUnique(['physical_stock_id', 'line_key']);
            $table->dropColumn(['line_key', 'last_movement_id', 'moved', 'recount', 'not_counted', 'decision', 'applied_qty', 'reversed_at']);
        });
        Schema::table('physical_stocks', function (Blueprint $table) {
            $table->index('store_id');
            $table->dropIndex(['store_id', 'status']);
            $table->dropColumn(['scope', 'blind', 'uncounted', 'reason', 'submitted_at', 'submitted_by', 'approved_at', 'approved_by', 'reversed_at', 'reversed_by']);
        });
    }
};
