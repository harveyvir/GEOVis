<?php

namespace Tests\Support;

use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hand-built metric fixture: a line-for-line port of the `conn` fixture in
 * `code/tests/test_metrics.py`, so the ported metric tests assert the same
 * hand-computed values as the Python suite.
 *
 * GPT answers (5):
 *   A1 (p1, recommendation): Lumina Air x2 (pos 10, 100), AeroPure x1.
 *       Citations: 1 owned, 2 earned (rtings), 1 other (reddit).
 *   A2 (p1, recommendation): Lumina Air x1 (pos 50).
 *       Citations: 1 owned, 1 earned (consumerreports), 1 competitor.
 *   A3 (p1, recommendation): AeroPure x2.
 *       Citations: 1 competitor, 1 earned (rtings).
 *   A4 (p2, informational): AeroPure x1, ClearWind x1.
 *       Citations: 1 competitor, 1 earned (rtings), 1 other (wikipedia).
 *   A5 (p2, informational): ClearWind x1.
 *       Citations: 2 earned (rtings, consumerreports).
 * Doubao answers (2, both p1):
 *   D1: Lumina Air x1, fanout keywords x3 / refs x4. Citations: 1 owned,
 *       1 toutiao, 1 douyin, 1 earned (zhihu).
 *   D2: AeroPure x1, no fanout. Citations: toutiao, douyin, baike, competitor.
 * Plus a failed GPT run (g6, p1) with no answer, which must not count
 * anywhere.
 *
 * Differences from the Python fixture, all metric-neutral:
 * - The answer is folded into the run (`answer_text`); the run IS the answer.
 * - Citation `position` is the canonical 0-based value with legacy 1-based
 *   `rank` alongside (the Python fixture uses 1-based positions throughout,
 *   but no metric reads citation position).
 * - Doubao fanout lives in the run's `analysis_json['fanout']` (per the
 *   implementation plan §6 Phase 1 decision), not in a separate answer row.
 * - Run/prompt uuids are real UUIDs; callers look rows up via the returned
 *   models instead of the Python TEXT ids.
 */
final class MetricsFixture
{
    public const BRAND = 'Lumina Air';

    /** @var list<string> */
    public const COMPETITORS = ['AeroPure', 'ClearWind'];

    /** @var list<string> */
    public const BRAND_DOMAINS = ['luminaair.example.com'];

