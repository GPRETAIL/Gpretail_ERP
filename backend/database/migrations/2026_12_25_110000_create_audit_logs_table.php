<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Settings > Change Log: who deleted, cancelled or changed what, with a copy of the document as it was. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('audit_logs'); // Left half made by a run that stopped: nothing is in it before this has finished.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // The same entry after a restore on another server, where its id may be taken.
            // No foreign keys: an entry stays when the user, the store or the record it tells about is removed.
            $table->unsignedBigInteger('store_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('action', 20);
            $table->string('subject', 60); // The table of the record.
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('label')->nullable(); // Bill number or name, as it was.
            $table->decimal('amount', 15, 2)->nullable();
            $table->json('field_changes')->nullable();
            $table->json('document')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('source', 20);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['store_id', 'id']);
            $table->index(['store_id', 'created_at']);
            $table->index(['subject', 'record_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
