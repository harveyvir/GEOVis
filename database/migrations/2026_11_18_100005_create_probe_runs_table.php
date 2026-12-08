<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('probe_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('keyword', 255);
            $table->string('provider_type', 80);
            $table->string('provider_key', 80)->nullable();
            $table->string('model_id', 160)->nullable();
            $table->string('status', 40)->default('queued');
            $table->longText('answer_text')->nullable();
            $table->string('locale', 20)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->json('usage_json')->nullable();
            $table->json('analysis_json')->nullable();
            $table->json('raw_request_json')->nullable();
            $table->json('raw_response_json')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->string('assistant', 40)->nullable();
            $table->foreignId('prompt_id')->nullable()->constrained('prompts')->nullOnDelete();
            $table->string('account_cohort', 80)->nullable();
            $table->string('device_profile', 80)->nullable();
            $table->string('raw_capture_path', 500)->nullable();
            $table->string('parser_version', 80)->nullable();
            $table->string('completion_state', 40)->nullable();
            $table->timestamps();

            $table->index(['assistant', 'status', 'created_at'], 'probe_runs_assistant_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('probe_runs');
    }
};
