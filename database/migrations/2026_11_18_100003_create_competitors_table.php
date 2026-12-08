<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competitors', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->json('aliases')->nullable();
            $table->json('domains')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('source', 20)->default('manual');
            $table->string('status', 20)->default('tracked');
            $table->integer('mentions_30d')->default(0);
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competitors');
    }
};
