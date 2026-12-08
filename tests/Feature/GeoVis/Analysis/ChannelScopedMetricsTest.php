<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\ProbeRun;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\Sample;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * Channel-scoped metrics: the same assistant measured per collection
 * channel — Ark results and doubao.com results are never blended.
 *
 * Hand-built fixture (see `MetricsFixture`): Doubao d1 (mentions the
 * brand) and d2 (names AeroPure, not the brand). d1 is flipped to the
 * `web` channel; d2 stays `api`. So per channel the mention rates are
 * 1.0 (web) vs 0.0 (api), while the pooled (null-channel) result is
 * the old behavior: 2 answers, rate 0.5.
 */
class ChannelScopedMetricsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $seeded = MetricsFixture::seedHandBuilt('2026-11-10 09:00:00');
        $seeded['runs']['d1']->update(['channel' => ProbeRun::CHANNEL_WEB]);
    }

    public function test_sample_scopes_answered_and_all_runs_by_channel(): void
    {
        $web = new Sample('doubao', null, null, ProbeRun::CHANNEL_WEB);
        $this->assertSame(1, $web->answeredRuns()->count());
        // n_runs is channel-scoped too (unlike the prompt filter).
        $this->assertSame(1, $web->allRuns()->count());

        $api = new Sample('doubao', null, null, ProbeRun::CHANNEL_API);
        $this->assertSame(1, $api->answeredRuns()->count());
        $this->assertSame(1, $api->allRuns()->count());

        $pooled = new Sample('doubao');
        $this->assertSame(2, $pooled->answeredRuns()->count());
        $this->assertSame(2, $pooled->allRuns()->count());
    }

    public function test_with_date_and_with_prompt_ids_preserve_channel(): void
    {
        $sample = new Sample('doubao', null, null, ProbeRun::CHANNEL_WEB);

        $this->assertSame(ProbeRun::CHANNEL_WEB, $sample->withDate('2026-11-10')->channel);
        $this->assertSame(ProbeRun::CHANNEL_WEB, $sample->withPromptIds([1])->channel);
        $this->assertSame(ProbeRun::CHANNEL_WEB, $sample->withDate('2026-11-10')->withPromptIds(null)->channel);
        // And a pooled sample stays pooled through the same chain.
        $this->assertNull((new Sample('doubao'))->withDate('2026-11-10')->channel);
    }

    public function test_compute_all_per_channel_differs_and_pooled_matches_old_behavior(): void
    {
        $metrics = app(MetricsService::class);

        $web = $metrics->computeAll(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_ALL_RUNS, null,
            ProbeRun::CHANNEL_WEB,
        );
        $this->assertSame('web', $web['channel']);
        $this->assertSame(1, $web['n_answers']);
        $this->assertSame(1, $web['n_runs']);
        $this->assertEqualsWithDelta(1.0, $web['mention_rate']['rate'], 1e-9);

        $api = $metrics->computeAll(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_ALL_RUNS, null,
            ProbeRun::CHANNEL_API,
        );
        $this->assertSame('api', $api['channel']);
        $this->assertSame(1, $api['n_answers']);
        $this->assertSame(1, $api['n_runs']);
        $this->assertEqualsWithDelta(0.0, $api['mention_rate']['rate'], 1e-9);

        // Pooled (null channel) is the old behavior, unchanged.
        $pooled = $metrics->computeAll(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
        );
        $this->assertNull($pooled['channel']);
        $this->assertSame(2, $pooled['n_answers']);
        $this->assertSame(2, $pooled['n_runs']);
        $this->assertEqualsWithDelta(0.5, $pooled['mention_rate']['rate'], 1e-9);
    }

    public function test_compute_all_per_day_preserves_channel_through_with_date(): void
    {
        $payload = app(MetricsService::class)->computeAll(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, MetricsService::BASE_PER_DAY, null,
            ProbeRun::CHANNEL_WEB,
        );

        $this->assertSame('web', $payload['channel']);
        $this->assertSame(1, $payload['n_answers']);
        $this->assertSame(1, $payload['n_days']);
        $this->assertEqualsWithDelta(1.0, $payload['mention_rate']['rate'], 1e-9);
        // The single daily entry is the channel-scoped day: rate 1.0
        // proves withDate() carried the channel through (a dropped
        // channel would pool d1 + d2 and report 0.5).
        $this->assertSame('2026-11-10', $payload['mention_rate']['daily'][0]['date']);
        $this->assertEqualsWithDelta(1.0, $payload['mention_rate']['daily'][0]['rate'], 1e-9);
    }

    public function test_gap_analysis_per_channel(): void
    {
        $metrics = app(MetricsService::class);

        // d1 (web) mentions the brand: no lost answers on web.
        $web = $metrics->gapAnalysis(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, 50, ProbeRun::CHANNEL_WEB,
        );
        $this->assertSame('web', $web['channel']);
        $this->assertSame(0, $web['n_lost_answers']);
        $this->assertSame([], $web['topic_gaps']);

        // d2 (api) names AeroPure without the brand: one lost answer,
        // and a topic gap on the recommendation intent.
        $api = $metrics->gapAnalysis(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS, 50, ProbeRun::CHANNEL_API,
        );
        $this->assertSame('api', $api['channel']);
        $this->assertSame(1, $api['n_lost_answers']);
        $this->assertCount(1, $api['topic_gaps']);
        $this->assertSame('recommendation', $api['topic_gaps'][0]['intent_class']);
        $this->assertSame('AeroPure', $api['topic_gaps'][0]['leader']);

        // Pooled: the lost answer is still there.
        $pooled = $metrics->gapAnalysis(
            'doubao', MetricsFixture::BRAND, MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
        );
        $this->assertNull($pooled['channel']);
        $this->assertSame(1, $pooled['n_lost_answers']);
    }
}
