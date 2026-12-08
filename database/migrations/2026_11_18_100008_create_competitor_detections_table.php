<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competitor_detections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('probe_run_id')->unique()->constrained('probe_runs')->cascadeOnDelete();
            $table->json('names_json');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competitor_detections');
    }
};
