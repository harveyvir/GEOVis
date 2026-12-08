<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\FanoutMetrics;
use App\Services\GeoVis\Analysis\GapAnalysisService;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\PositionMetrics;
use App\Services\GeoVis\Analysis\RateMetrics;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * Per-day sampling base + sampling-base tests (Haodi's decision: the
 * analysis module provides BOTH all-runs and per-day; the prototype has
 * only all-runs, so these expectations come from the fixture itself, not
 * from a Python port).
 *
 * The seeded demo fixture spans two calendar days per assistant (GPT:
 * Nov 10–11; Doubao: Nov 11–12), so the per-day path is exercised for
 * real. Ground truth, computed from the Python DB with SQL:
 * - GPT mention rate: Nov 10 15/24 = 0.625, Nov 11 10/12 = 0.8333…
 *   (pooled 25/36 = 0.6944…).
 * - Doubao mention rate: Nov 11 11/27 = 0.4074…, Nov 12 6/9 = 0.6667…
 *   (pooled 17/36 = 0.4722…).
 * - GPT citation persistence: Nov 10 4/8 = 0.5, Nov 11 0/4 = 0.0.
 * - Doubao citation persistence: Nov 11 6/9 = 0.6667…, Nov 12 2/3 = 0.6667….
 */
class PerDayMetricsTest extends TestCase
{
    use RefreshDatabase;

    private MetricsService $metrics;

    protected function setUp(): void
    {
        parent::setUp();

        $rates = new RateMetrics;
        $this->metrics = new MetricsService(
            $rates,
            new PositionMetrics,
            new SourceMetrics,
            new FanoutMetrics,
            new GapAnalysisService($rates),
        );
    }

