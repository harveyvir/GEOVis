<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Minimal platform-stats wiring for the Douyin snapshot importer
 * (Track B3): one row per collected Douyin video, linked to the Citation
 * that referenced it where one exists. The brand link is indirect —
 * citation -> probe run -> prompt -> brand — so there is no brand_id
 * column here.
 *
 * Counts are stored as strings, not integers: the collector reads them
 * from the DOM, where Douyin renders them with Chinese unit suffixes
 * (e.g. "12.3万", "1.2亿"). Parsing them into integers would lose the
 * displayed value and its rounding; normalization belongs in the
 * metrics layer, not the import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('citation_id')->nullable()->constrained('citations')->nullOnDelete();
            $table->string('platform', 40)->default('douyin');
            $table->string('video_id', 64)->unique();
            $table->text('url');
            $table->text('title')->nullable();
            $table->text('description')->nullable();
            $table->string('author_name', 255)->nullable();
            $table->string('author_followers', 40)->nullable();
            $table->string('author_likes_received', 40)->nullable();
            $table->string('likes', 40)->nullable();
            $table->string('comments', 40)->nullable();
            $table->string('favorites', 40)->nullable();
            $table->string('shares', 40)->nullable();
            $table->string('state', 40)->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->index(['platform', 'captured_at'], 'platform_posts_platform_captured_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_posts');
    }
};
