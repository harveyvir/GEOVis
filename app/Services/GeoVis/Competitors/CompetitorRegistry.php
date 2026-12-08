<?php

namespace App\Services\GeoVis\Competitors;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\ProbeRun;
use App\Services\GeoVis\Analysis\MentionExtractor;
use Illuminate\Database\Eloquent\Collection;
use InvalidArgumentException;

/**
 * The user-facing competitor registry: the ONLY path by which a brand
 * enters the tracked set (GEOly's boundary — the system proposes, the
 * user decides). Three operations, all explicit:
 *
 * - `accept()` — a `suggested` (or `removed`) row becomes `tracked`, on
 *   the SAME row: its history and spellings come along (GEOly's
 *   re-track semantics). Accepting an already-tracked row is a no-op.
 * - `remove()` — a `tracked` or `suggested` row becomes `removed`. The
 *   row stays in the library and can be re-tracked with `accept()`;
 *   the suggestion service never resurrects it on its own.
 * - `add()` — manual add (name + domains + aliases). A name matching
 *   an existing suggested/removed row RE-TRACKS it instead of minting
 *   a duplicate (domains/aliases merged in); a name matching a tracked
 *   row merges the new terms into it; otherwise a new `tracked` row is
 *   created with `source=manual`.
 *
 * Alias no-steal rule (GEOly's): a spelling already attached to another
 * entity — as its name or one of its aliases — is refused, not moved
 * (`CompetitorAliasConflictException`).
 */
final class CompetitorRegistry
{
    /**
     * @return array{competitor: Competitor, re_tracked: bool}
     */
    public function accept(Brand $brand, Competitor $competitor): array
    {
        $this->assertBelongsToBrand($brand, $competitor);

        $reTracked = $competitor->status !== 'tracked';
        if ($reTracked) {
            $competitor->update(['status' => 'tracked']);
        }
        $this->matchSavedAnswers($brand);

        return ['competitor' => $competitor->fresh() ?? $competitor, 're_tracked' => $reTracked];
    }

    public function remove(Brand $brand, Competitor $competitor): Competitor
    {
        $this->assertBelongsToBrand($brand, $competitor);

        if ($competitor->status !== 'removed') {
            $competitor->update(['status' => 'removed']);
        }

        return $competitor->fresh() ?? $competitor;
    }

    /**
     * @param  list<string>  $domains
     * @param  list<string>  $aliases
     * @return array{competitor: Competitor, re_tracked: bool, created: bool}
     *
     * @throws CompetitorAliasConflictException
     */
    public function add(Brand $brand, string $name, array $domains = [], array $aliases = []): array
    {
        $name = trim($name);
        if ($name === '') {
            throw new InvalidArgumentException('Competitor name must not be empty.');
        }

        $normalized = CompetitorNames::normalize($name);
        $competitors = $brand->competitors()->get();

        // An exact name match (normalized) re-tracks / merges — never
        // mints a second row for the same brand.
        foreach ($competitors as $existing) {
            if (CompetitorNames::normalize((string) $existing->name) === $normalized) {
                $this->assertNoSteal($competitors, (int) $existing->id, $aliases);
                $wasTracked = $existing->status === 'tracked';
                $existing->update([
                    'status' => 'tracked',
                    'domains' => $this->mergeDomains($existing->domains, $domains),
                    'aliases' => $this->mergeTerms($existing->aliases, $aliases),
                ]);
                $this->matchSavedAnswers($brand);

                return [
                    'competitor' => $existing->fresh() ?? $existing,
                    're_tracked' => ! $wasTracked,
                    'created' => false,
                ];
            }
        }

        // A name that is another entity's alias is a steal attempt, not
        // a new entity.
        $this->assertNoSteal($competitors, null, array_merge([$name], $aliases));

        $competitor = Competitor::query()->create([
            'name' => $name,
            'aliases' => $this->mergeTerms(null, $aliases),
            'domains' => $this->mergeDomains(null, $domains),
            'is_active' => true,
            'source' => 'manual',
            'status' => 'tracked',
            'mentions_30d' => 0,
            'brand_id' => (int) $brand->id,
        ]);

        $this->matchSavedAnswers($brand);

        return ['competitor' => $competitor, 're_tracked' => false, 'created' => true];
    }

    private function matchSavedAnswers(Brand $brand): void
    {
        $extractor = app(MentionExtractor::class);
        foreach (ProbeRun::query()->whereHas('prompt', fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)->lazyById(200) as $run) {
            $extractor->extractForRun($run);
        }
    }

    /**
     * Every requested spelling must be free: not the name or an alias
     * of any competitor other than `$exceptId` (the row being merged
     * into keeps its own spellings).
     *
     * @param  Collection<int, Competitor>  $competitors
     * @param  list<string>  $terms
     *
     * @throws CompetitorAliasConflictException
     */
    private function assertNoSteal(Collection $competitors, ?int $exceptId, array $terms): void
    {
        $wanted = [];
        foreach ($terms as $term) {
            $key = CompetitorNames::normalize((string) $term);
            if ($key !== '') {
                $wanted[$key] = trim((string) $term);
            }
        }
        if ($wanted === []) {
            return;
        }

        foreach ($competitors as $competitor) {
            if ($exceptId !== null && (int) $competitor->id === $exceptId) {
                continue;
            }
            foreach ($competitor->matchTerms() as $term) {
                $key = CompetitorNames::normalize($term);
                if (isset($wanted[$key])) {
                    throw new CompetitorAliasConflictException($wanted[$key], (string) $competitor->name);
                }
            }
        }
    }

    /**
     * Merge term lists (aliases): trimmed, deduplicated
     * case-insensitively, first spelling wins. Stored as a plain list.
     *
     * @param  list<string>  $incoming
     * @return list<string>
     */
    private function mergeTerms(mixed $existing, array $incoming): array
    {
        $merged = [];
        $seen = [];
        foreach (array_merge($this->termList($existing), $incoming) as $term) {
            $term = trim((string) $term);
            $key = CompetitorNames::normalize($term);
            if ($term === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $merged[] = $term;
        }

        return $merged;
    }

    /**
     * Merge domain lists: lowercased, deduplicated. A `www.` prefix is
     * stripped (citation domains are stored without it).
     *
     * @param  list<string>  $incoming
     * @return list<string>
     */
    private function mergeDomains(mixed $existing, array $incoming): array
    {
        $merged = [];
        foreach (array_merge($this->termList($existing), $incoming) as $domain) {
            $domain = mb_strtolower(trim((string) $domain));
            if (str_starts_with($domain, 'www.')) {
                $domain = substr($domain, 4);
            }
            if ($domain !== '' && ! in_array($domain, $merged, true)) {
                $merged[] = $domain;
            }
        }

        return $merged;
    }

    /**
     * @return list<string>
     */
    private function termList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_map(
            static fn (mixed $term): string => is_array($term) ? (string) ($term['alias'] ?? '') : (string) $term,
            $value,
        );
    }

    private function assertBelongsToBrand(Brand $brand, Competitor $competitor): void
    {
        if ((int) $competitor->brand_id !== (int) $brand->id) {
            throw new InvalidArgumentException(
                "Competitor {$competitor->id} does not belong to brand {$brand->id}."
            );
        }
    }
}