    public function test_per_day_mention_rate_averages_daily_rates(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $m = $this->metrics->computeAll(
            'gpt', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        $this->assertSame('per_day', $m['base']);
        $this->assertSame(2, $m['n_days']);
        $this->assertSame(['2026-11-10', '2026-11-11'], $m['dates']);
        $this->assertSame(36, $m['n_runs']);
        $this->assertSame(36, $m['n_answers']);

        $mr = $m['mention_rate'];
        $this->assertSame('per_day', $mr['base']);
        $this->assertSame(2, $mr['n_days']);
        $this->assertSame(2, $mr['n_days_with_data']);
        $this->assertSame(36, $mr['n']);
        $this->assertSame(25, $mr['count']);
        // Mean of daily rates: (0.625 + 0.8333…) / 2 = 0.729166…
        $this->assertEqualsWithDelta((15 / 24 + 10 / 12) / 2, $mr['rate'], 1e-9);
        // Sample stdev across the two daily rates.
        $this->assertEqualsWithDelta(0.14731391274719743, $mr['stdev'], 1e-9);
        $this->assertCount(2, $mr['daily']);
        $this->assertSame('2026-11-10', $mr['daily'][0]['date']);
        $this->assertEqualsWithDelta(15 / 24, $mr['daily'][0]['rate'], 1e-9);
        $this->assertSame(24, $mr['daily'][0]['n']);
        $this->assertSame('2026-11-11', $mr['daily'][1]['date']);
        $this->assertEqualsWithDelta(10 / 12, $mr['daily'][1]['rate'], 1e-9);
        $this->assertSame(12, $mr['daily'][1]['n']);
    }

    public function test_per_day_differs_from_all_runs_when_days_differ(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $allRuns = $this->metrics->computeAll(
            'gpt', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_ALL_RUNS,
        );
        $perDay = $this->metrics->computeAll(
            'gpt', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        // The two bases must never silently agree when the daily rates differ:
        // pooled 25/36 = 0.6944… vs mean-of-daily 0.7291….
        $this->assertNotEqualsWithDelta(
            $allRuns['mention_rate']['rate'],
            $perDay['mention_rate']['rate'],
            1e-9,
        );
        $this->assertSame('all_runs', $allRuns['mention_rate']['base']);
        $this->assertSame('per_day', $perDay['mention_rate']['base']);
        // Both still state the same pooled n.
        $this->assertSame($allRuns['mention_rate']['n'], $perDay['mention_rate']['n']);
    }

    public function test_per_day_reports_stdev_not_wilson_ci(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $m = $this->metrics->computeAll(
            'doubao', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        // Wilson is a property of the pooled rate, so the per-day view
        // reports mean + stdev across days instead of a Wilson CI.
        $this->assertArrayNotHasKey('ci_low', $m['mention_rate']);
        $this->assertArrayNotHasKey('ci_high', $m['mention_rate']);
        $this->assertArrayHasKey('stdev', $m['mention_rate']);
        $this->assertArrayNotHasKey('ci_low', $m['citation_share']);
        $this->assertArrayNotHasKey('ci_low', $m['citation_persistence']);

        // Doubao daily rates: 11/27 and 6/9 -> mean 0.537037….
        $this->assertEqualsWithDelta((11 / 27 + 6 / 9) / 2, $m['mention_rate']['rate'], 1e-9);
        $this->assertSame(2, $m['n_days']);
        $this->assertSame(['2026-11-11', '2026-11-12'], $m['dates']);
    }

    public function test_per_day_citation_persistence_averages_defined_days(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $m = $this->metrics->computeAll(
            'gpt', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        $cp = $m['citation_persistence'];
        // Daily: Nov 10 4/8 = 0.5, Nov 11 0/4 = 0.0 -> mean 0.25.
        $this->assertEqualsWithDelta(0.25, $cp['rate'], 1e-9);
        $this->assertSame(2, $cp['n_days_with_data']);
        $this->assertSame(12, $cp['n']); // 8 + 4 prompts with repeats
        $this->assertSame(4, $cp['count']);
        $this->assertCount(2, $cp['daily']);
        $this->assertEqualsWithDelta(0.5, $cp['daily'][0]['rate'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $cp['daily'][1]['rate'], 1e-9);
    }

    public function test_single_day_per_day_equals_all_runs(): void
    {
        // Degenerate case: every run on one calendar day, so the per-day
        // mean-of-one-day equals the pooled value for every metric.
        MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');

        $allRuns = $this->metrics->computeAll(
            'gpt',
            MetricsFixture::BRAND,
            MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
            MetricsService::BASE_ALL_RUNS,
        );
        $perDay = $this->metrics->computeAll(
            'gpt',
            MetricsFixture::BRAND,
            MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
            MetricsService::BASE_PER_DAY,
        );

        $this->assertSame(1, $perDay['n_days']);
        $this->assertSame(['2026-11-10'], $perDay['dates']);

        foreach (['mention_rate', 'citation_share', 'share_of_model', 'citation_rate', 'citation_persistence'] as $key) {
            $this->assertEqualsWithDelta(
                $allRuns[$key]['rate'], $perDay[$key]['rate'], 1e-9, $key,
            );
            $this->assertSame($allRuns[$key]['count'], $perDay[$key]['count'], $key);
            $this->assertSame($allRuns[$key]['n'], $perDay[$key]['n'], $key);
            $this->assertSame(0.0, $perDay[$key]['stdev'], $key);
        }

        $this->assertEqualsWithDelta($allRuns['first_mention_position']['mean'], $perDay['first_mention_position']['mean'], 1e-9);
        $this->assertEqualsWithDelta($allRuns['first_mention_position']['mean_normalized'], $perDay['first_mention_position']['mean_normalized'], 1e-9);
        $this->assertSame($allRuns['first_mention_position']['min'], $perDay['first_mention_position']['min']);
        $this->assertSame($allRuns['first_mention_position']['max'], $perDay['first_mention_position']['max']);

        foreach (['owned', 'earned', 'competitor', 'other'] as $class) {
            $this->assertEqualsWithDelta(
                $allRuns['source_mix']['by_class'][$class]['share'],
                $perDay['source_mix']['by_class'][$class]['share'],
                1e-9,
                "source_mix.{$class}",
            );
        }
        $this->assertSame($allRuns['ai_da']['domains'], $perDay['ai_da']['domains']);
        $this->assertEqualsWithDelta($allRuns['query_fanout']['mean_keywords'], $perDay['query_fanout']['mean_keywords'], 1e-9);
    }

    public function test_per_day_source_mix_shares_are_daily_means(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $m = $this->metrics->computeAll(
            'gpt', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        $sm = $m['source_mix'];
        $this->assertSame('per_day', $sm['base']);
        $this->assertCount(2, $sm['daily']);
        // Counts sum across days; shares average across days. Recompute
        // the owned share from the daily series as a cross-check.
        $ownedDailyShares = [];
        $ownedCount = 0;
        foreach ($sm['daily'] as $day) {
            $ownedDailyShares[] = $day['by_class']['owned']['share'] ?? 0.0;
            $ownedCount += $day['by_class']['owned']['count'] ?? 0;
        }
        $this->assertSame($ownedCount, $sm['by_class']['owned']['count']);
        $this->assertEqualsWithDelta(
            array_sum($ownedDailyShares) / count($ownedDailyShares),
            $sm['by_class']['owned']['share'],
            1e-9,
        );
        $this->assertSame($sm['daily'][0]['n'] + $sm['daily'][1]['n'], $sm['n']);
    }

    public function test_per_day_fanout_aggregates_across_days(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $m = $this->metrics->computeAll(
            'doubao', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_PER_DAY,
        );

        $fanout = $m['query_fanout'];
        $this->assertSame('per_day', $fanout['base']);
        $this->assertSame(15, $fanout['n']); // 15 Doubao runs carry fanout
        $this->assertSame(36, $fanout['runs_total']);
        $this->assertCount(2, $fanout['daily']);
        $this->assertSame(
            $fanout['daily'][0]['n'] + $fanout['daily'][1]['n'],
            $fanout['n'],
        );
        // Pooled top keywords agree with the all-runs view (counts sum).
        $allRuns = $this->metrics->computeAll(
            'doubao', 'Lumina Air',
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            ['luminaair.example.com'],
            MetricsService::BASE_ALL_RUNS,
        );
        $this->assertSame($allRuns['query_fanout']['top_keywords'], $fanout['top_keywords']);
        $this->assertSame('空气净化器推荐', $fanout['top_keywords'][0]['keyword']);
    }

    public function test_both_bases_state_base_and_n_on_every_metric(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        foreach ([MetricsService::BASE_ALL_RUNS, MetricsService::BASE_PER_DAY] as $base) {
            $m = $this->metrics->computeAll(
                'gpt', 'Lumina Air',
                ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
                ['luminaair.example.com'],
                $base,
            );
            $this->assertSame($base, $m['base']);
            $this->assertArrayHasKey('n_runs', $m);
            $this->assertArrayHasKey('n_answers', $m);
            foreach (['mention_rate', 'citation_share', 'share_of_model',
                'first_mention_position', 'source_mix', 'citation_rate',
                'ai_da', 'query_fanout', 'citation_persistence'] as $key) {
                $this->assertSame($base, $m[$key]['base'], "{$base}.{$key}");
                $this->assertArrayHasKey('n', $m[$key], "{$base}.{$key}");
            }
        }
    }

    public function test_unknown_base_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->metrics->computeAll('gpt', 'Lumina Air', [], null, 'weekly');
    }

    public function test_per_day_on_empty_db_returns_zeros(): void
    {
        $m = $this->metrics->computeAll(
            'gpt', 'Lumina Air', ['AeroPure'], null, MetricsService::BASE_PER_DAY,
        );

        $this->assertSame('per_day', $m['base']);
        $this->assertSame(0, $m['n_days']);
        $this->assertSame([], $m['dates']);
        $this->assertSame(0, $m['n_runs']);
        $this->assertSame(0.0, $m['mention_rate']['rate']);
        $this->assertSame(0, $m['mention_rate']['n']);
        $this->assertSame([], $m['mention_rate']['daily']);
        $this->assertSame([], $m['ai_da']['domains']);
        $this->assertSame([], $m['query_fanout']['top_keywords']);
    }
}
