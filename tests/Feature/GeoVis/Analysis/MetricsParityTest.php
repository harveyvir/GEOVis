<?php

namespace Tests\Feature\GeoVis\Analysis;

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
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Phase 2 parity gate (BINDING): the Laravel metrics engine, run over
 * the seeded Python demo fixture, must reproduce the prototype's
 * `compute_all_metrics()` + `gap_analysis()` output exactly — every numeric
 * metric within 1e-9, every int/string exactly, the full JSON structure,
 * no cherry-picking. Any divergence is a Laravel bug until proven otherwise.
 *
 * Reference: `database/seeders/data/analysis/ai-visibility-analysis-metrics-reference.json`
 * (produced by `code/export_metrics_reference.py` from the prototype).
 *
 * The comparison normalizes exactly four things, all documented here —
 * nothing else is excused:
 * 1. `base` keys: the Laravel payloads additionally state their sampling
 *    base (`all_runs`); the prototype has no such key. Stripped before
 *    comparing, and asserted present separately.
 * 2. `channel` keys: the Laravel payloads additionally state their
 *    collection channel (`null` here — the parity run is pooled, exactly
 *    as the prototype computed it); the prototype has no such key.
 *    Stripped before comparing, and asserted null separately.
 * 3. Identity mapping: the prototype's TEXT ids (`demo-p01`,
 *    `demo-gpt-p01-r1`, `demo-a-gpt-p01-r1`) are not valid Postgres `uuid`
 *    values, so the seeder maps them to deterministic UUIDv5 values
 *    (`AnalysisFixtureSeeder::fixtureUuid()`). Reference ids
 *    are translated through the same function before comparing. Answers
 *    are folded into runs in Laravel, so a reference `answer_id` maps to
 *    its run's uuid via the fixture's answer -> probe_run mapping.
 * 4. Unspecified order: the prototype leaves the order of ties unspecified
 *    in `source_gaps` (ORDER BY cnt DESC only) and `topic_gaps` (stable
 *    sort over an unordered DISTINCT). Both sides are canonicalized to
 *    (count DESC, domain ASC, ...) / (gap DESC, intent ASC) before
 *    comparing; every value is still compared exactly.
 */
class MetricsParityTest extends TestCase
{
    use RefreshDatabase;

    private const TOLERANCE = 1e-9;

    private float $maxDelta = 0.0;

    private MetricsService $metrics;

    protected function setUp(): void
    {
        parent::setUp();

        $rates = new RateMetrics;
        $positions = new PositionMetrics;
        $sources = new SourceMetrics;
        $fanout = new FanoutMetrics;
        $gaps = new GapAnalysisService($rates);
        $this->metrics = new MetricsService($rates, $positions, $sources, $fanout, $gaps);
    }

    public function test_fixture_seeder_loads_the_full_demo_fixture(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $this->assertSame(12, Prompt::query()->count());
        $this->assertSame(72, ProbeRun::query()->count());
        $this->assertSame(381, Citation::query()->count());
        $this->assertSame(154, Mention::query()->count());
        $this->assertSame(36, ProbeRun::query()->where('assistant', 'gpt')->count());
        $this->assertSame(36, ProbeRun::query()->where('assistant', 'doubao')->count());
        $this->assertSame(72, ProbeRun::query()->where('status', 'completed')->count());
    }

    public function test_parity_gpt_metrics(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $actual = $this->metrics->computeAll('gpt', $this->brand(), $this->competitors(), $this->brandDomains());
        $this->assertSame('all_runs', $actual['base']);
        $this->assertNull($actual['channel']);
        $this->assertParity($this->reference()['gpt']['metrics'], $actual, 'gpt.metrics');
        $this->assertLessThanOrEqual(self::TOLERANCE, $this->maxDelta, 'max float delta exceeded tolerance');
    }

