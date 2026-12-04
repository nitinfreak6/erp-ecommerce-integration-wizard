<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platforms', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();           // matches the connector slug in config/connectors.php
            $table->string('name');
            $table->string('type', 10)->index();        // erp | ecom
            $table->string('status', 20)->default('active')->index(); // active | coming_soon | hidden
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->json('entities')->nullable();       // entities offered for this platform (admin can narrow)
            $table->json('mapping_defaults')->nullable(); // match keys and the choices a visitor sees
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platforms');
    }
};
