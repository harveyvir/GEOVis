<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use Illuminate\Support\Facades\DB;

/**
 * Per-prompt overview for the `/prompts` endpoint — a port of GEOFlow's
 * `PromptStatsService` (itself a port of the prototype's `api_prompts()`,
 * `code/geoflow/api.py`): for every prompt-bank row of one brand, the run
 * counts, brand-mention counts, and owned-citation counts per assistant.
 *
 * Counting rules (same as the prototype):
 * - `runs`: ALL runs of the prompt, any status (the prototype counts
 *   `probe_runs` without a status filter).
 * - `brand_mentions` / `owned_citations`: DISTINCT answered runs — a run
 *   counts once no matter how many times it mentions the brand or cites
 *   owned sources — over completed runs only.
 * - Mentions match the brand case-insensitively on the entity name.
 * - Owned citations are sources with `source_class = 'owned'`.
 *
 * Every per-assistant dict carries all three assistants with 0 defaults,
 * so the dashboard can render the columns without null checks.
 *
 * GEOVis deltas from the GEOFlow original: the prompt set is scoped to
 * one Brand (GEOFlow's is global — single-brand v0.1 had no brand
 * parameter), and each row carries the GEOVis prompt fields (`topic`,
 * `country`, `is_branded`).
 */
final class PromptStatsService
{
    /**
     * @return array{prompts: list<array<string, mixed>>, brand: string}
     */
    public function prompts(Brand $brand): array
    {
        $prompts = $brand->prompts()->with('topic')->orderBy('id')->get();
        $promptIds = $prompts->pluck('id')->all();

        $runs = $this->runCounts($promptIds);
        $mentions = $this->brandMentionCounts($promptIds, $brand->name);
        $citations = $this->ownedCitationCounts($promptIds);

        $out = [];
        foreach ($prompts as $prompt) {
            $id = (int) $prompt->id;
            $out[] = [
                'id' => $prompt->uuid,
                'canonical_text' => $prompt->canonical_text,
                'intent_class' => $prompt->intent_class,
                'tier' => $prompt->tier,
                'language' => $prompt->language,
                'bank_version' => $prompt->bank_version,
                'topic' => $prompt->topic?->name,
                'country' => $prompt->country,
                'is_branded' => (bool) $prompt->is_branded,
                'runs' => $this->perAssistant($runs[$id] ?? []),
                'brand_mentions' => $this->perAssistant($mentions[$id] ?? []),
                'owned_citations' => $this->perAssistant($citations[$id] ?? []),
            ];
        }

        return ['prompts' => $out, 'brand' => $brand->name];
    }

    /**
     * @param  list<int>  $promptIds
     * @return array<int, array<string, int>> prompt id => assistant => count
     */
    private function runCounts(array $promptIds): array
    {
        if ($promptIds === []) {
            return [];
        }

        return ProbeRun::query()
            ->whereIn('prompt_id', $promptIds)
            ->whereNotNull('assistant')
            ->select('prompt_id', 'assistant', DB::raw('COUNT(*) as cnt'))
            ->groupBy('prompt_id', 'assistant')
            ->get()
            ->groupBy('prompt_id')
            ->map(static fn ($rows): array => $rows->mapWithKeys(
                static fn ($row): array => [(string) $row->assistant => (int) $row->cnt],
            )->all())
            ->all();
    }

    /**
     * @param  list<int>  $promptIds
     * @return array<int, array<string, int>> prompt id => assistant => distinct runs
     */
    private function brandMentionCounts(array $promptIds, string $brand): array
    {
        if ($promptIds === []) {
            return [];
        }

        return Mention::query()
            ->join('probe_runs', 'probe_runs.id', '=', 'mentions.probe_run_id')
            ->whereIn('probe_runs.prompt_id', $promptIds)
            ->where('probe_runs.status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('probe_runs.assistant')
            ->whereRaw('LOWER(mentions.entity) = ?', [mb_strtolower($brand)])
            ->select(
                'probe_runs.prompt_id',
                'probe_runs.assistant',
                DB::raw('COUNT(DISTINCT mentions.probe_run_id) as cnt'),
            )
            ->groupBy('probe_runs.prompt_id', 'probe_runs.assistant')
            ->get()
            ->groupBy('prompt_id')
            ->map(static fn ($rows): array => $rows->mapWithKeys(
                static fn ($row): array => [(string) $row->assistant => (int) $row->cnt],
            )->all())
            ->all();
    }

    /**
     * @param  list<int>  $promptIds
     * @return array<int, array<string, int>> prompt id => assistant => distinct runs
     */
    private function ownedCitationCounts(array $promptIds): array
    {
        if ($promptIds === []) {
            return [];
        }

        return Citation::query()
            ->join('probe_runs', 'probe_runs.id', '=', 'citations.probe_run_id')
            ->whereIn('probe_runs.prompt_id', $promptIds)
            ->where('probe_runs.status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('probe_runs.assistant')
            ->where('citations.source_class', 'owned')
            ->select(
                'probe_runs.prompt_id',
                'probe_runs.assistant',
                DB::raw('COUNT(DISTINCT citations.probe_run_id) as cnt'),
            )
            ->groupBy('probe_runs.prompt_id', 'probe_runs.assistant')
            ->get()
            ->groupBy('prompt_id')
            ->map(static fn ($rows): array => $rows->mapWithKeys(
                static fn ($row): array => [(string) $row->assistant => (int) $row->cnt],
            )->all())
            ->all();
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private function perAssistant(array $counts): array
    {
        $out = [];
        foreach (ProbeRun::ASSISTANTS as $assistant) {
            $out[$assistant] = (int) ($counts[$assistant] ?? 0);
        }

        return $out;
    }
}
