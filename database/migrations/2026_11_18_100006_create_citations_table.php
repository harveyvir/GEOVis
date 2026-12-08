<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('citations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('probe_run_id')->constrained('probe_runs')->cascadeOnDelete();
            $table->string('source_type', 80)->default('web');
            $table->string('citation_key', 40)->nullable();
            $table->string('title', 500)->nullable();
            $table->text('url')->nullable();
            $table->string('domain', 255)->nullable();
            $table->string('site_name', 255)->nullable();
            $table->text('snippet')->nullable();
            $table->text('summary')->nullable();
            $table->text('content_excerpt')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->unsignedInteger('rank')->nullable();
            $table->double('rank_score')->nullable();
            $table->string('authority_level', 80)->nullable();
            $table->json('metadata_json')->nullable();
            $table->string('platform_id', 500)->nullable();
            $table->string('media_type', 80)->nullable();
            $table->string('source_class', 40)->nullable();
            $table->string('source_platform', 80)->nullable();
            $table->float('confidence')->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->integer('position')->nullable();
            $table->timestamps();

            $table->index(['probe_run_id', 'source_class'], 'citations_run_class_idx');
            $table->index(['probe_run_id', 'position'], 'citations_run_position_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('citations');
    }
};