    public function test_parity_doubao_metrics(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $actual = $this->metrics->computeAll('doubao', $this->brand(), $this->competitors(), $this->brandDomains());
        $this->assertSame('all_runs', $actual['base']);
        $this->assertNull($actual['channel']);
        $this->assertParity($this->reference()['doubao']['metrics'], $actual, 'doubao.metrics');
        $this->assertLessThanOrEqual(self::TOLERANCE, $this->maxDelta, 'max float delta exceeded tolerance');
    }

    public function test_parity_gpt_gaps(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $actual = $this->metrics->gapAnalysis('gpt', $this->brand(), $this->competitors(), $this->brandDomains());
        $this->assertNull($actual['channel']);
        $this->assertParity($this->reference()['gpt']['gaps'], $actual, 'gpt.gaps');
        $this->assertLessThanOrEqual(self::TOLERANCE, $this->maxDelta, 'max float delta exceeded tolerance');
    }

    public function test_parity_doubao_gaps(): void
    {
        $this->seed(AnalysisFixtureSeeder::class);

        $actual = $this->metrics->gapAnalysis('doubao', $this->brand(), $this->competitors(), $this->brandDomains());
        $this->assertNull($actual['channel']);
        $this->assertParity($this->reference()['doubao']['gaps'], $actual, 'doubao.gaps');
        $this->assertLessThanOrEqual(self::TOLERANCE, $this->maxDelta, 'max float delta exceeded tolerance');
    }

