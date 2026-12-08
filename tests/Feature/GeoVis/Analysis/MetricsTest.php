<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\FanoutMetrics;
use App\Services\GeoVis\Analysis\GapAnalysisService;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\PositionMetrics;
use App\Services\GeoVis\Analysis\RateMetrics;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * Port of `code/tests/test_metrics.py` (12 of its 13 tests; the Wilson test
 * lives in `tests/Unit/AiVisibility/Analysis/MetricsMathTest.php`).
 * Expected values are the same hand-computed numbers as the Python suite —
 * see `MetricsFixture` for the fixture arithmetic.
 *
 * Mapping notes (metric-neutral schema differences):
 * - The answer is folded into the run, so "answer ids" in gap results are
 *   run uuids and the failed run simply has no `answer_text`.
 * - `per_prompt` entries are keyed by the prompt's uuid (the Python fixture
 *   uses TEXT ids `p1`/`p2`); the test looks them up via the seeded models.
 * - Every metric payload additionally states its sampling `base`
 *   (`all_runs` here); the ported assertions ignore that key.
 */
class MetricsTest extends TestCase
{
    use RefreshDatabase;

    private RateMetrics $rates;

    private PositionMetrics $positions;

    private SourceMetrics $sources;

    private FanoutMetrics $fanout;

    private GapAnalysisService $gaps;

