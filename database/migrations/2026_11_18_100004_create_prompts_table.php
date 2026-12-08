<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prompts', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->text('canonical_text');
            $table->string('intent_class', 80)->nullable();
            $table->json('entities')->nullable();
            $table->string('bank_version', 40);
            $table->string('tier', 20)->default('core');
            $table->string('language', 20)->default('en');
            $table->foreignId('brand_id')->nullable()->constrained('brands')->nullOnDelete();
            $table->foreignId('topic_id')->nullable()->constrained('topics')->nullOnDelete();
            $table->string('country')->nullable();
            $table->boolean('is_branded')->default(false);
            $table->timestamps();

            $table->index(['bank_version', 'tier'], 'prompts_bank_tier_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prompts');
    }
};
