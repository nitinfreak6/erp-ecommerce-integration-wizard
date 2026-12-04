<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_sessions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();

            // Step 1
            $table->foreignId('source_platform_id')->nullable()->constrained('platforms')->nullOnDelete();
            $table->foreignId('target_platform_id')->nullable()->constrained('platforms')->nullOnDelete();
            $table->json('entities')->nullable();          // products | orders | inventory | fulfilment

            // Wizard state
            $table->unsignedTinyInteger('current_step')->default(1);
            $table->string('status', 20)->default('in_progress')->index(); // in_progress | completed | abandoned | blocked

            // Steps 4 and 5: credentials are encrypted at rest and purged after the run
            $table->text('source_credentials')->nullable();
            $table->text('target_credentials')->nullable();
            $table->timestamp('source_verified_at')->nullable();
            $table->timestamp('target_verified_at')->nullable();

            // Step 6
            $table->json('mapping')->nullable();           // warehouse, price list, tax code, channel
            $table->json('selection')->nullable();         // chosen records / counts

            // Save and finish later
            $table->string('resume_token', 64)->nullable()->unique();
            $table->timestamp('reminder_1h_sent_at')->nullable();
            $table->timestamp('reminder_24h_sent_at')->nullable();
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamp('credentials_purged_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_sessions');
    }
};
