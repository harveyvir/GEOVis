<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Competitor;
use InvalidArgumentException;

/**
 * The metrics engine's entry point: all per-assistant visibility metrics
 * for one brand, in one dict — a port of the prototype's
 * `compute_all_metrics()` (`code/geoflow/metrics.py`), plus the per-day
 * sampling base the prototype does not have.
 *
 * Sampling bases (Haodi's decision — both are provided, each view states
 * its own `n` and base explicitly):
 * - `all_runs`: prototype semantics exactly — every completed run with an
 *   answer pooled. This is what the parity gate checks. Rate metrics
 *   carry Wilson 95% CIs.
 * - `per_day`: each metric computed per calendar day over that day's
 *   completed runs, then aggregated across days with equal day weights
 *   (rates average across days; counts sum). Wilson CIs do NOT apply
 *   here — Wilson is a property of a pooled rate — so the per-day view
 *   reports mean + sample stdev across days instead. Each metric payload
 *   carries the `daily` series (single-day pooled payloads, base
 *   `all_runs`) so the aggregation is auditable.
 *
 * Aggregation rules for the per-day headline (documented because the
 * prototype defines none):
 * - Rate metrics: mean of daily rates over days where the metric is
 *   defined (n > 0); a rate with n = 0 is undefined, not 0. `count` and
 *   `n` sum across days. `n_days_with_data` counts the defined days.
 * - First-mention position: mean/median/mean_normalized average across
 *   defined days; min/max take the extremes; `stdev` is the stdev of the
 *   daily means.
 * - Source mix / AI DA: counts sum across days; shares average across ALL
 *   days (a class/domain absent on a day contributes a 0.0 share that
 *   day — an absent share genuinely is 0, unlike an undefined rate).
 *   AI DA `brands_funnelled` takes the max across days.
 * - Query fanout: means average across days with fanout data; `n` and
 *   `runs_total` sum; `top_keywords` is the pooled top-15 (exact — taken
 *   from the pooled computation, not merged from per-day top-15s, which
 *   could drop a keyword that ranks 16th every day but high pooled).
 *
 * One documented approximation: per-day AI DA and source-mix shares
 * average the per-day breakdowns, which are capped (AI DA top-20 per
 * day). A domain outside a day's top-20 contributes a 0.0 share for that
 * day; with the fixture's 17 domains this never bites, and in production
 * it only understates long-tail domains that would not make the headline
 * top-20 anyway.
 * - Citation persistence has no headline `per_prompt`: per-prompt
 *   persistence is a pooled-view concept; each daily entry carries its
 *   own `per_prompt`.
 *
 * Gap analysis (`gapAnalysis()`) is pooled-only in v0.1: gaps are defined
 * on the whole sample, and there is no per-day gap view.
 *
 * Never call this with two assistants and merge the results — call it
 * once per assistant and display the outputs side by side. The same
 * holds for channels: call once per (assistant, channel) pair — Ark
 * results and doubao.com results are never blended. A null channel
 * means "pooled across channels" (the pre-channel behavior, which the
 * parity gate verifies).
 */
final class MetricsService
{
    public const BASE_ALL_RUNS = 'all_runs';

    public const BASE_PER_DAY = 'per_day';

    /** @var list<string> */
    private const RATE_METRICS = [
        'mention_rate',
        'citation_share',
        'share_of_model',
        'citation_rate',
        'citation_persistence',
    ];

    public function __construct(
        private readonly RateMetrics $rates,
        private readonly PositionMetrics $positions,
        private readonly SourceMetrics $sources,
        private readonly FanoutMetrics $fanout,
        private readonly GapAnalysisService $gaps,
        private readonly VisibilityMetrics $visibility = new VisibilityMetrics,
    ) {}

    /**
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains
     * @param  list<int>|null  $promptIds  Optional prompt-bank filter (P5:
     *                                     the per-market dashboard matrix
     *                                     restricts the sample to one
     *                                     market's prompts). Null = the
     *                                     whole brand/assistant sample.
     *                                     NOTE: `n_runs` is NOT filtered
     *                                     by prompt — `Sample::allRuns()`
     *                                     deliberately ignores the prompt
     *                                     filter (prototype semantics) —
     *                                     so a market-scoped payload
     *                                     reports a brand/assistant-wide
     *                                     `n_runs` alongside filtered
     *                                     `n_answers`/`n_prompts`.
     * @param  string|null  $channel  Optional collection channel (`api` |
     *                                `web`). Null = pooled across channels
     *                                (pre-channel behavior). Unlike the
     *                                prompt filter, the channel filter DOES
     *                                scope `n_runs` (see `Sample`).
     * @return array<string, mixed>
     */
    public function computeAll(string $assistant, string $brand, array $competitors = [], ?array $brandDomains = null, string $base = self::BASE_ALL_RUNS, ?array $promptIds = null, ?string $channel = null): array
    {
        return match ($base) {
            self::BASE_ALL_RUNS => $this->computeAllRuns($assistant, $brand, $competitors, $brandDomains, $promptIds, $channel),
            self::BASE_PER_DAY => $this->computePerDay($assistant, $brand, $competitors, $brandDomains, $promptIds, $channel),
            default => throw new InvalidArgumentException(
                "Unknown sampling base '{$base}'. Expected 'all_runs' or 'per_day'."
            ),
        };
    }