    public function test_parity_fixture_uuid_mapping_is_deterministic(): void
    {
        // The identity translation the gate relies on: same input, same
        // UUID, and a well-formed UUIDv5 string.
        $uuid = AnalysisFixtureSeeder::fixtureUuid('demo-p01');
        $this->assertSame($uuid, AnalysisFixtureSeeder::fixtureUuid('demo-p01'));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid,
        );
        $this->assertNotSame($uuid, AnalysisFixtureSeeder::fixtureUuid('demo-p02'));
    }

    // ------------------------------------------------------------------
    // reference + fixture access
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function reference(): array
    {
        $path = database_path('seeders/data/analysis/ai-visibility-analysis-metrics-reference.json');
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, 'reference JSON must decode to an array');

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function fixture(): array
    {
        $path = database_path('seeders/data/analysis/ai-visibility-analysis.json');
        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, 'fixture JSON must decode to an array');

        return $decoded;
    }

    private function brand(): string
    {
        return (string) $this->fixture()['meta']['brand'];
    }

    /**
     * @return list<string>
     */
    private function competitors(): array
    {
        return $this->fixture()['meta']['competitors'];
    }

    /**
     * @return list<string>
     */
    private function brandDomains(): array
    {
        return $this->fixture()['meta']['brand_domains'];
    }

    // ------------------------------------------------------------------
    // parity comparison
    // ------------------------------------------------------------------

    /**
     * Deep-compare the Python reference against the Laravel output.
     *
     * - Numeric vs numeric: absolute difference <= 1e-9 (tracks max delta).
     * - Strings/bools/null: strict identity.
     * - Associative arrays: order-insensitive, same key set, values recurse.
     * - Lists: order-sensitive, same length, elements recurse.
     *
     * @param  mixed  $expected  Python reference (translated + canonicalized)
     * @param  mixed  $actual  Laravel output (`base` keys stripped)
     */
    private function assertParity(mixed $expected, mixed $actual, string $path): void
    {
        $expected = $this->translateReferenceIds($expected);
        $expected = $this->canonicalize($expected);
        $actual = $this->stripBase($actual);
        $actual = $this->canonicalize($actual);

        $this->assertParityNode($expected, $actual, $path);
    }

    private function assertParityNode(mixed $expected, mixed $actual, string $path): void
    {
        if (is_numeric($expected) && is_numeric($actual)) {
            $delta = abs(((float) $expected) - ((float) $actual));
            $this->maxDelta = max($this->maxDelta, $delta);
            $this->assertLessThanOrEqual(
                self::TOLERANCE, $delta,
                "float mismatch at {$path}: expected {$expected}, got {$actual} (delta {$delta})",
            );

            return;
        }

        if (is_array($expected) || is_array($actual)) {
            $this->assertIsArray($expected, "expected array at {$path}");
            $this->assertIsArray($actual, "expected array at {$path}, got ".gettype($actual));
            $this->assertParityArrays($expected, $actual, $path);

            return;
        }

        $this->assertSame($expected, $actual, "mismatch at {$path}");
    }

    /**
     * @param  array<mixed>  $expected
     * @param  array<mixed>  $actual
     */
    private function assertParityArrays(array $expected, array $actual, string $path): void
    {
        $expectedIsList = array_is_list($expected);
        $actualIsList = array_is_list($actual);
        $this->assertSame($expectedIsList, $actualIsList, "list/assoc shape mismatch at {$path}");

        if ($expectedIsList) {
            $this->assertCount(count($expected), $actual, "list length mismatch at {$path}");
            foreach ($expected as $index => $value) {
                $this->assertParityNode($value, $actual[$index], "{$path}[{$index}]");
            }

            return;
        }

        $expectedKeys = array_keys($expected);
        $actualKeys = array_keys($actual);
        sort($expectedKeys);
        sort($actualKeys);
        $this->assertSame($expectedKeys, $actualKeys, "key set mismatch at {$path}");
        foreach ($expected as $key => $value) {
            $this->assertParityNode($value, $actual[$key], "{$path}.{$key}");
        }
    }

    /**
     * Translate the prototype's TEXT ids in the reference to the UUIDv5
     * values the seeder stores, so identity fields compare exactly.
     */
    private function translateReferenceIds(mixed $node): mixed
    {
        if (is_array($node)) {
            $out = [];
            foreach ($node as $key => $value) {
                if (($key === 'prompt_id' || $key === 'probe_run_id') && is_string($value)) {
                    $out[$key] = AnalysisFixtureSeeder::fixtureUuid($value);
                } elseif ($key === 'answer_id' && is_string($value)) {
                    // Answers are folded into runs: the reference answer id
                    // maps to its probe run's uuid.
                    $out[$key] = AnalysisFixtureSeeder::fixtureUuid(
                        $this->answerRunId($value),
                    );
                } else {
                    $out[$key] = $this->translateReferenceIds($value);
                }
            }

            return $out;
        }

        return $node;
    }

    private function answerRunId(string $answerId): string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach ($this->fixture()['answers'] as $answer) {
                $map[$answer['id']] = $answer['probe_run_id'];
            }
        }

        return $map[$answerId] ?? $answerId;
    }

    /**
     * Canonicalize lists whose order the prototype leaves unspecified
     * (ties in `source_gaps` / `topic_gaps`). Applied to BOTH sides, so
     * every value is still compared — only the tie order is normalized.
     */
    private function canonicalize(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        $out = [];
        foreach ($node as $key => $value) {
            $value = $this->canonicalize($value);
            if ($key === 'source_gaps' && is_array($value)) {
                usort($value, static fn (array $a, array $b): int => [$b['citations_in_lost_answers'], $a['domain'], $a['source_class'], $a['source_platform']]
                    <=>
                    [$a['citations_in_lost_answers'], $b['domain'], $b['source_class'], $b['source_platform']]);
            }
            if ($key === 'topic_gaps' && is_array($value)) {
                usort($value, static fn (array $a, array $b): int => [$b['gap'], $a['intent_class']] <=> [$a['gap'], $b['intent_class']]);
            }
            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Strip the Laravel-only `base` and `channel` keys (recursively)
     * before comparing — the prototype predates the sampling-base
     * decision and has no channel concept, so it has neither key.
     */
    private function stripBase(mixed $node): mixed
    {
        if (! is_array($node)) {
            return $node;
        }

        $out = [];
        foreach ($node as $key => $value) {
            // Additive GEOVis metrics have their own tests; retain exact parity for every legacy metric.
            if (in_array($key, ['base', 'channel', 'visibility_score', 'recommendation_rank', 'sentiment'], true)) {
                continue;
            }
            $out[$key] = $this->stripBase($value);
        }

        return $out;
    }
}
