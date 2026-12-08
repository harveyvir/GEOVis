<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Scheduled insight reports (P6): one row per (brand, type, period).
     * `payload` is the frozen report JSON (per-assistant metrics, gaps,
     * top sources, competitor standings — see ReportService); the unique
     * pair makes regeneration idempotent instead of duplicating rows.
     * `generated_at` is when the payload was built (distinct from
     * `created_at`, which is when the row was first created).
     */
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->string('type', 20);
            $table->date('period_start');
            $table->date('period_end');
            $table->json('payload');
            $table->timestamp('generated_at')->nullable();
            $table->timestamps();
            $table->unique(['brand_id', 'type', 'period_start'], 'reports_brand_type_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};
