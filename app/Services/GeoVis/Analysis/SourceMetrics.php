<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Mention;
use Illuminate\Database\Eloquent\Builder;

/**
 * Source-side metrics, ported from `code/geoflow/metrics.py`:
 * source mix (citation counts/shares by `source_class` and by
 * `source_platform`) and AI DA (per-domain citation counts, ranked).
 *
 * NULL classes/platforms/domains collapse to `'unknown'`, as in the
 * prototype's `COALESCE(..., 'unknown')`.
 */
final class SourceMetrics
{
    /**
     * @return array<string, mixed>
     */
    public function sourceMix(Sample $sample): array
    {
        $n = $sample->citations()->count();

        return [
            'metric' => 'source_mix',
            'assistant' => $sample->assistant,
            'base' => MetricsService::BASE_ALL_RUNS,
            'n' => $n,
            'by_class' => $this->breakdown($sample, 'source_class', $n),
            'by_platform' => $this->breakdown($sample, 'source_platform', $n),
        ];
    }

    /**
     * Per-domain citation counts, ranked by citations DESC then domain ASC.
     * `brands_funnelled` = distinct brand entities mentioned in answers
     * that cite the domain. `n` = total citation slots.
     *
     * @return array<string, mixed>
     */
    public function aiDa(Sample $sample, int $limit = 20): array
    {
        $n = $sample->citations()->count();

        $rows = $sample->citations()
            ->selectRaw("COALESCE(domain, 'unknown') as domain, COUNT(*) as cnt")
            ->groupByRaw("COALESCE(domain, 'unknown')")
            ->orderByDesc('cnt')
            ->orderBy('domain')
            ->limit($limit)
            ->get();

        $domains = [];
        foreach ($rows as $row) {
            $citations = (int) $row->cnt;
            $domains[] = [
                'domain' => (string) $row->domain,
                'citations' => $citations,
                'share' => $n ? (float) ($citations / $n) : 0.0,
                'brands_funnelled' => $this->brandsFunnelled($sample, (string) $row->domain),
            ];
        }

        return [
            'metric' => 'ai_da',
            'assistant' => $sample->assistant,
            'base' => MetricsService::BASE_ALL_RUNS,
            'n' => $n,
            'domains' => $domains,
        ];
    }

    /**
     * The cited-sources board (P5 — a GEOVis extension over the ported
     * `ai_da`, for the dashboard sources board and the `/sources`
     * endpoint): one row per cited domain with its citation count,
     * answer count, share, dominant type (most frequent
     * `source_platform` among the domain's citations) and dominant
     * `source_class`, plus `brands_funnelled` (same definition as AI DA).
     *
     * @return array<string, mixed>
     */
    public function domainBoard(Sample $sample, int $limit = 20): array
    {
        $n = $sample->citations()->count();

        $rows = $sample->citations()
            ->selectRaw("COALESCE(domain, 'unknown') as domain, COUNT(*) as cnt, COUNT(DISTINCT probe_run_id) as answers")
            ->groupByRaw("COALESCE(domain, 'unknown')")
            ->orderByDesc('cnt')
            ->orderBy('domain')
            ->limit($limit)
            ->get();

        // Dominant platform/class per domain: the (platform, class) pair
        // with the most citations for that domain; ties break by
        // platform then class so the board is deterministic.
        $types = $sample->citations()
            ->selectRaw("COALESCE(domain, 'unknown') as domain, COALESCE(source_platform, 'unknown') as platform, COALESCE(source_class, 'unknown') as class, COUNT(*) as cnt")
            ->groupByRaw("COALESCE(domain, 'unknown'), COALESCE(source_platform, 'unknown'), COALESCE(source_class, 'unknown')")
            ->orderByDesc('cnt')
            ->orderBy('platform')
            ->orderBy('class')
            ->get()
            ->groupBy('domain')
            ->map(static fn ($group): array => [
                'type' => (string) $group->first()->platform,
                'source_class' => (string) $group->first()->class,
            ])
            ->all();

        $domains = [];
        foreach ($rows as $row) {
            $domain = (string) $row->domain;
            $citations = (int) $row->cnt;
            $domains[] = [
                'domain' => $domain,
                'citations' => $citations,
                'answers' => (int) $row->answers,
                'share' => $n ? (float) ($citations / $n) : 0.0,
                'type' => $types[$domain]['type'] ?? 'unknown',
                'source_class' => $types[$domain]['source_class'] ?? 'unknown',
                'brands_funnelled' => $this->brandsFunnelled($sample, $domain),
            ];
        }

        return [
            'metric' => 'domain_board',
            'assistant' => $sample->assistant,
            'base' => MetricsService::BASE_ALL_RUNS,
            'n' => $n,
            'domains' => $domains,
        ];
    }

    /**
     * @return array<string, array{count: int, share: float}>
     */
    private function breakdown(Sample $sample, string $column, int $n): array
    {
        $rows = $sample->citations()
            ->selectRaw("COALESCE({$column}, 'unknown') as k, COUNT(*) as cnt")
            ->groupByRaw("COALESCE({$column}, 'unknown')")
            ->orderByDesc('cnt')
            ->orderBy('k')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $count = (int) $row->cnt;
            $out[(string) $row->k] = [
                'count' => $count,
                'share' => $n ? (float) ($count / $n) : 0.0,
            ];
        }

        return $out;
    }

    /**
     * Distinct brand entities mentioned in the sample's answers that cite
     * the given domain. Entity types `brand`/`competitor` (or NULL) count;
     * a domain of `'unknown'` matches NULL domains and the literal string,
     * mirroring the prototype's `COALESCE(c2.domain, 'unknown') = ?`.
     */
    private function brandsFunnelled(Sample $sample, string $domain): int
    {
        $citingRunIds = $sample->citations()
            ->where(function (Builder $query) use ($domain): void {
                if ($domain === 'unknown') {
                    $query->whereNull('domain')->orWhere('domain', 'unknown');
                } else {
                    $query->where('domain', $domain);
                }
            })
            ->distinct()
            ->pluck('probe_run_id')
            ->all();

        if ($citingRunIds === []) {
            return 0;
        }

        $count = Mention::query()
            ->whereIn('probe_run_id', $citingRunIds)
            ->where(function (Builder $query): void {
                $query->whereIn('entity_type', ['brand', 'competitor'])
                    ->orWhereNull('entity_type');
            })
            ->selectRaw('COUNT(DISTINCT LOWER(entity)) as cnt')
            ->value('cnt');

        return (int) $count;
    }
}
