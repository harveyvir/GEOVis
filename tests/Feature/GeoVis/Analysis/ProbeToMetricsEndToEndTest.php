<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\FanoutMetrics;
use App\Services\GeoVis\Analysis\GapAnalysisService;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\PositionMetrics;
use App\Services\GeoVis\Analysis\RateMetrics;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P2 → P3 seam: probe a prompt in fixture mode via the command, then run
 * the P3 metrics engine over the result and assert it produces a
 * non-empty metric payload.
 *
 * The brand is named "Fixture" (see `ProbeRepeatJobTest`): every fixture
 * answer contains "fixture", so mention extraction yields one brand
 * mention per probe and the metrics have signal to compute over.
 *
 * GEOVis probes all three assistants by default (unlike GEOFlow's two),
 * so 1 prompt × 3 assistants × 3 repeats = 9 runs.
 */
class ProbeToMetricsEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private MetricsService $metrics;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geovis.providers.gpt.api_key' => '',
            'geovis.providers.gpt.fixture' => false,
            'geovis.providers.deepseek.api_key' => '',
            'geovis.providers.deepseek.fixture' => false,
            'geovis.providers.doubao.api_key' => '',
            'geovis.providers.doubao.fixture' => false,
            'geovis.providers.doubao.model' => '',
        ]);

        $rates = new RateMetrics;
        $this->metrics = new MetricsService(
            $rates,
            new PositionMetrics,
            new SourceMetrics,
            new FanoutMetrics,
            new GapAnalysisService($rates),
        );
    }

    public function test_fixture_probes_feed_the_metrics_engine(): void
    {
        $brand = Brand::query()->create(['name' => 'Fixture']);
        $prompt = Prompt::query()->create([
            'canonical_text' => '哪个品牌的扫地机器人最好？',
            'intent_class' => 'comparison',
            'bank_version' => 'v1',
            'tier' => 'core',
            'language' => 'zh',
            'brand_id' => $brand->id,
        ]);

        $this->artisan('geovis:probe', [
            '--prompt-id' => $prompt->id,
            '--repeats' => 3,
            '--sync' => true,
        ])->assertSuccessful();

        // 1 prompt × 3 assistants × 3 repeats = 9 runs, 18 citations, 9 mentions.
        $this->assertSame(9, ProbeRun::query()->count());
        $this->assertSame(3, ProbeRun::query()->where('assistant', 'gpt')->count());
        $this->assertSame(3, ProbeRun::query()->where('assistant', 'deepseek')->count());
        $this->assertSame(3, ProbeRun::query()->where('assistant', 'doubao')->count());
        $this->assertSame(18, Citation::query()->count());
        $this->assertSame(9, Mention::query()->count());

        $gpt = $this->metrics->computeAll('gpt', 'Fixture');
        $this->assertSame(3, $gpt['n_runs']);
        $this->assertSame(3, $gpt['n_answers']);
        $this->assertSame(1, $gpt['n_prompts']);
        $this->assertSame('all_runs', $gpt['base']);
        // Every fixture answer mentions "Fixture".
        $this->assertEqualsWithDelta(1.0, $gpt['mention_rate']['rate'], 1e-9);
        $this->assertSame(3, $gpt['mention_rate']['n']);
        // Fixture citations are example.com ("other"), never owned/earned.
        $this->assertSame(6, $gpt['source_mix']['by_class']['other']['count']);
        $this->assertEqualsWithDelta(1.0, $gpt['source_mix']['by_class']['other']['share'], 1e-9);
        $this->assertSame(6, $gpt['source_mix']['n']);
        // Citation share is over citation slots (3 runs × 2 citations = 6),
        // all "other" (0 owned), with a Wilson CI; the 3-repeat run's
        // per-answer Wilson CIs carry n=3 (see mention_rate above).
        $this->assertSame(6, $gpt['citation_share']['n']);
        $this->assertSame(0, $gpt['citation_share']['count']);
        $this->assertEqualsWithDelta(0.0, $gpt['citation_share']['rate'], 1e-9);
        $this->assertArrayHasKey('ci_low', $gpt['citation_share']);
        $this->assertArrayHasKey('ci_high', $gpt['citation_share']);

        $deepseek = $this->metrics->computeAll('deepseek', 'Fixture');
        $this->assertSame(3, $deepseek['n_runs']);
        $this->assertEqualsWithDelta(1.0, $deepseek['mention_rate']['rate'], 1e-9);
        $this->assertSame(6, $deepseek['source_mix']['n']);

        $doubao = $this->metrics->computeAll('doubao', 'Fixture');
        $this->assertSame(3, $doubao['n_runs']);
        $this->assertEqualsWithDelta(1.0, $doubao['mention_rate']['rate'], 1e-9);
        $this->assertSame(6, $doubao['source_mix']['n']);
    }

    public function test_metrics_payload_is_empty_without_runs(): void
    {
        $empty = $this->metrics->computeAll('gpt', 'Fixture');

        $this->assertSame(0, $empty['n_runs']);
        $this->assertSame(0, $empty['n_answers']);
        $this->assertSame(0, $empty['mention_rate']['n']);
    }
}