    /**
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains
     * @return array<string, mixed>
     */
    public function gapAnalysis(string $assistant, string $brand, array $competitors = [], ?array $brandDomains = null, int $limit = 50, ?string $channel = null): array
    {
        return $this->gaps->gapAnalysis($assistant, $brand, $competitors, $brandDomains, $limit, $channel);
    }

    /**
     * The 4th gap (P6 — separate from `gapAnalysis()` by design, see
     * GapAnalysisService::recommendedNeverCited): tracked competitors
     * mentioned in answers but never cited from their own domains.
     *
     * @param  list<Competitor>  $competitors
     * @return list<array{competitor: string, domains: list<string>, mentions: int, answers_mentioned: int, citations: int}>
     */
    public function recommendedNeverCited(string $assistant, array $competitors = [], ?string $channel = null, ?int $brandId = null): array
    {
        return $this->gaps->recommendedNeverCited($assistant, $competitors, $channel, $brandId);
    }

    /**
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains
     * @param  list<int>|null  $promptIds
     * @return array<string, mixed>
     */
    private function computeAllRuns(string $assistant, string $brand, array $competitors, ?array $brandDomains, ?array $promptIds = null, ?string $channel = null): array
    {
        $sample = new Sample($assistant, $promptIds, null, $channel, Brand::query()->where('name', $brand)->value('id'));

        return $this->computeForSample($sample, $assistant, $brand, $competitors, $brandDomains);
    }

    /**
     * The full metric set for one sample (the whole assistant, or one day
     * of it). Daily entries reuse this verbatim — a daily entry IS a
     * single-day pooled computation.
     *
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains
     * @return array<string, mixed>
     */
    private function computeForSample(Sample $sample, string $assistant, string $brand, array $competitors, ?array $brandDomains): array
    {
        return [
            'assistant' => $assistant,
            'channel' => $sample->channel,
            'brand' => $brand,
            'competitors' => array_values($competitors),
            'base' => self::BASE_ALL_RUNS,
            'n_answers' => $sample->answeredRuns()->count(),
            'n_prompts' => $sample->completedRuns()->distinct()->count('probe_runs.prompt_id'),
            'n_runs' => $sample->allRuns()->count(),
            'mention_rate' => $this->rates->mentionRate($sample, $brand),
            'citation_share' => $this->rates->citationShare($sample, $brand),
            'share_of_model' => $this->rates->shareOfModel($sample, $brand, $competitors),
            'first_mention_position' => $this->positions->firstMentionPosition($sample, $brand),
            'source_mix' => $this->sources->sourceMix($sample),
            'citation_rate' => $this->rates->citationRate($sample, $brand, $brandDomains),
            'ai_da' => $this->sources->aiDa($sample),
            'query_fanout' => $this->fanout->queryFanout($sample),
            'citation_persistence' => $this->rates->citationPersistence($sample, $brand, $brandDomains),
            ...$this->visibility->compute($sample, $brand, $brandDomains),
        ];
    }