    private MetricsService $metrics;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rates = new RateMetrics;
        $this->positions = new PositionMetrics;
        $this->sources = new SourceMetrics;
        $this->fanout = new FanoutMetrics;
        $this->gaps = new GapAnalysisService($this->rates);
        $this->metrics = new MetricsService(
            $this->rates, $this->positions, $this->sources, $this->fanout, $this->gaps,
        );
    }

    public function test_mention_rate(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->rates->mentionRate(new Sample('gpt'), MetricsFixture::BRAND);
        $this->assertSame(5, $m['n']); // failed run excluded
        $this->assertSame(2, $m['count']);
        $this->assertEqualsWithDelta(0.4, $m['rate'], 1e-9);
        $this->assertGreaterThanOrEqual(0.0, $m['ci_low']);
        $this->assertLessThanOrEqual($m['rate'], $m['ci_low']);
        $this->assertGreaterThanOrEqual($m['rate'], $m['ci_high']);
        $this->assertLessThanOrEqual(1.0, $m['ci_high']);
        $this->assertSame('all_runs', $m['base']);

        $d = $this->rates->mentionRate(new Sample('doubao'), MetricsFixture::BRAND);
        $this->assertEqualsWithDelta(0.5, $d['rate'], 1e-9);
        $this->assertSame(2, $d['n']);
        $this->assertSame(1, $d['count']);
    }

    public function test_citation_share(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->rates->citationShare(new Sample('gpt'), MetricsFixture::BRAND);
        $this->assertSame(14, $m['n']);
        $this->assertSame(2, $m['count']);
        $this->assertEqualsWithDelta(2 / 14, $m['rate'], 1e-9);
        $this->assertLessThanOrEqual($m['rate'], $m['ci_low']);
        $this->assertGreaterThanOrEqual($m['rate'], $m['ci_high']);
    }

    public function test_share_of_model(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->rates->shareOfModel(
            new Sample('gpt'),
            MetricsFixture::BRAND,
            MetricsFixture::COMPETITORS,
        );
        // brand 3, AeroPure 4, ClearWind 2 -> total 9
        $this->assertSame(9, $m['n']);
        $this->assertSame(3, $m['count']);
        $this->assertEqualsWithDelta(3 / 9, $m['rate'], 1e-9);
        $this->assertSame([
            'Lumina Air' => 3, 'AeroPure' => 4, 'ClearWind' => 2,
        ], $m['mentions_by_brand']);
    }

    public function test_first_mention_position(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->positions->firstMentionPosition(new Sample('gpt'), MetricsFixture::BRAND);
        $this->assertSame(2, $m['n']);
        $this->assertEqualsWithDelta(30.0, $m['mean'], 1e-9);
        $this->assertEqualsWithDelta(30.0, $m['median'], 1e-9);
        $this->assertSame(10, $m['min']);
        $this->assertSame(50, $m['max']);
        // mean_normalized: (10/200 + 50/200) / 2 = 0.15.
        $this->assertEqualsWithDelta(0.15, $m['mean_normalized'], 1e-9);
    }

    public function test_citation_rate(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->rates->citationRate(
            new Sample('gpt'),
            MetricsFixture::BRAND,
            MetricsFixture::BRAND_DOMAINS,
        );
        $this->assertSame(5, $m['n']);
        $this->assertSame(2, $m['count']); // A1, A2 cite luminaair.example.com
        $this->assertEqualsWithDelta(0.4, $m['rate'], 1e-9);

        // Slug fallback (no explicit domains) gives the same answer here.
        $m2 = $this->rates->citationRate(new Sample('gpt'), MetricsFixture::BRAND);
        $this->assertSame(2, $m2['count']);
    }

    public function test_source_mix(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->sources->sourceMix(new Sample('gpt'));
        $this->assertSame(14, $m['n']);
        $this->assertSame(2, $m['by_class']['owned']['count']);
        $this->assertSame(7, $m['by_class']['earned']['count']);
        $this->assertSame(3, $m['by_class']['competitor']['count']);
        $this->assertSame(2, $m['by_class']['other']['count']);
        $this->assertSame(14, $m['by_platform']['web']['count']);
        $this->assertEqualsWithDelta(2 / 14, $m['by_class']['owned']['share'], 1e-9);

        $d = $this->sources->sourceMix(new Sample('doubao'));
        $this->assertSame(8, $d['n']);
        $this->assertSame(5, $d['by_class']['ecosystem']['count']);
        $this->assertSame(2, $d['by_platform']['toutiao']['count']);
        $this->assertSame(2, $d['by_platform']['douyin']['count']);
        $this->assertSame(1, $d['by_platform']['baike']['count']);
    }

    public function test_ai_da(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->sources->aiDa(new Sample('gpt'));
        $this->assertSame(14, $m['n']);
        $top = $m['domains'][0];
        $this->assertSame('rtings.com', $top['domain']);
        $this->assertSame(5, $top['citations']);
        $this->assertSame(3, $top['brands_funnelled']); // Lumina Air, AeroPure, ClearWind

        $byDomain = [];
        foreach ($m['domains'] as $domain) {
            $byDomain[$domain['domain']] = $domain;
        }
        $this->assertSame(3, $byDomain['aeropure.example.com']['citations']);
        $this->assertSame(2, $byDomain['luminaair.example.com']['brands_funnelled']);
    }

    public function test_query_fanout(): void
    {
        MetricsFixture::seedHandBuilt();

        $g = $this->fanout->queryFanout(new Sample('gpt'));
        $this->assertSame(0, $g['n']); // GPT carries no fanout block
        $this->assertSame(5, $g['runs_total']);
        $this->assertSame([], $g['top_keywords']);

        $d = $this->fanout->queryFanout(new Sample('doubao'));
        $this->assertSame(1, $d['n']);
        $this->assertEqualsWithDelta(3.0, $d['mean_keywords'], 1e-9);
        $this->assertEqualsWithDelta(4.0, $d['mean_refs'], 1e-9);
        $this->assertSame('空气净化器推荐', $d['top_keywords'][0]['keyword']);
    }

    public function test_citation_persistence(): void
    {
        $seeded = MetricsFixture::seedHandBuilt();

        $m = $this->rates->citationPersistence(new Sample('gpt'), MetricsFixture::BRAND);
        // p1: [cited, cited, not] -> not persistent; p2: [not, not] -> persistent
        $this->assertSame(2, $m['n']);
        $this->assertSame(1, $m['persistent_prompts']);
        $this->assertEqualsWithDelta(0.5, $m['rate'], 1e-9);

        $per = [];
        foreach ($m['per_prompt'] as $row) {
            $per[$row['prompt_id']] = $row;
        }
        $this->assertFalse($per[$seeded['prompt1']->uuid]['persistent']);
        $this->assertTrue($per[$seeded['prompt2']->uuid]['persistent']);
        $this->assertSame(3, $per[$seeded['prompt1']->uuid]['runs']);
        $this->assertSame(2, $per[$seeded['prompt1']->uuid]['cited_runs']);
    }

    public function test_compute_all_metrics(): void
    {
        MetricsFixture::seedHandBuilt();

        $m = $this->metrics->computeAll(
            'gpt',
            MetricsFixture::BRAND,
            MetricsFixture::COMPETITORS,
            MetricsFixture::BRAND_DOMAINS,
        );
        $this->assertSame('gpt', $m['assistant']);
        $this->assertSame(5, $m['n_answers']);
        $this->assertSame(2, $m['n_prompts']);
        $this->assertSame(6, $m['n_runs']); // includes the failed run
        $this->assertSame('all_runs', $m['base']);

        foreach (['mention_rate', 'citation_share', 'share_of_model',
            'first_mention_position', 'source_mix', 'citation_rate',
            'ai_da', 'query_fanout', 'citation_persistence'] as $key) {
            $this->assertArrayHasKey($key, $m, $key);
            $this->assertArrayHasKey('n', $m[$key], $key);
            $this->assertSame('all_runs', $m[$key]['base'], $key);
        }
    }

    public function test_gap_analysis(): void
    {
        $seeded = MetricsFixture::seedHandBuilt();

        $g = $this->gaps->gapAnalysis(
            'gpt',
            MetricsFixture::BRAND,
            MetricsFixture::COMPETITORS,
        );
        $this->assertSame(3, $g['n_lost_answers']); // A3, A4, A5 name a competitor, not the brand

        $lostIds = [];
        foreach ($g['lost_answers'] as $answer) {
            $lostIds[] = $answer['answer_id'];
        }
        sort($lostIds);
        $expectedLost = [
            $seeded['runs']['g3']->uuid,
            $seeded['runs']['g4']->uuid,
            $seeded['runs']['g5']->uuid,
        ];
        sort($expectedLost);
        $this->assertSame($expectedLost, $lostIds);

        $a4 = null;
        foreach ($g['lost_answers'] as $answer) {
            if ($answer['answer_id'] === $seeded['runs']['g4']->uuid) {
                $a4 = $answer;
            }
        }
        $this->assertNotNull($a4);
        $this->assertSame(['AeroPure', 'ClearWind'], $a4['competitors_mentioned']);
        $this->assertSame($seeded['prompt2']->uuid, $a4['prompt_id']);
        $this->assertSame('informational', $a4['intent_class']);

        // Informational: brand 0/2, ClearWind 2/2 -> topic gap; recommendation: none.
        $this->assertCount(1, $g['topic_gaps']);
        $tg = $g['topic_gaps'][0];
        $this->assertSame('informational', $tg['intent_class']);
        $this->assertSame('ClearWind', $tg['leader']);
        $this->assertEqualsWithDelta(1.0, $tg['leader_mention_rate'], 1e-9);
        $this->assertEqualsWithDelta(0.0, $tg['brand_mention_rate'], 1e-9);

        // Source gaps: aeropure cited twice in lost answers, once in brand answers.
        $byDomain = [];
        foreach ($g['source_gaps'] as $row) {
            $byDomain[$row['domain']] = $row;
        }
        $this->assertSame(2, $byDomain['aeropure.example.com']['citations_in_lost_answers']);
        $this->assertSame(1, $byDomain['aeropure.example.com']['citations_in_brand_answers']);
        $this->assertSame(3, $byDomain['rtings.com']['citations_in_lost_answers']);
        $this->assertSame(0, $byDomain['en.wikipedia.org']['citations_in_brand_answers']);
    }

    public function test_empty_db_returns_zeros(): void
    {
        $brand = MetricsFixture::BRAND;
        $competitors = MetricsFixture::COMPETITORS;

        $this->assertSame(0.0, $this->rates->mentionRate(new Sample('gpt'), $brand)['rate']);
        $this->assertSame(0, $this->rates->mentionRate(new Sample('gpt'), $brand)['n']);
        $this->assertSame(0.0, $this->rates->citationShare(new Sample('gpt'), $brand)['rate']);
        $this->assertSame(0.0, $this->rates->shareOfModel(new Sample('gpt'), $brand, $competitors)['rate']);
        $this->assertSame(0, $this->positions->firstMentionPosition(new Sample('gpt'), $brand)['n']);
        $this->assertSame(0.0, $this->rates->citationRate(new Sample('gpt'), $brand)['rate']);
        $this->assertSame(0, $this->sources->sourceMix(new Sample('gpt'))['n']);
        $this->assertSame([], $this->sources->aiDa(new Sample('gpt'))['domains']);
        $this->assertSame(0, $this->fanout->queryFanout(new Sample('doubao'))['n']);
        $this->assertSame(0.0, $this->rates->citationPersistence(new Sample('gpt'), $brand)['rate']);

        $all = $this->metrics->computeAll('gpt', $brand, $competitors);
        $this->assertSame(0, $all['n_answers']);
        $this->assertSame(0, $all['n_prompts']);
        $this->assertSame(0, $all['n_runs']);

        $g = $this->gaps->gapAnalysis('gpt', $brand, $competitors);
        $this->assertSame([], $g['lost_answers']);
        $this->assertSame([], $g['topic_gaps']);
        $this->assertSame([], $g['source_gaps']);
    }

    public function test_metrics_never_blend_assistants(): void
    {
        // Not in the Python suite: the per-assistant invariant stated in the
        // implementation plan §0 — a GPT metric must not see Doubao rows.
        MetricsFixture::seedHandBuilt();

        $gpt = $this->rates->mentionRate(new Sample('gpt'), MetricsFixture::BRAND);
        $doubao = $this->rates->mentionRate(new Sample('doubao'), MetricsFixture::BRAND);
        $this->assertSame(5, $gpt['n']);
        $this->assertSame(2, $doubao['n']);

        $unknown = $this->rates->mentionRate(new Sample('deepseek'), MetricsFixture::BRAND);
        $this->assertSame(0, $unknown['n']);
        $this->assertSame(0.0, $unknown['rate']);
    }
}
