<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Files added to a transport entry (LR copy, package slip). The store is the entry's own. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('transport_entry_attachments'); // Left half made by a run that stopped: nothing is in it before this has finished.
        Schema::create('transport_entry_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transport_entry_id')->constrained('transport_entries')->cascadeOnDelete();
            $table->string('file_name');
            $table->string('file_type', 50)->nullable();
            $table->string('file_path');
            $table->string('mime', 100)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transport_entry_attachments');
    }
};
