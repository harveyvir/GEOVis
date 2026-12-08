<?php

namespace Tests\Feature\GeoVis;

use App\Models\Competitor;
use App\Models\Mention;
use App\Models\Prompt;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The P1 schema contract: all 8 canonical tables, folded base + layered
 * columns, the named indexes, and the foreign keys. Runs on SQLite
 * (PHPUnit) and is additionally verified by migrate:fresh on Postgres.
 *
 * The Doubao web import (feature/doubao-web-import) extends it: the
 * `channel`/`external_id` columns on probe_runs and the `platform_posts`
 * table for imported Douyin video metadata.
 */
class SchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_creates_all_tables(): void
    {
        foreach (['brands', 'topics', 'prompts', 'probe_runs', 'citations', 'mentions', 'competitors', 'competitor_detections', 'reports', 'platform_posts'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Table {$table} is missing.");
        }
    }

    public function test_schema_columns_match_contract(): void
    {
        $this->assertSame(
            ['id', 'name', 'language', 'description', 'tone_of_voice', 'prohibited_claims', 'default_disclosures', 'enabled', 'website_url', 'domains', 'aliases', 'created_at', 'updated_at', 'brand_understanding_json', 'active_bank_version'],
            Schema::getColumnListing('brands'),
        );

        $this->assertSame(
            ['id', 'brand_id', 'name', 'intent', 'created_at', 'updated_at'],
            Schema::getColumnListing('topics'),
        );

        $this->assertSame(
            ['id', 'uuid', 'canonical_text', 'intent_class', 'entities', 'bank_version', 'tier', 'language', 'brand_id', 'topic_id', 'country', 'is_branded', 'created_at', 'updated_at'],
            Schema::getColumnListing('prompts'),
        );

        $this->assertSame(
            ['id', 'uuid', 'keyword', 'provider_type', 'provider_key', 'model_id', 'status', 'answer_text', 'locale', 'latency_ms', 'usage_json', 'analysis_json', 'raw_request_json', 'raw_response_json', 'error_message', 'started_at', 'completed_at', 'assistant', 'prompt_id', 'account_cohort', 'device_profile', 'raw_capture_path', 'parser_version', 'completion_state', 'created_at', 'updated_at', 'competitor_detection_at', 'channel', 'external_id'],
            Schema::getColumnListing('probe_runs'),
        );

        $this->assertSame(
            ['id', 'probe_run_id', 'source_type', 'citation_key', 'title', 'url', 'domain', 'site_name', 'snippet', 'summary', 'content_excerpt', 'published_at', 'rank', 'rank_score', 'authority_level', 'metadata_json', 'platform_id', 'media_type', 'source_class', 'source_platform', 'confidence', 'failure_reason', 'position', 'created_at', 'updated_at'],
            Schema::getColumnListing('citations'),
        );

        $this->assertSame(
            ['id', 'probe_run_id', 'entity', 'entity_type', 'position', 'linked', 'sentiment', 'claim_text', 'competitor_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('mentions'),
        );

        $this->assertSame(
            ['id', 'name', 'aliases', 'domains', 'is_active', 'source', 'status', 'mentions_30d', 'brand_id', 'created_at', 'updated_at'],
            Schema::getColumnListing('competitors'),
        );

        $this->assertSame(
            ['id', 'probe_run_id', 'created_at', 'updated_at', 'name', 'raw_response', 'model_id'],
            Schema::getColumnListing('competitor_detections'),
        );

        $this->assertSame(
            ['id', 'brand_id', 'type', 'period_start', 'period_end', 'payload', 'generated_at', 'created_at', 'updated_at'],
            Schema::getColumnListing('reports'),
        );

        $this->assertSame(
            ['id', 'citation_id', 'platform', 'video_id', 'url', 'title', 'description', 'author_name', 'author_followers', 'author_likes_received', 'likes', 'comments', 'favorites', 'shares', 'state', 'captured_at', 'metadata_json', 'created_at', 'updated_at'],
            Schema::getColumnListing('platform_posts'),
        );
    }

    public function test_dropped_legacy_columns_are_absent(): void
    {
        // The legacy free-text `prompt` column is gone: prompt text is
        // reachable via the prompt() relation, and nothing reads run->prompt.
        $this->assertFalse(Schema::hasColumn('probe_runs', 'prompt'));
        $this->assertFalse(Schema::hasColumn('probe_runs', 'parent_run_id'));
        $this->assertFalse(Schema::hasColumn('probe_runs', 'ai_model_id'));
        $this->assertFalse(Schema::hasColumn('probe_runs', 'ai_source_provider_id'));
    }

    public function test_schema_indexes_match_contract(): void
    {
        $this->assertIndexExists('topics', 'topics_brand_name_idx');
        $this->assertIndexExists('prompts', 'prompts_bank_tier_idx');
        $this->assertIndexExists('probe_runs', 'probe_runs_assistant_status_created_idx');
        $this->assertIndexExists('citations', 'citations_run_class_idx');
        $this->assertIndexExists('citations', 'citations_run_position_idx');
        $this->assertIndexExists('mentions', 'mentions_run_entity_idx');
        $this->assertIndexExists('mentions', 'mentions_run_entity_pos_unique');
        $this->assertIndexExists('competitor_detections', 'competitor_detections_run_name_unique');
        $this->assertIndexExists('competitor_detections', 'competitor_detections_name_created_idx');
        $this->assertIndexExists('competitors', 'competitors_brand_name_unique');
        $this->assertIndexExists('reports', 'reports_brand_type_period_unique');
    }

    public function test_new_migrations_are_recorded(): void
    {
        foreach ([
            '2026_11_18_100001_create_brands_table',
            '2026_11_18_100002_create_topics_table',
            '2026_11_18_100003_create_competitors_table',
            '2026_11_18_100004_create_prompts_table',
            '2026_11_18_100005_create_probe_runs_table',
            '2026_11_18_100006_create_citations_table',
            '2026_11_18_100007_create_mentions_table',
            '2026_11_18_100008_create_competitor_detections_table',
            '2026_11_18_110001_add_brand_understanding_to_brands_table',
            '2026_11_18_120001_update_competitor_detections_for_p6',
            '2026_11_18_120002_create_reports_table',
        ] as $migration) {
            $this->assertTrue(
                DB::table('migrations')->where('migration', $migration)->exists(),
                "Migration {$migration} is not recorded.",
            );
        }
    }

    public function test_migrations_are_idempotent(): void
    {
        $before = DB::table('migrations')->count();

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);

        $this->assertSame($before, DB::table('migrations')->count());
        $this->assertTrue(Schema::hasTable('probe_runs'));
        $this->assertTrue(Schema::hasTable('mentions'));
    }

    public function test_foreign_keys_enforced(): void
    {
        // A mention referencing a nonexistent run must fail.
        try {
            Mention::query()->create([
                'probe_run_id' => 999999,
                'entity' => 'Lumina Air',
                'entity_type' => 'brand',
                'position' => 0,
            ]);
            $this->fail('Creating a mention with a nonexistent run id should fail.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // A prompt referencing a nonexistent brand must fail.
        try {
            Prompt::query()->create([
                'canonical_text' => 'What is the best air purifier?',
                'bank_version' => 'demo-1',
                'brand_id' => 999999,
            ]);
            $this->fail('Creating a prompt with a nonexistent brand id should fail.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        // A competitor referencing a nonexistent brand must fail.
        try {
            Competitor::query()->create([
                'name' => 'RivalPure',
                'brand_id' => 999999,
            ]);
            $this->fail('Creating a competitor with a nonexistent brand id should fail.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function assertIndexExists(string $table, string $name): void
    {
        $names = array_column(Schema::getIndexes($table), 'name');

        $this->assertContains($name, $names, "Index {$name} is missing on {$table}.");
    }
}
