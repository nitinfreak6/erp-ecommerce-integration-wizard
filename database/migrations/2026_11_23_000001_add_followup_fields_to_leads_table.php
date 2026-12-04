<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->timestamp('scored_at')->nullable()->after('temperature');   // when the lead got its current hot/warm/cold label
            $table->timestamp('unsubscribed_at')->nullable()->after('followup_sent_at'); // asked not to get follow-up emails
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn(['scored_at', 'unsubscribed_at']);
        });
    }
};
