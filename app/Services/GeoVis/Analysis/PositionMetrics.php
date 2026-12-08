<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\ProbeRun;

/**
 * First-mention position, ported from `code/geoflow/metrics.py`:
 * mean + median character offset of the first brand mention per answer.
 *
 * `n` = answers containing at least one brand mention. `mean_normalized`
 * is the position as a fraction of answer length (0 = very first
 * character), comparable across answers of different lengths. Answer
 * length is a CHARACTER count (`mb_strlen`), matching SQLite `LENGTH()`.
 */
final class PositionMetrics
{
    /**
     * @return array<string, mixed>
     */
    public function firstMentionPosition(Sample $sample, string $brand): array
    {
        // First (minimum) mention position per answered run.
        $firstPositions = $sample->mentions()
            ->whereRaw('LOWER(entity) = ?', [mb_strtolower($brand)])
            ->whereNotNull('position')
            ->selectRaw('probe_run_id, MIN(position) as first_pos')
            ->groupBy('probe_run_id')
            ->pluck('first_pos', 'probe_run_id');

        $lengths = ProbeRun::query()
            ->whereIn('id', $firstPositions->keys()->all())
            ->pluck('answer_text', 'id');

        $positions = [];
        $normalized = [];
        foreach ($firstPositions as $runId => $firstPos) {
            $firstPos = (int) $firstPos;
            $positions[] = $firstPos;
            $length = mb_strlen((string) ($lengths[$runId] ?? ''));
            if ($length > 0) {
                $normalized[] = $firstPos / $length;
            }
        }

        return [
            'metric' => 'first_mention_position',
            'assistant' => $sample->assistant,
            'brand' => $brand,
            'base' => MetricsService::BASE_ALL_RUNS,
            'mean' => MetricsMath::mean($positions),
            'median' => MetricsMath::median($positions),
            'min' => $positions === [] ? null : min($positions),
            'max' => $positions === [] ? null : max($positions),
            'mean_normalized' => MetricsMath::mean($normalized),
            'n' => count($positions),
        ];
    }
}