    /**
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains
     * @param  list<int>|null  $promptIds
     * @return array<string, mixed>
     */
    private function computePerDay(string $assistant, string $brand, array $competitors, ?array $brandDomains, ?array $promptIds = null, ?string $channel = null): array
    {
        $sample = new Sample($assistant, $promptIds, null, $channel, Brand::query()->where('name', $brand)->value('id'));
        $dates = $sample->dates();

        /** @var array<string, array<string, mixed>> $dailyPayloads */
        $dailyPayloads = [];
        foreach ($dates as $date) {
            $dailyPayloads[$date] = $this->computeForSample(
                $sample->withDate($date), $assistant, $brand, $competitors, $brandDomains,
            );
        }

        // The pooled payload supplies the exact pooled top keywords for the
        // fanout headline (see aggregateFanout).
        $pooled = $this->computeForSample($sample, $assistant, $brand, $competitors, $brandDomains);

        $out = [
            'assistant' => $assistant,
            'channel' => $channel,
            'brand' => $brand,
            'competitors' => array_values($competitors),
            'base' => self::BASE_PER_DAY,
            'n_answers' => $pooled['n_answers'],
            'n_prompts' => $pooled['n_prompts'],
            'n_runs' => $pooled['n_runs'],
            'n_days' => count($dates),
            'dates' => $dates,
        ];

        foreach (self::RATE_METRICS as $key) {
            $out[$key] = $this->aggregateRateMetric($key, $dailyPayloads, $assistant, $brand);
        }
        $out['first_mention_position'] = $this->aggregatePositionMetric($dailyPayloads, $assistant, $brand);
        $out['source_mix'] = $this->aggregateSourceMix($dailyPayloads, $assistant);
        $out['ai_da'] = $this->aggregateAiDa($dailyPayloads, $assistant);
        $out['query_fanout'] = $this->aggregateFanout($dailyPayloads, $assistant, $pooled['query_fanout']['top_keywords']);
        foreach (['visibility_score', 'recommendation_rank'] as $key) {
            $daily = $this->dailySeries($dailyPayloads, $key);
            $out[$key] = $pooled[$key];
            $out[$key]['base'] = self::BASE_PER_DAY;
            $out[$key]['daily'] = $daily;
            $fields = $key === 'visibility_score' ? ['score'] : ['mean', 'first_place_rate'];
            foreach ($fields as $field) {
                $values = array_values(array_filter(array_column($daily, $field), static fn ($value): bool => $value !== null));
                $out[$key][$field] = $values === [] ? null : MetricsMath::mean($values);
            }
            if ($key === 'visibility_score') {
                foreach (array_keys(VisibilityMetrics::WEIGHTS) as $component) {
                    $values = array_values(array_filter(array_map(static fn ($day) => $day['components'][$component], $daily), static fn ($value): bool => $value !== null));
                    $out[$key]['components'][$component] = $values === [] ? null : MetricsMath::mean($values);
                }
            }
        }
        $out['sentiment'] = $pooled['sentiment'];

        return $out;
    }

    /**
     * Daily series for one metric: each day's pooled payload plus its date.
     *
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @return list<array<string, mixed>>
     */
    private function dailySeries(array $dailyPayloads, string $key): array
    {
        $series = [];
        foreach ($dailyPayloads as $date => $payload) {
            $entry = $payload[$key];
            $entry['date'] = $date;
            $series[] = $entry;
        }

        return $series;
    }

