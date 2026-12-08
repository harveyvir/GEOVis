<?php

namespace Tests\Feature\GeoVis\Import;

use App\Jobs\DetectCompetitorsJob;
use App\Models\Brand;
use App\Models\Citation;
use App\Models\CompetitorDetection;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * `geovis:import-doubao`: Doubao extraction-directory import.
 *
 * Fixtures (tests/Fixtures/doubao-extraction/) mirror the extractor's
 * `doubao-extraction-v2` schema: two observations — one complete with a
 * matched panel, a registry mention, and a candidate mention; one
 * answer-timeout with an unavailable panel and no answer.
 */
class DoubaoExtractionImporterTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([DetectCompetitorsJob::class]);

        $this->brand = Brand::query()->create(['name' => 'Fixture Brand']);
    }

    private function fixtureDir(): string
    {
        return base_path('tests/Fixtures/doubao-extraction');
    }

    public function test_full_import_maps_observations_citations_and_mentions(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => $this->fixtureDir(),
            '--brand-id' => $this->brand->id,
        ])->assertSuccessful();

        $this->assertSame(2, ProbeRun::query()->count());
        $this->assertSame(2, Prompt::query()->count());
        $this->assertSame(2, Citation::query()->count());
        $this->assertSame(1, Mention::query()->count());
        $this->assertSame(1, CompetitorDetection::query()->count());

        $run = ProbeRun::query()->where('external_id', '20261013T120000Z--account-0--prompt-01--a1b2c3d4')->firstOrFail();
        $this->assertSame('doubao', $run->assistant);
        $this->assertSame(ProbeRun::PROVIDER_DOUBAO_WEB, $run->provider_type);
        $this->assertSame('web', $run->channel);
        $this->assertSame('account-0', $run->account_cohort);
        $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('complete', $run->completion_state);
        $this->assertSame('RoboClean 的导航不错，DustBot 的续航也很好。', $run->answer_text);
        $this->assertSame('doubao-extraction-v2', $run->parser_version);
        $this->assertSame('20261013T120000Z--account-0--prompt-01--a1b2c3d4.json', $run->raw_capture_path);
        $this->assertSame('哪个品牌的扫地机器人最好？', $run->keyword);
        $this->assertNull($run->error_message);
        $this->assertSame('2026-10-13 12:05:00', $run->completed_at->format('Y-m-d H:i:s'));

        // The provider mapping puts web runs in the doubao sample.
        $this->assertSame('doubao', ProbeRun::assistantForProvider(ProbeRun::PROVIDER_DOUBAO_WEB));
        // The API collect path is untouched: Doubao still probes via Ark.
        $this->assertSame(ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES, ProbeRun::providerForAssistant('doubao'));

        // analysis_json preserves the panel summary, raw hash, and
        // answer-structure provenance.
        $analysis = $run->analysis_json;
        $this->assertSame('matched', $analysis['reference_summary']['count_reconciliation']);
        $this->assertSame(2, $analysis['reference_summary']['captured_card_count']);
        $this->assertTrue($analysis['reference_summary']['source_metric_eligible']);
        $this->assertSame('0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef', $analysis['raw_sha256']);
        $this->assertSame('captured', $analysis['answer']['structure_state']);
        $this->assertTrue($analysis['answer']['boundary_review_required']);
        $this->assertNull($analysis['answer']['snapshot_start']);

        // The full observation row is preserved for audit.
        $this->assertSame('20261013T120000Z--account-0--prompt-01--a1b2c3d4', $run->raw_response_json['observation_id']);
        $this->assertSame('discovery', $run->raw_response_json['prompt']['purpose']);

        // Prompt find-or-create: intent from the row, import bank version.
        $prompt = $run->prompt;
        $this->assertSame('哪个品牌的扫地机器人最好？', $prompt->canonical_text);
        $this->assertSame('comparison', $prompt->intent_class);
        $this->assertSame('doubao-web-import', $prompt->bank_version);
        $this->assertSame('zh', $prompt->language);
        $this->assertSame($this->brand->id, $prompt->brand_id);

        // Citations: 0-based position, 1-based rank, canonical URL.
        $citations = $run->citations()->orderBy('position')->get();
        $this->assertSame(0, $citations[0]->position);
        $this->assertSame(1, $citations[0]->rank);
        $this->assertSame('https://www.iesdouyin.com/share/video/7123456789012345678/', $citations[0]->url);
        $this->assertSame('www.iesdouyin.com', $citations[0]->domain);
        $this->assertSame('url:0123456789abcdef0123', $citations[0]->citation_key);
        $this->assertSame('抖音视频：扫地机器人选购指南', $citations[0]->content_excerpt);
        $this->assertSame('linked', $citations[0]->metadata_json['link_state']);
        $this->assertSame('https://www.iesdouyin.com/share/video/7123456789012345678/?utm_source=copy_link', $citations[0]->metadata_json['observed_url']);
        $this->assertSame(1, $citations[0]->metadata_json['display_position']);
        $this->assertNull($citations[0]->media_type);
        $this->assertNull($citations[0]->source_class);
        $this->assertSame(1, $citations[1]->position);
        $this->assertSame(2, $citations[1]->rank);

        // Registry mention -> Mention row with the extractor's offsets.
        $mention = $run->mentions()->firstOrFail();
        $this->assertSame('RoboClean', $mention->entity);
        $this->assertSame('brand', $mention->entity_type);
        $this->assertSame(0, $mention->position);
        $this->assertFalse($mention->linked);
        $this->assertNull($mention->sentiment);
        $this->assertSame('RoboClean', $mention->claim_text);

        // The failed observation: failed status, no answer text, no
        // citations or mentions, error message recorded.
        $failed = ProbeRun::query()->where('external_id', '20261013T121000Z--account-0--prompt-02--e5f6a7b8')->firstOrFail();
        $this->assertSame(ProbeRun::STATUS_FAILED, $failed->status);
        $this->assertSame('timeout', $failed->completion_state);
        $this->assertNull($failed->answer_text);
        $this->assertNotNull($failed->error_message);
        $this->assertSame('unavailable', $failed->analysis_json['reference_summary']['capture_state']);
        $this->assertSame(0, $failed->citations()->count());
        $this->assertSame(0, $failed->mentions()->count());
    }

    public function test_candidate_mentions_become_detections_not_mentions(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => $this->fixtureDir(),
            '--brand-id' => $this->brand->id,
        ])->assertSuccessful();

        $this->assertSame(0, Mention::query()->where('entity', 'DustBot')->count());

        $detection = CompetitorDetection::query()->where('name', 'DustBot')->firstOrFail();
        $this->assertSame('doubao_import', $detection->model_id);
        $provenance = json_decode((string) $detection->raw_response, true);
        $this->assertSame('doubao_import', $provenance['source']);
        $this->assertSame('candidate:0123456789abcdef', $provenance['brand_id']);
        $this->assertSame('DustBot', $provenance['raw_span']);
        $this->assertSame(16, $provenance['start']);
        $this->assertSame(23, $provenance['end']);
        $this->assertSame('semantic_discovery_unreviewed', $provenance['resolution_confidence']);
    }

    public function test_reimport_is_idempotent(): void
    {
        $args = ['--dir' => $this->fixtureDir(), '--brand-id' => $this->brand->id];

        $this->artisan('geovis:import-doubao', $args)->assertSuccessful();
        $this->artisan('geovis:import-doubao', $args)
            ->assertSuccessful()
            ->expectsOutputToContain('observations skipped (already imported): 2');

        $this->assertSame(2, ProbeRun::query()->count());
        $this->assertSame(2, Prompt::query()->count());
        $this->assertSame(2, Citation::query()->count());
        $this->assertSame(1, Mention::query()->count());
        $this->assertSame(1, CompetitorDetection::query()->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => $this->fixtureDir(),
            '--brand-id' => $this->brand->id,
            '--dry-run' => true,
        ])->assertSuccessful()
            ->expectsOutputToContain('observations created: 2')
            ->expectsOutputToContain('citations created: 2')
            ->expectsOutputToContain('mentions created: 1')
            ->expectsOutputToContain('candidate detections created: 1');

        $this->assertSame(0, ProbeRun::query()->count());
        $this->assertSame(0, Prompt::query()->count());
        $this->assertSame(0, Citation::query()->count());
        $this->assertSame(0, Mention::query()->count());
        $this->assertSame(0, CompetitorDetection::query()->count());
    }

    public function test_invalid_manifest_fails_loudly(): void
    {
        $dir = sys_get_temp_dir().'/geovis-import-test-'.uniqid();
        File::copyDirectory($this->fixtureDir(), $dir);
        File::put($dir.'/manifest.json', json_encode(['schema_version' => 'doubao-extraction-v1']));

        try {
            $this->artisan('geovis:import-doubao', [
                '--dir' => $dir,
                '--brand-id' => $this->brand->id,
            ])->assertFailed();
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame(0, ProbeRun::query()->count());
    }

    public function test_missing_directory_fails(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => $this->fixtureDir().'/does-not-exist',
            '--brand-id' => $this->brand->id,
        ])->assertFailed();

        $this->assertSame(0, ProbeRun::query()->count());
    }

    public function test_unknown_brand_fails(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => $this->fixtureDir(),
            '--brand-id' => 999999,
        ])->assertFailed();

        $this->assertSame(0, ProbeRun::query()->count());
    }
}
