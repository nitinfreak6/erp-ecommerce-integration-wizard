<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * About you and your business became one screen, so the journey has seven steps instead of eight.
 * A session that was on the old business step (3) is on the combined screen (2); later steps move down one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sync_sessions')->where('current_step', '>=', 3)->decrement('current_step');
    }

    public function down(): void
    {
        DB::table('sync_sessions')->where('current_step', '>=', 3)->increment('current_step');
    }
};
