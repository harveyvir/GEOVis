<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topics', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->string('name');
            $table->string('intent')->nullable();
            $table->timestamps();

            $table->index(['brand_id', 'name'], 'topics_brand_name_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topics');
    }
};
