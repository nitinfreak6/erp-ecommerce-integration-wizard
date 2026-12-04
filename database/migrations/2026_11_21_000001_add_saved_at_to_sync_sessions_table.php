<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_sessions', function (Blueprint $table) {
            // Set when the visitor chose "Save and finish later"; drives the 1h / 24h reminders.
            $table->timestamp('saved_at')->nullable()->after('last_activity_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('sync_sessions', function (Blueprint $table) {
            $table->dropColumn('saved_at');
        });
    }
};
