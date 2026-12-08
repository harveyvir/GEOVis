<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use App\Services\GeoVis\Reports\ReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

class BrandScopedMetricsTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private Brand $other;

    private array $seeded;

    private ProbeRun $foreign;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seeded = MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');
        $this->brand = Brand::query()->create(['name' => MetricsFixture::BRAND, 'domains' => MetricsFixture::BRAND_DOMAINS]);
        Prompt::query()->update(['brand_id' => $this->brand->id]);
        $this->other = Brand::query()->create(['name' => 'NovaHome']);
        $prompt = $this->seeded['prompt1']->replicate();
        $prompt->uuid = (string) Str::uuid();
        $prompt->brand_id = $this->other->id;
        $prompt->intent_class = 'foreign_intent';
        $prompt->save();
        $this->foreign = $this->seeded['runs']['g1']->replicate();
        $this->foreign->uuid = (string) Str::uuid();
        $this->foreign->prompt_id = $prompt->id;
        $this->foreign->answer_text = 'AeroPure and Exclusive Rival';
        $this->foreign->save();
        $this->foreign->mentions()->create(['entity' => 'AeroPure', 'entity_type' => 'competitor', 'position' => 0]);
        $this->foreign->citations()->create(['url' => 'https://foreign-only.test/article', 'domain' => 'foreign-only.test', 'source_class' => 'earned']);
        $this->foreign->citations()->create(['url' => 'https://exclusive-rival.test', 'domain' => 'exclusive-rival.test', 'source_class' => 'competitor']);
    }

    public function test_metrics_and_daily_aggregation_use_only_the_selected_brands_runs(): void
    {
        foreach (['all_runs', 'per_day'] as $base) {
            $own = app(MetricsService::class)->computeAll('gpt', $this->brand->name, [], MetricsFixture::BRAND_DOMAINS, $base);
            $this->assertSame(5, $own['n_answers']);
            $this->assertSame(6, $own['n_runs']);
            $this->assertEqualsWithDelta(0.4, $own['mention_rate']['rate'], 1e-9);
            $other = app(MetricsService::class)->computeAll('gpt', $this->other->name, [], null, $base);
            $this->assertSame(1, $other['n_answers']);
            $this->assertSame(1, $other['n_runs']);
        }
        $empty = Brand::query()->create(['name' => 'No runs yet']);
        $this->assertSame(0, app(MetricsService::class)->computeAll('gpt', $empty->name)['n_answers']);
    }

    public function test_sample_preserves_brand_scope_when_changing_date_or_prompt_filters(): void
    {
        $sample = new Sample('gpt', channel: 'api', brandId: $this->brand->id);
        $this->assertSame(5, $sample->withDate('2026-11-10')->answeredRuns()->count());
        $foreignPrompt = $sample->withPromptIds([$this->foreign->prompt_id]);
        $this->assertSame(0, $foreignPrompt->answeredRuns()->count());
        $this->assertSame(6, $foreignPrompt->allRuns()->count());
        $this->assertSame($this->brand->id, $sample->withDate(null)->withPromptIds(null)->brandId);
    }

    public function test_sources_and_gaps_do_not_include_foreign_answers_domains_or_intents(): void
    {
        $sources = app(SourceMetrics::class)->domainBoard(new Sample('gpt', brandId: $this->brand->id));
        $this->assertSame(14, $sources['n']);
        $this->assertNotContains('foreign-only.test', array_column($sources['domains'], 'domain'));
        $gaps = app(MetricsService::class)->gapAnalysis('gpt', $this->brand->name, MetricsFixture::COMPETITORS);
        $this->assertSame(3, $gaps['n_lost_answers']);
        $this->assertNotContains($this->foreign->uuid, array_column($gaps['lost_answers'], 'probe_run_id'));
        $this->assertNotContains('foreign_intent', array_column($gaps['topic_gaps'], 'intent_class'));
        $this->assertNotContains('foreign-only.test', array_column($gaps['source_gaps'], 'domain'));
        $other = app(MetricsService::class)->gapAnalysis('gpt', $this->other->name, ['AeroPure']);
        $this->assertSame(1, $other['n_lost_answers']);
    }

    public function test_foreign_mentions_and_citations_do_not_change_the_never_cited_gap(): void
    {
        $competitor = Competitor::query()->create(['name' => 'Exclusive Rival', 'brand_id' => $this->brand->id, 'domains' => ['exclusive-rival.test']]);
        $this->foreign->mentions()->create(['entity' => $competitor->name, 'entity_type' => 'competitor', 'position' => 13]);
        $metrics = app(MetricsService::class);
        $this->assertSame([], $metrics->recommendedNeverCited('gpt', [$competitor], brandId: $this->brand->id));
        $this->seeded['runs']['g1']->mentions()->create(['entity' => $competitor->name, 'entity_type' => 'competitor', 'position' => 180]);
        $this->assertCount(1, $metrics->recommendedNeverCited('gpt', [$competitor], brandId: $this->brand->id));
    }

    public function test_dashboard_and_api_sources_observe_the_same_brand_scope(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard.sources', ['brand' => $this->brand->id]))
            ->assertOk()->assertViewHas('domainBoard', fn ($board): bool => $board['n'] === 14);
        $token = $user->createToken('test')->plainTextToken;
        $this->withToken($token)->getJson(route('api.v1.brands.sources', ['brand' => $this->other->id, 'assistant' => 'gpt']))
            ->assertOk()->assertJsonPath('domain_board.n', 2);
        $this->withToken($token)->getJson(route('api.v1.brands.metrics', ['brand' => $this->brand->id, 'assistant' => 'gpt']))
            ->assertOk()->assertJsonPath('n_answers', 5)->assertJsonPath('n_runs', 6);
    }

    public function test_new_reports_keep_metric_and_source_counts_brand_scoped(): void
    {
        $report = app(ReportService::class)->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));
        $gpt = $report->payload['assistants']['gpt'];
        $this->assertSame(5, $gpt['metrics']['n_answers']);
        $this->assertSame(14, $gpt['top_sources']['n']);
        $this->assertNotContains('foreign-only.test', array_column($gpt['top_sources']['domains'], 'domain'));
    }
}
