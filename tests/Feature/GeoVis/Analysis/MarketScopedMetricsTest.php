<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * The P5 engine extensions: `MetricsService::computeAll()` with a
 * prompt-id filter (the per-market dashboard matrix) and
 * `SourceMetrics::domainBoard()` (the cited-sources board).
 *
 * Hand-built fixture (see `MetricsFixture`): GPT answers g1–g5 (g1–g3
 * on p1, g4–g5 on p2), Doubao d1–d2 on p1, plus failed run g6. All runs
 * on one day (2026-11-10) so the per-day base has exactly one day.
 */
class MarketScopedMetricsTest extends TestCase
{
    use RefreshDatabase;

    public function test_compute_all_with_prompt_ids_restricts_the_sample(): void
    {
        $seeded = MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');
        $metrics = app(MetricsService::class);

        // p1 only: 3 GPT answers, brand mentioned in 2.
        $p1 = $metrics->computeAll(
            'gpt', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_ALL_RUNS,
            [$seeded['prompt1']->id],
        );
        $this->assertSame(3, $p1['n_answers']);
        $this->assertSame(1, $p1['n_prompts']);
        $this->assertSame(3, $p1['mention_rate']['n']);
        $this->assertEqualsWithDelta(2 / 3, $p1['mention_rate']['rate'], 1e-9);

        // p2 only: 2 GPT answers, brand mentioned in none.
        $p2 = $metrics->computeAll(
            'gpt', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_ALL_RUNS,
            [$seeded['prompt2']->id],
        );
        $this->assertSame(2, $p2['n_answers']);
        $this->assertSame(0.0, $p2['mention_rate']['rate']);

        // An impossible prompt id is an empty sample (the [-1] sentinel
        // the API uses for a market with no prompts).
        $empty = $metrics->computeAll(
            'gpt', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_ALL_RUNS,
            [-1],
        );
        $this->assertSame(0, $empty['n_answers']);
        $this->assertSame(0, $empty['mention_rate']['n']);
    }

    public function test_compute_all_without_prompt_ids_is_unchanged(): void
    {
        MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');

        $payload = app(MetricsService::class)->computeAll(
            'gpt', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
        );

        // The parity-gated default: all 5 GPT answers, brand in 2.
        $this->assertSame(5, $payload['n_answers']);
        $this->assertEqualsWithDelta(0.4, $payload['mention_rate']['rate'], 1e-9);
    }

    public function test_market_scoped_per_day_base(): void
    {
        $seeded = MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');

        $payload = app(MetricsService::class)->computeAll(
            'gpt', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_PER_DAY,
            [$seeded['prompt1']->id],
        );

        $this->assertSame('per_day', $payload['base']);
        $this->assertSame(1, $payload['n_days']);
        $this->assertSame(['2026-11-10'], $payload['dates']);
        $this->assertSame(3, $payload['n_answers']);
        $this->assertEqualsWithDelta(2 / 3, $payload['mention_rate']['rate'], 1e-9);
    }

    public function test_domain_board(): void
    {
        MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');

        $board = app(SourceMetrics::class)->domainBoard(new Sample('gpt'));

        $this->assertSame('domain_board', $board['metric']);
        $this->assertSame('gpt', $board['assistant']);
        $this->assertSame(14, $board['n']); // all GPT citations

        // rtings.com: 5 citations across 4 answers, top domain.
        $top = $board['domains'][0];
        $this->assertSame('rtings.com', $top['domain']);
        $this->assertSame(5, $top['citations']);
        $this->assertSame(4, $top['answers']);
        $this->assertEqualsWithDelta(5 / 14, $top['share'], 1e-9);
        $this->assertSame('web', $top['type']);
        $this->assertSame('earned', $top['source_class']);
        // Lumina Air, AeroPure, ClearWind all appear in rtings answers.
        $this->assertSame(3, $top['brands_funnelled']);

        $byDomain = collect($board['domains'])->keyBy('domain');
        $this->assertSame(2, $byDomain['luminaair.example.com']['citations']);
        $this->assertSame('owned', $byDomain['luminaair.example.com']['source_class']);
        $this->assertSame(3, $byDomain['aeropure.example.com']['citations']);
        $this->assertSame(3, $byDomain['aeropure.example.com']['answers']);
    }
}
