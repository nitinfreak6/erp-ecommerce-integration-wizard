<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email')->index();
            $table->string('company')->nullable();
            $table->string('job_title')->nullable();

            // Step 3: business details
            $table->unsignedInteger('sku_count')->nullable();
            $table->unsignedInteger('monthly_orders')->nullable();
            $table->json('channels')->nullable();
            $table->string('timeline', 50)->nullable();

            // Scoring and routing
            $table->unsignedSmallInteger('score')->default(0);
            $table->string('temperature', 10)->nullable()->index();   // hot | warm | cold
            $table->string('status', 30)->default('new')->index();    // new | waitlist | support_requested | over_limit | engaged | converted
            $table->string('waitlist_platform')->nullable();
            $table->unsignedInteger('topup_records')->default(0);     // extra free records granted to this lead
            $table->boolean('needs_support')->default(false);
            $table->timestamp('hot_alert_sent_at')->nullable();
            $table->timestamp('followup_sent_at')->nullable();
            $table->string('campaign')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leads');
    }
};
