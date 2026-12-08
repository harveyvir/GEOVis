<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Competitor;
use App\Models\Mention;
use App\Models\ProbeRun;
use Illuminate\Support\Str;

/**
 * Mention extraction for AI visibility answers.
 *
 * Ports the prototype's mention semantics (`code/geoflow/adapters/gpt.py`):
 * case-insensitive first-occurrence substring match of brand + competitor
 * terms against the answer text. `entity_type` is `'brand' | 'competitor'`,
 * `position` is the character offset of the first occurrence, sentiment is
 * `'neutral'` for v0.1 and `linked` is false for v0.1.
 *
 * Brand terms come from the `Brand` name and aliases resolved via the run's prompt
 * (`prompt_id -> brand_id`), falling back to the site-config brand aliases.
 * Competitor terms come from `Competitor->matchTerms()` for active
 * tracked competitors belonging to that brand. Aliases of the target
 * are stored under its canonical name. Extraction is re-runnable: rows are upserted by
 * `(probe_run_id, entity, position)`.
 */
final class MentionExtractor
{
    /**
     * Extract mentions from one run's answer text and persist them.
     *
     * @return int The number of mention rows upserted in this pass.
     */
    public function extractForRun(ProbeRun $run): int
    {
        $answerText = (string) $run->answer_text;
        if (trim($answerText) === '') {
            return 0;
        }

        $written = 0;
        $seen = [];

        foreach ($this->candidates($run) as [$term, $entityType, $competitorId, $canonicalName]) {
            $key = mb_strtolower(trim($term));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($this->upsertTerm($run, $answerText, $term, $entityType, $competitorId, $canonicalName)) {
                $written++;
            }
        }

        return $written;
    }

    /**
     * Brand terms first, then competitor terms; the first occurrence of a
     * term (case-insensitive) wins, mirroring the prototype's dedup.
     *
     * @return list<array{0: string, 1: string, 2: int|null, 3: string}>
     */
    private function candidates(ProbeRun $run): array
    {
        $candidates = [];
        $brand = $run->prompt?->brand;
        $brandTerms = $this->brandTerms($run);
        if ($brand !== null) {
            // Aliases count as the canonical brand, once at its earliest position.
            $matches = array_filter($brandTerms, fn ($term) => mb_stripos((string) $run->answer_text, $term) !== false);
            usort($matches, fn ($a, $b) => mb_stripos((string) $run->answer_text, $a) <=> mb_stripos((string) $run->answer_text, $b));
            $brandTerms = array_slice($matches, 0, 1);
        }
        foreach ($brandTerms as $term) {
            $candidates[] = [$term, 'brand', null, $brand?->name ?? $term];
        }

        foreach (Competitor::query()->where('is_active', true)->where('status', 'tracked')
            ->when($brand !== null, fn ($query) => $query->where('brand_id', $brand->id))
            ->select('id', 'name', 'aliases')->lazyById(200) as $competitor) {
            foreach ($competitor->matchTerms() as $term) {
                $candidates[] = [$term, 'competitor', (int) $competitor->id, $term];
            }
        }

        return $candidates;
    }

    /**
     * @return list<string>
     */
    private function brandTerms(ProbeRun $run): array
    {
        $brand = $run->prompt?->brand;
        if ($brand !== null && trim((string) $brand->name) !== '') {
            return collect([$brand->name])->merge(collect($brand->aliases ?? [])->map(
                fn ($alias) => is_array($alias) ? (string) ($alias['alias'] ?? '') : (string) $alias
            ))->map(fn ($term) => trim($term))->filter()->unique()->values()->all();
        }

        return $this->siteBrandAliases();
    }

    /**
     * Site-config brand fallback, mirroring the frozen analytics service's
     * `brandAliases()`.
     *
     * @return list<string>
     */
    private function siteBrandAliases(): array
    {
        $siteAliases = collect([
            config('geovis.site_name'),
            config('geovis.site_full_name'),
            'GEOVis',
        ])
            ->map(fn (mixed $alias): string => trim((string) $alias))
            ->filter(fn (string $alias): bool => $alias !== '' && mb_strlen($alias) >= 2);

        $appName = trim((string) config('app.name'));
        if ($appName !== '' && (Str::lower($appName) !== 'laravel' || $siteAliases->contains(fn (string $alias): bool => Str::lower($alias) === 'laravel'))) {
            $siteAliases->push($appName);
        }

        return $siteAliases
            ->unique(fn (string $alias): string => Str::lower($alias))
            ->values()
            ->all();
    }

    private function upsertTerm(ProbeRun $run, string $answerText, string $term, string $entityType, ?int $competitorId, string $canonicalName): bool
    {
        $term = trim($term);
        if ($term === '') {
            return false;
        }

        // mb_stripos returns a character offset, matching the prototype's
        // Python str.find() (byte offsets would be wrong for CJK text).
        $position = mb_stripos($answerText, $term);
        if ($position === false) {
            return false;
        }

        Mention::query()->updateOrCreate(
            [
                'probe_run_id' => (int) $run->id,
                'entity' => $canonicalName,
                'position' => $position,
            ],
            [
                'entity_type' => $entityType,
                'linked' => false,
                'sentiment' => 'neutral',
                'competitor_id' => $competitorId,
            ],
        );

        return true;
    }
}
