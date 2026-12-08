<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 160);
            $table->string('language', 20)->default('zh-CN');
            $table->text('description')->nullable();
            $table->text('tone_of_voice')->nullable();
            $table->json('prohibited_claims')->nullable();
            $table->json('default_disclosures')->nullable();
            $table->boolean('enabled')->default(true)->index();
            $table->string('website_url')->nullable();
            $table->json('domains')->nullable();
            $table->json('aliases')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('brands');
    }
};
