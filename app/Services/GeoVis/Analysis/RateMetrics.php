<?php

namespace App\Services\GeoVis\Analysis;

use Illuminate\Support\Facades\DB;

/**
 * The five rate metrics, ported from `code/geoflow/metrics.py`:
 * mention rate, citation share, Share of Model, Citation Rate, citation
 * persistence. Every method takes the `Sample` first (per-assistant,
 * never blended) and returns the prototype's payload shape plus the
 * sampling `base` (`all_runs` — these methods always compute pooled
 * semantics; the per-day aggregation lives in `MetricsService`).
 *
 * Rates carry a Wilson 95% CI (z=1.96, `(0.0, 0.0)` when n=0), exactly as
 * in the prototype.
 */
final class RateMetrics
{
    /**
     * Share of answers naming the brand.
     * `n` = answers in the sample; `count` = answers with >= 1 brand mention.
     *
     * @return array<string, mixed>
     */
    public function mentionRate(Sample $sample, string $brand): array
    {
        $n = $sample->answeredRuns()->count();
        $k = $sample->mentions()
            ->whereRaw('LOWER(entity) = ?', [mb_strtolower($brand)])
            ->distinct()
            ->count('probe_run_id');

        $out = $this->rate($k, $n);
        $out['assistant'] = $sample->assistant;
        $out['brand'] = $brand;
        $out['metric'] = 'mention_rate';
        $out['base'] = MetricsService::BASE_ALL_RUNS;

        return $out;
    }

    /**
     * Share of citation slots pointing to owned sources
     * (`source_class = 'owned'`). `n` = citation slots; `count` = owned
     * slots. `brand` is recorded for a uniform signature; ownership is
     * decided by `source_class`, not by name match.
     *
     * @return array<string, mixed>
     */
    public function citationShare(Sample $sample, ?string $brand = null): array
    {
        $n = $sample->citations()->count();
        $k = $sample->citations()->where('source_class', 'owned')->count();

        $out = $this->rate($k, $n);
        $out['assistant'] = $sample->assistant;
        $out['brand'] = $brand;
        $out['metric'] = 'citation_share';
        $out['base'] = MetricsService::BASE_ALL_RUNS;

        return $out;
    }