    /**
     * Seed the hand-built fixture.
     *
     * @param  string|null  $createdAt  Wall-clock datetime applied to every
     *                                  run (e.g. '2026-11-10 09:00:00'); pass
     *                                  one value to force a single-day sample
     *                                  for the per-day degenerate case.
     * @return array{prompt1: Prompt, prompt2: Prompt, runs: array<string, ProbeRun>}
     */
    public static function seedHandBuilt(?string $createdAt = null): array
    {
        $prompt1 = self::createPrompt('recommendation');
        $prompt2 = self::createPrompt('informational');

        $runs = [];
        $runs['g1'] = self::createRun($prompt1, 'gpt', str_repeat('x', 200), $createdAt);
        self::mention($runs['g1'], self::BRAND, 10, 'brand');
        self::mention($runs['g1'], self::BRAND, 100, 'brand');
        self::mention($runs['g1'], 'AeroPure', 150, 'competitor');
        self::citation($runs['g1'], 'luminaair.example.com', 'owned');
        self::citation($runs['g1'], 'rtings.com', 'earned');
        self::citation($runs['g1'], 'rtings.com', 'earned');
        self::citation($runs['g1'], 'reddit.com', 'other');

        $runs['g2'] = self::createRun($prompt1, 'gpt', str_repeat('x', 200), $createdAt);
        self::mention($runs['g2'], self::BRAND, 50, 'brand');
        self::citation($runs['g2'], 'luminaair.example.com', 'owned');
        self::citation($runs['g2'], 'consumerreports.org', 'earned');
        self::citation($runs['g2'], 'aeropure.example.com', 'competitor');

        $runs['g3'] = self::createRun($prompt1, 'gpt', str_repeat('x', 200), $createdAt);
        self::mention($runs['g3'], 'AeroPure', 20, 'competitor');
        self::mention($runs['g3'], 'AeroPure', 80, 'competitor');
        self::citation($runs['g3'], 'aeropure.example.com', 'competitor');
        self::citation($runs['g3'], 'rtings.com', 'earned');

        $runs['g4'] = self::createRun($prompt2, 'gpt', str_repeat('x', 200), $createdAt);
        self::mention($runs['g4'], 'AeroPure', 30, 'competitor');
        self::mention($runs['g4'], 'ClearWind', 90, 'competitor');
        self::citation($runs['g4'], 'aeropure.example.com', 'competitor');
        self::citation($runs['g4'], 'rtings.com', 'earned');
        self::citation($runs['g4'], 'en.wikipedia.org', 'other');

        $runs['g5'] = self::createRun($prompt2, 'gpt', str_repeat('x', 200), $createdAt);
        self::mention($runs['g5'], 'ClearWind', 40, 'competitor');
        self::citation($runs['g5'], 'rtings.com', 'earned');
        self::citation($runs['g5'], 'consumerreports.org', 'earned');

        $runs['d1'] = self::createRun($prompt1, 'doubao', str_repeat('x', 200), $createdAt, [
            'analysis_json' => [
                'fixture' => true,
                'fanout' => [
                    'keywords' => ['空气净化器推荐', 'Lumina Air 评测', '除甲醛'],
                    'keyword_count' => 3,
                    'ref_count' => 4,
                ],
            ],
        ]);
        self::mention($runs['d1'], self::BRAND, 15, 'brand');
        self::citation($runs['d1'], 'luminaair.example.com', 'owned');
        self::citation($runs['d1'], 'toutiao.com', 'ecosystem', 'toutiao');
        self::citation($runs['d1'], 'douyin.com', 'ecosystem', 'douyin');
        self::citation($runs['d1'], 'zhihu.com', 'earned');

        $runs['d2'] = self::createRun($prompt1, 'doubao', str_repeat('x', 200), $createdAt);
        self::mention($runs['d2'], 'AeroPure', 25, 'competitor');
        self::citation($runs['d2'], 'toutiao.com', 'ecosystem', 'toutiao');
        self::citation($runs['d2'], 'douyin.com', 'ecosystem', 'douyin');
        self::citation($runs['d2'], 'baike.baidu.com', 'ecosystem', 'baike');
        self::citation($runs['d2'], 'aeropure.example.com', 'competitor');

        // A failed run must not count anywhere.
        $runs['g6'] = self::createRun($prompt1, 'gpt', null, $createdAt, [
            'status' => ProbeRun::STATUS_FAILED,
        ]);

        return ['prompt1' => $prompt1, 'prompt2' => $prompt2, 'runs' => $runs];
    }

    private static function createPrompt(string $intentClass): Prompt
    {
        return Prompt::query()->create([
            'uuid' => (string) Str::uuid(),
            'canonical_text' => 'prompt '.$intentClass,
            'intent_class' => $intentClass,
            'bank_version' => 'test-1',
            'tier' => 'core',
            'language' => 'en',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private static function createRun(Prompt $prompt, string $assistant, ?string $answerText, ?string $createdAt, array $overrides = []): ProbeRun
    {
        $attributes = array_merge([
            'uuid' => (string) Str::uuid(),
            'keyword' => 'air purifier',
            'provider_type' => $assistant === 'gpt'
                ? ProbeRun::PROVIDER_GPT_RESPONSES
                : ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES,
            'prompt_id' => $prompt->id,
            'assistant' => $assistant,
            'account_cohort' => 'test',
            'status' => ProbeRun::STATUS_COMPLETED,
            'answer_text' => $answerText,
            'completion_state' => 'complete',
        ], $overrides);

        $run = ProbeRun::query()->create($attributes);

        if ($createdAt !== null) {
            // created_at/updated_at are not mass-assignable: set them
            // with a direct update (a save() would re-touch updated_at).
            DB::table('probe_runs')->where('id', $run->id)->update([
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        }

        return $run;
    }

    private static function mention(ProbeRun $run, string $entity, int $position, string $entityType): Mention
    {
        return Mention::query()->create([
            'probe_run_id' => $run->id,
            'entity' => $entity,
            'entity_type' => $entityType,
            'position' => $position,
            'linked' => false,
            'sentiment' => 'positive',
        ]);
    }

    private static function citation(ProbeRun $run, string $domain, string $sourceClass, string $platform = 'web'): Citation
    {
        $position = $run->citations()->count();

        return Citation::query()->create([
            'probe_run_id' => $run->id,
            'source_type' => 'web',
            'title' => 'title '.$domain.' '.$position,
            'url' => 'https://'.$domain.'/',
            'domain' => $domain,
            'source_class' => $sourceClass,
            'source_platform' => $platform,
            'position' => $position,
            'rank' => $position + 1,
        ]);
    }
}
