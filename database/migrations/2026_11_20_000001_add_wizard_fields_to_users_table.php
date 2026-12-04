<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Visitors sign in with a magic link, so a password is optional.
            $table->string('password')->nullable()->change();
            $table->string('role', 20)->default('visitor')->after('email')->index(); // visitor | admin
            $table->string('company')->nullable()->after('role');
            $table->string('job_title')->nullable()->after('company');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'company', 'job_title']);
        });
    }
};
