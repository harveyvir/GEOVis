<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * P6 reshapes competitor detection storage (see the P6 section of
     * the build log for the reasoning):
     *
     * - `competitor_detections` goes from one row per run (`names_json`)
     *   to one row per (run, name) occurrence: a `name` column plus the
     *   raw LLM response (`raw_response`) and model id for audit, with a
     *   (probe_run_id, name) unique pair enforcing the per-run dedupe.
     *   The P1 `probe_run_id` unique index goes away with it.
     * - `probe_runs` gains `competitor_detection_at`: the marker that a
     *   run has been through detection — including runs where detection
     *   found zero names (those leave no detection rows, so without the
     *   marker the daily job would re-detect them forever).
     * - `competitors.name` goes from globally unique to unique per brand:
     *   two brands can track a competitor with the same name. The
     *   service layer still matches names case-insensitively within a
     *   brand, so the DB uniqueness is the backstop, not the matcher.
     *
     * The steps run as separate `Schema::table` calls: SQLite rebuilds
     * the table for a column drop, and mixing an index drop into the
     * same call as the rebuild is not reliable there.
     */
    public function up(): void
    {
        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->dropUnique('competitor_detections_probe_run_id_unique');
        });

        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->dropColumn('names_json');
            $table->string('name', 120);
            $table->text('raw_response')->nullable();
            $table->string('model_id', 120)->nullable();
        });

        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->unique(['probe_run_id', 'name'], 'competitor_detections_run_name_unique');
            $table->index(['name', 'created_at'], 'competitor_detections_name_created_idx');
        });

        Schema::table('probe_runs', function (Blueprint $table): void {
            $table->timestamp('competitor_detection_at')->nullable();
        });

        Schema::table('competitors', function (Blueprint $table): void {
            $table->dropUnique('competitors_name_unique');
        });

        Schema::table('competitors', function (Blueprint $table): void {
            $table->unique(['brand_id', 'name'], 'competitors_brand_name_unique');
        });
    }

    public function down(): void
    {
        Schema::table('competitors', function (Blueprint $table): void {
            $table->dropUnique('competitors_brand_name_unique');
        });

        Schema::table('competitors', function (Blueprint $table): void {
            $table->unique('name', 'competitors_name_unique');
        });

        Schema::table('probe_runs', function (Blueprint $table): void {
            $table->dropColumn('competitor_detection_at');
        });

        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->dropUnique('competitor_detections_run_name_unique');
            $table->dropIndex('competitor_detections_name_created_idx');
        });

        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->dropColumn(['name', 'raw_response', 'model_id']);
            $table->json('names_json');
        });

        Schema::table('competitor_detections', function (Blueprint $table): void {
            $table->unique('probe_run_id', 'competitor_detections_probe_run_id_unique');
        });
    }
};
