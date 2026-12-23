<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Settings > Application Settings: who last changed each setting of a store, and when. The values themselves are never kept here. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setting_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('store_id')->constrained()->cascadeOnDelete();
            $table->string('setting_key', 80);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable(); // As it was then, so it stays readable after the user is removed.
            $table->boolean('first_save')->default(false); // Nothing was saved for this setting before; it may still be the standard value.
            $table->timestamp('changed_at');
            $table->unique(['store_id', 'setting_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('setting_changes');
    }
};
