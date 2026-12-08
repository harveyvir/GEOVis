<?php

namespace App\Services\GeoVis\Analysis;

/**
 * Query fanout, ported from `code/geoflow/metrics.py`: aggregates Doubao's
 * "搜索 N 个关键词，参考 M 篇资料" fanout block.
 *
 * The prototype reads fanout from `answers.raw_capture_json`
 * (`{"fanout": {"keywords": [...], "keyword_count": N, "ref_count": M}}`).
 * In Laravel the answer is folded into the run and the fanout block lives
 * in the run's `analysis_json['fanout']` (implementation plan §6 Phase 1
 * decision). The skip rule is the prototype's: a run counts only if it has
 * keywords or a keyword count; `keyword_count` wins over `len(keywords)`
 * when both are present; `ref_count` is averaged only over runs that
 * carry one.
 *
 * Runs are read in id (insertion) order so `top_keywords` tie-breaking
 * matches the prototype's `Counter.most_common` (first-encounter order).
 */
final class FanoutMetrics
{
    /**
     * @return array<string, mixed>
     */
    public function queryFanout(Sample $sample): array
    {
        $runs = $sample->answeredRuns()->orderBy('id')->get(['id', 'analysis_json']);

        $keywordCounts = [];
        $refCounts = [];
        /** @var array<string, array{count: int, first: int}> */
        $keywords = [];
        $order = 0;

        foreach ($runs as $run) {
            $analysis = $run->analysis_json ?? [];
            $fanout = is_array($analysis) ? ($analysis['fanout'] ?? null) : null;
            if (! is_array($fanout)) {
                continue;
            }

            $kws = $fanout['keywords'] ?? [];
            if (! is_array($kws)) {
                $kws = [];
            }
            $keywordCount = $fanout['keyword_count'] ?? null;

            if ($kws === [] && $keywordCount === null) {
                continue;
            }

            $keywordCounts[] = $keywordCount !== null ? (int) $keywordCount : count($kws);

            if (($fanout['ref_count'] ?? null) !== null) {
                $refCounts[] = (int) $fanout['ref_count'];
            }

            foreach ($kws as $keyword) {
                $keyword = (string) $keyword;
                if (! isset($keywords[$keyword])) {
                    $keywords[$keyword] = ['count' => 0, 'first' => $order++];
                }
                $keywords[$keyword]['count']++;
            }
        }

        $ranked = [];
        foreach ($keywords as $keyword => $data) {
            $ranked[] = ['keyword' => $keyword, 'count' => $data['count'], 'first' => $data['first']];
        }
        usort($ranked, static fn (array $a, array $b): int => [$b['count'], $a['first']] <=> [$a['count'], $b['first']]);

        $topKeywords = [];
        foreach (array_slice($ranked, 0, 15) as $row) {
            $topKeywords[] = ['keyword' => $row['keyword'], 'count' => $row['count']];
        }

        $n = count($keywordCounts);

        return [
            'metric' => 'query_fanout',
            'assistant' => $sample->assistant,
            'base' => MetricsService::BASE_ALL_RUNS,
            'n' => $n,
            'runs_total' => count($runs),
            'mean_keywords' => MetricsMath::mean($keywordCounts),
            'mean_refs' => MetricsMath::mean($refCounts),
            'top_keywords' => $topKeywords,
        ];
    }
}
