<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_session_id')->constrained()->cascadeOnDelete();
            $table->string('entity', 20);                   // products | orders | inventory | fulfilment
            $table->string('mode', 10);                     // dry_run | live
            $table->string('status', 20)->default('queued')->index(); // queued | running | completed | failed
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('created')->default(0);
            $table->unsignedInteger('skipped')->default(0); // duplicates
            $table->unsignedInteger('failed')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sync_run_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sync_run_id')->constrained()->cascadeOnDelete();
            $table->string('source_ref')->nullable();       // id in the source system
            $table->string('match_key')->nullable()->index(); // SKU / order ref / email
            $table->string('target_ref')->nullable();       // id in the target system
            $table->string('status', 20);                   // created | would_create | skipped_duplicate | failed
            $table->text('message')->nullable();            // reason, shown in the fix list
            $table->json('payload')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_run_records');
        Schema::dropIfExists('sync_runs');
    }
};