    /**
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @return array<string, mixed>
     */
    private function aggregateRateMetric(string $key, array $dailyPayloads, string $assistant, string $brand): array
    {
        $daily = $this->dailySeries($dailyPayloads, $key);
        $defined = array_values(array_filter($daily, fn (array $day): bool => $day['n'] > 0));
        $dailyRates = array_map(fn (array $day): float => (float) $day['rate'], $defined);

        $out = [
            'metric' => $key,
            'assistant' => $assistant,
            'brand' => $brand,
            'base' => self::BASE_PER_DAY,
            'rate' => MetricsMath::mean($dailyRates),
            'stdev' => MetricsMath::sampleStdev($dailyRates),
            'count' => array_sum(array_map(fn (array $day): int => (int) $day['count'], $daily)),
            'n' => array_sum(array_map(fn (array $day): int => (int) $day['n'], $daily)),
            'n_days' => count($daily),
            'n_days_with_data' => count($defined),
            'daily' => $daily,
        ];

        if ($key === 'share_of_model') {
            $mentionsByBrand = [];
            foreach ($daily as $day) {
                foreach ($day['mentions_by_brand'] as $name => $count) {
                    $mentionsByBrand[$name] = ($mentionsByBrand[$name] ?? 0) + (int) $count;
                }
            }
            $out['mentions_by_brand'] = $mentionsByBrand;
        }

        if ($key === 'citation_persistence') {
            $out['persistent_prompts'] = array_sum(
                array_map(fn (array $day): int => (int) $day['persistent_prompts'], $daily),
            );
            $out['prompts_with_repeats'] = $out['n'];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @return array<string, mixed>
     */
    private function aggregatePositionMetric(array $dailyPayloads, string $assistant, string $brand): array
    {
        $daily = $this->dailySeries($dailyPayloads, 'first_mention_position');
        $defined = array_values(array_filter($daily, fn (array $day): bool => $day['n'] > 0));

        $means = array_map(fn (array $day): float => (float) $day['mean'], $defined);
        $medians = array_map(fn (array $day): float => (float) $day['median'], $defined);
        $normalized = array_map(fn (array $day): float => (float) $day['mean_normalized'], $defined);
        $mins = array_filter(
            array_map(fn (array $day) => $day['min'], $defined),
            fn ($min): bool => $min !== null,
        );
        $maxes = array_filter(
            array_map(fn (array $day) => $day['max'], $defined),
            fn ($max): bool => $max !== null,
        );

        return [
            'metric' => 'first_mention_position',
            'assistant' => $assistant,
            'brand' => $brand,
            'base' => self::BASE_PER_DAY,
            'mean' => MetricsMath::mean($means),
            'median' => MetricsMath::mean($medians),
            'min' => $mins === [] ? null : min($mins),
            'max' => $maxes === [] ? null : max($maxes),
            'mean_normalized' => MetricsMath::mean($normalized),
            'stdev' => MetricsMath::sampleStdev($means),
            'n' => array_sum(array_map(fn (array $day): int => (int) $day['n'], $daily)),
            'n_days' => count($daily),
            'n_days_with_data' => count($defined),
            'daily' => $daily,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @return array<string, mixed>
     */
    private function aggregateSourceMix(array $dailyPayloads, string $assistant): array
    {
        $daily = $this->dailySeries($dailyPayloads, 'source_mix');
        $nDays = count($daily);

        return [
            'metric' => 'source_mix',
            'assistant' => $assistant,
            'base' => self::BASE_PER_DAY,
            'n' => array_sum(array_map(fn (array $day): int => (int) $day['n'], $daily)),
            'n_days' => $nDays,
            'by_class' => $this->aggregateBreakdown($daily, 'by_class', $nDays),
            'by_platform' => $this->aggregateBreakdown($daily, 'by_platform', $nDays),
            'daily' => $daily,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $daily
     * @return array<string, array{count: int, share: float}>
     */
    private function aggregateBreakdown(array $daily, string $key, int $nDays): array
    {
        $totals = [];
        foreach ($daily as $day) {
            foreach ($day[$key] as $name => $row) {
                $totals[$name] ??= ['count' => 0, 'share_sum' => 0.0];
                $totals[$name]['count'] += (int) $row['count'];
                $totals[$name]['share_sum'] += (float) $row['share'];
            }
        }

        $out = [];
        foreach ($totals as $name => $totalsRow) {
            $out[$name] = [
                'count' => $totalsRow['count'],
                'share' => $nDays > 0 ? $totalsRow['share_sum'] / $nDays : 0.0,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @return array<string, mixed>
     */
    private function aggregateAiDa(array $dailyPayloads, string $assistant): array
    {
        $daily = $this->dailySeries($dailyPayloads, 'ai_da');
        $nDays = count($daily);

        $totals = [];
        foreach ($daily as $day) {
            foreach ($day['domains'] as $row) {
                $domain = (string) $row['domain'];
                $totals[$domain] ??= ['citations' => 0, 'share_sum' => 0.0, 'brands_funnelled' => 0];
                $totals[$domain]['citations'] += (int) $row['citations'];
                $totals[$domain]['share_sum'] += (float) $row['share'];
                $totals[$domain]['brands_funnelled'] = max(
                    $totals[$domain]['brands_funnelled'],
                    (int) $row['brands_funnelled'],
                );
            }
        }

        $domains = [];
        foreach ($totals as $domain => $totalsRow) {
            $domains[] = [
                'domain' => $domain,
                'citations' => $totalsRow['citations'],
                'share' => $nDays > 0 ? $totalsRow['share_sum'] / $nDays : 0.0,
                'brands_funnelled' => $totalsRow['brands_funnelled'],
            ];
        }
        usort($domains, static fn (array $a, array $b): int => [$b['citations'], $a['domain']] <=> [$a['citations'], $b['domain']]);

        return [
            'metric' => 'ai_da',
            'assistant' => $assistant,
            'base' => self::BASE_PER_DAY,
            'n' => array_sum(array_map(fn (array $day): int => (int) $day['n'], $daily)),
            'n_days' => $nDays,
            'domains' => array_slice($domains, 0, 20),
            'daily' => $daily,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $dailyPayloads
     * @param  list<array{keyword: string, count: int}>  $pooledTopKeywords  The exact pooled top-15.
     * @return array<string, mixed>
     */
    private function aggregateFanout(array $dailyPayloads, string $assistant, array $pooledTopKeywords): array
    {
        $daily = $this->dailySeries($dailyPayloads, 'query_fanout');
        $defined = array_values(array_filter($daily, fn (array $day): bool => $day['n'] > 0));

        $meanKeywords = array_map(fn (array $day): float => (float) $day['mean_keywords'], $defined);
        $meanRefs = array_map(fn (array $day): float => (float) $day['mean_refs'], $defined);

        return [
            'metric' => 'query_fanout',
            'assistant' => $assistant,
            'base' => self::BASE_PER_DAY,
            'n' => array_sum(array_map(fn (array $day): int => (int) $day['n'], $daily)),
            'runs_total' => array_sum(array_map(fn (array $day): int => (int) $day['runs_total'], $daily)),
            'mean_keywords' => MetricsMath::mean($meanKeywords),
            'mean_refs' => MetricsMath::mean($meanRefs),
            'top_keywords' => $pooledTopKeywords,
            'n_days' => count($daily),
            'n_days_with_data' => count($defined),
            'daily' => $daily,
        ];
    }
}
