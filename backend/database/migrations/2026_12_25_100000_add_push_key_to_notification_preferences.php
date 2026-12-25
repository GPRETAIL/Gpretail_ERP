<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The id Vynerix Admin knows a user's devices by. Filled only when the app key is replaced (security:replace-app-key). */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notification_preferences', 'push_key')) {
            Schema::table('notification_preferences', fn (Blueprint $table) => $table->string('push_key', 64)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('notification_preferences', fn (Blueprint $table) => $table->dropColumn('push_key'));
    }
};
