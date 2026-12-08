<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mentions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('probe_run_id')->constrained('probe_runs')->cascadeOnDelete();
            $table->string('entity', 255);
            $table->string('entity_type', 40)->nullable();
            $table->integer('position')->nullable();
            $table->boolean('linked')->default(false);
            $table->string('sentiment', 20)->nullable();
            $table->text('claim_text')->nullable();
            $table->foreignId('competitor_id')->nullable()->constrained('competitors')->nullOnDelete();
            $table->timestamps();

            $table->index(['probe_run_id', 'entity'], 'mentions_run_entity_idx');
            $table->unique(['probe_run_id', 'entity', 'position'], 'mentions_run_entity_pos_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mentions');
    }
};
