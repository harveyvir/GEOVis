<?php

namespace App\Services\GeoVis\Competitors;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\CompetitorDetection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The GEOly-style suggestion mechanism: brands named in the project's
 * own monitored answers surface as `suggested` competitors, ranked by
 * rolling 30-day mentions, awaiting the user's acceptance.
 *
 * **The `mentions_30d` rule (one rule for every status):** the number
 * of `CompetitorDetection` rows for the normalized name in the brand's
 * runs from the last 30 days. Detection rows are the answer-derived
 * brand-entity layer — the same population GEOly ranks by — so a
 * suggested entity and a tracked competitor are counted the same way
 * and their counts are comparable. Mention rows are deliberately NOT
 * used: they only exist for tracked competitors (the extractor matches
 * the tracked set), so mixing the two populations would make the
 * ranking apples-to-oranges. Consequence: `mentions_30d` only counts
 * runs that have been through detection.
 *
 * **What a refresh does:**
 * - counts detection occurrences per normalized name in the window
 *   (spelling variants of one name collapse; the most frequent
 *   spelling in the window is the display name for a new row);
 * - the top N names (default 20, ties broken by name) WITHOUT an
 *   existing row become `Competitor` rows with `status=suggested`,
 *   `source=auto`;
 * - every existing row's `mentions_30d` is refreshed to its current
 *   window count (0 when undetected in the window) — its status is
 *   never touched: a re-detected `tracked` brand is not duplicated,
 *   and a re-detected `removed` brand stays `removed` until the user
 *   re-tracks it;
 * - a suggested row that falls out of the top N keeps its row (with a
 *   refreshed count): once proposed, a suggestion stays until the user
 *   acts on it — the cap governs creation, not retention.
 *
 * **The gate this service enforces:** a refresh NEVER creates a
 * `tracked` row. The tracked set only grows through an explicit user
 * accept or manual add (see CompetitorRegistry).
 */
final class CompetitorSuggestionService
{
    public const WINDOW_DAYS = 30;

    public const TOP_N = 20;

    /**
     * Refresh the suggestion set for one brand.
     *
     * @return array{brand: string, window_days: int, top_n: int, detected_names: int, created: list<string>, refreshed: int}
     */
    public function refresh(Brand $brand, int $days = self::WINDOW_DAYS, int $limit = self::TOP_N): array
    {
        $days = max(1, $days);
        $limit = max(1, $limit);
        $since = now()->subDays($days);

        $ranked = $this->rankedDetections($brand, $since);
        $competitors = $brand->competitors()->get();

        // Normalized term (name + aliases) -> the row it belongs to, so
        // a detected spelling of a known entity refreshes that entity
        // instead of minting a second row.
        $byTerm = [];
        foreach ($competitors as $competitor) {
            foreach ($competitor->matchTerms() as $term) {
                $byTerm[CompetitorNames::normalize($term)] = $competitor;
            }
        }

        $created = [];
        $refreshed = 0;
        $seenIds = [];
        foreach ($ranked as $rank => $entry) {
            $existing = $byTerm[$entry['key']] ?? null;
            if ($existing instanceof Competitor) {
                $seenIds[(int) $existing->id] = true;
                if ((int) $existing->mentions_30d !== $entry['count']) {
                    $existing->update(['mentions_30d' => $entry['count']]);
                    $refreshed++;
                }

                continue;
            }

            // New proposals come from the top N only.
            if ($rank >= $limit) {
                continue;
            }

            try {
                $competitor = Competitor::query()->create([
                    'name' => $entry['display'],
                    'aliases' => [],
                    'domains' => [],
                    'is_active' => true,
                    'source' => 'auto',
                    'status' => 'suggested',
                    'mentions_30d' => $entry['count'],
                    'brand_id' => (int) $brand->id,
                ]);
            } catch (QueryException $exception) {
                // A same-name row under another brand (the per-brand
                // unique pair should prevent this, but a concurrent
                // refresh could still collide): skip, don't fail the
                // whole refresh.
                Log::warning('geovis_suggestion_create_skipped', [
                    'brand_id' => (int) $brand->id,
                    'name' => $entry['display'],
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            $seenIds[(int) $competitor->id] = true;
            $byTerm[$entry['key']] = $competitor;
            $created[] = $entry['display'];
        }

        // Rows with no detections in the window roll back to 0 — the
        // count is a rolling window, not a lifetime total.
        foreach ($competitors as $competitor) {
            if (isset($seenIds[(int) $competitor->id])) {
                continue;
            }
            if ((int) $competitor->mentions_30d !== 0) {
                $competitor->update(['mentions_30d' => 0]);
                $refreshed++;
            }
        }

        return [
            'brand' => $brand->name,
            'window_days' => $days,
            'top_n' => $limit,
            'detected_names' => count($ranked),
            'created' => $created,
            'refreshed' => $refreshed,
        ];
    }

    /**
     * Refresh every brand's suggestion set (the scheduled path).
     *
     * @return list<array{brand: string, window_days: int, top_n: int, detected_names: int, created: list<string>, refreshed: int}>
     */
    public function refreshAll(int $days = self::WINDOW_DAYS, int $limit = self::TOP_N): array
    {
        $results = [];
        foreach (Brand::query()->orderBy('id')->get() as $brand) {
            $results[] = $this->refresh($brand, $days, $limit);
        }

        return $results;
    }

    /**
     * Detection occurrences for the brand's runs since `$since`,
     * grouped by normalized name and ranked by count DESC, name ASC.
     * `display` is the most frequent spelling in the window (ties keep
     * the first spelling seen).
     *
     * @return list<array{key: string, display: string, count: int}>
     */
    private function rankedDetections(Brand $brand, \DateTimeInterface $since): array
    {
        $rows = CompetitorDetection::query()
            ->join('probe_runs', 'probe_runs.id', '=', 'competitor_detections.probe_run_id')
            ->join('prompts', 'prompts.id', '=', 'probe_runs.prompt_id')
            ->where('prompts.brand_id', (int) $brand->id)
            ->where('competitor_detections.created_at', '>=', $since)
            ->orderBy('competitor_detections.id')
            ->select('competitor_detections.name')
            ->get();

        $grouped = [];
        foreach ($rows as $row) {
            $name = trim((string) $row->name);
            $key = CompetitorNames::normalize($name);
            if ($key === '') {
                continue;
            }
            if (! isset($grouped[$key])) {
                $grouped[$key] = ['key' => $key, 'display' => $name, 'count' => 0, 'spellings' => []];
            }
            $grouped[$key]['count']++;
            $grouped[$key]['spellings'][$name] = ($grouped[$key]['spellings'][$name] ?? 0) + 1;
        }

        foreach ($grouped as &$entry) {
            // Most frequent spelling wins the display name.
            arsort($entry['spellings']);
            $entry['display'] = (string) array_key_first($entry['spellings']);
            unset($entry['spellings']);
        }
        unset($entry);

        $ranked = array_values($grouped);
        usort($ranked, static function (array $a, array $b): int {
            $byCount = $b['count'] <=> $a['count'];

            return $byCount !== 0 ? $byCount : $a['key'] <=> $b['key'];
        });

        return $ranked;
    }
}