    /**
     * Brand mentions / all brand mentions in the sample. The denominator
     * counts mention ROWS for the brand plus every listed competitor
     * (case-insensitive entity match). `n` = total brand mentions;
     * `count` = brand mentions.
     *
     * @param  list<string>  $competitors
     * @return array<string, mixed>
     */
    public function shareOfModel(Sample $sample, string $brand, array $competitors = []): array
    {
        $names = array_merge([$brand], $competitors);
        $lowerNames = array_map(fn (string $name): string => mb_strtolower($name), $names);

        $rows = $sample->mentions()
            ->selectRaw('LOWER(entity) as entity, COUNT(*) as cnt')
            ->whereIn(DB::raw('LOWER(entity)'), $lowerNames)
            ->groupByRaw('LOWER(entity)')
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row->entity] = (int) $row->cnt;
        }
        $total = array_sum($counts);
        $k = $counts[mb_strtolower($brand)] ?? 0;

        $out = $this->rate($k, $total);
        $out['assistant'] = $sample->assistant;
        $out['brand'] = $brand;
        $out['metric'] = 'share_of_model';
        $out['base'] = MetricsService::BASE_ALL_RUNS;
        $mentionsByBrand = [];
        foreach ($names as $name) {
            $mentionsByBrand[$name] = $counts[mb_strtolower($name)] ?? 0;
        }
        $out['mentions_by_brand'] = $mentionsByBrand;

        return $out;
    }

    /**
     * Share of answers citing the brand's own domain. `n` = answers;
     * `count` = answers with >= 1 citation whose domain matches
     * `$brandDomains` (exact, case-insensitive) or — when no domains are
     * given — the brand-name slug fallback (substring match on the
     * lowercased alphanumeric slug, e.g. `luminaair`).
     *
     * @param  list<string>|null  $brandDomains
     * @return array<string, mixed>
     */
    public function citationRate(Sample $sample, string $brand, ?array $brandDomains = null): array
    {
        $n = $sample->answeredRuns()->count();

        $query = $sample->citations();
        if ($brandDomains) {
            $query->where(function ($q) use ($brandDomains): void {
                foreach ($brandDomains as $domain) {
                    $q->orWhereRaw('LOWER(domain) = ?', [mb_strtolower($domain)]);
                }
            });
        } else {
            $query->whereRaw('LOWER(domain) LIKE ?', ['%'.self::slug($brand).'%']);
        }
        $k = $query->distinct()->count('probe_run_id');

        $out = $this->rate($k, $n);
        $out['assistant'] = $sample->assistant;
        $out['brand'] = $brand;
        $out['metric'] = 'citation_rate';
        $out['base'] = MetricsService::BASE_ALL_RUNS;

        return $out;
    }

    /**
     * Stability of citation presence across repeat runs of the same prompt.
     * A run's citation status is whether its answer cites an owned source.
     * The rate is the share of prompts (with >= 2 answered runs) where the
     * status is identical across all repeats. `n` = prompts with >= 2 runs.
     * `brand` is recorded for symmetry; ownership is decided by
     * `source_class`. `$brandDomains` is accepted for signature symmetry
     * with the prototype and unused.
     *
     * `per_prompt` entries are keyed by the prompt's uuid and ordered by the
     * prompt-bank row's insertion order (primary key). The prototype sorts
     * by its TEXT prompt id; on fixture data insertion order IS id order
     * (demo-p01…demo-p12), so the two orders agree there. Sorting by uuid
     * would not reproduce it: the seeder's UUIDv5 mapping is a hash.
     *
     * @param  list<string>|null  $brandDomains
     * @return array<string, mixed>
     */
    public function citationPersistence(Sample $sample, ?string $brand = null, ?array $brandDomains = null): array
    {
        $runs = $sample->answeredRuns()
            ->with('prompt:id,uuid')
            ->select('id', 'prompt_id')
            ->orderBy('prompt_id')
            ->get();

        $ownedRunIds = $sample->citations()
            ->where('source_class', 'owned')
            ->distinct()
            ->pluck('probe_run_id')
            ->all();
        $ownedSet = array_flip($ownedRunIds);

        $byPrompt = [];
        $sortKey = [];
        foreach ($runs as $run) {
            // Runs without a prompt-bank row (legacy) fall back to their
            // run id as the grouping key and sort after all real prompts;
            // the prototype's prompt_id is never NULL, so this only
            // affects pre-analysis runs.
            $key = $run->prompt?->uuid ?? ('run:'.$run->id);
            $byPrompt[$key][] = isset($ownedSet[$run->id]) ? 1 : 0;
            $sortKey[$key] = $run->prompt?->id ?? (1_000_000_000 + (int) $run->id);
        }

        $multi = array_filter($byPrompt, fn (array $statuses): bool => count($statuses) >= 2);
        $persistent = 0;
        foreach ($multi as $statuses) {
            if (count(array_unique($statuses)) === 1) {
                $persistent++;
            }
        }

        uksort($multi, fn (string $a, string $b): int => $sortKey[$a] <=> $sortKey[$b]);
        $perPrompt = [];
        foreach ($multi as $promptId => $statuses) {
            $perPrompt[] = [
                'prompt_id' => $promptId,
                'runs' => count($statuses),
                'cited_runs' => array_sum($statuses),
                'persistent' => count(array_unique($statuses)) === 1,
            ];
        }

        $out = $this->rate($persistent, count($multi));
        $out['assistant'] = $sample->assistant;
        $out['brand'] = $brand;
        $out['metric'] = 'citation_persistence';
        $out['base'] = MetricsService::BASE_ALL_RUNS;
        $out['persistent_prompts'] = $persistent;
        $out['prompts_with_repeats'] = count($multi);
        $out['per_prompt'] = $perPrompt;

        return $out;
    }

    /**
     * Brand name squashed to lowercase alphanumerics, e.g.
     * 'Lumina Air' -> 'luminaair'. Mirrors the prototype's `_slug`.
     */
    public static function slug(string $name): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($name));
    }

    /**
     * Standard rate payload: value + Wilson CI + sample size.
     *
     * @return array{rate: float, count: int, n: int, ci_low: float, ci_high: float}
     */
    private function rate(int $k, int $n): array
    {
        [$lo, $hi] = MetricsMath::wilsonInterval($k, $n);

        return [
            'rate' => $n ? (float) ($k / $n) : 0.0,
            'count' => $k,
            'n' => $n,
            'ci_low' => $lo,
            'ci_high' => $hi,
        ];
    }
}
