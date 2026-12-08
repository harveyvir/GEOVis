<?php

namespace App\Services\Import;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Prompt;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Exports GEOVis data into the vendored collectors' input formats:
 *
 * - Prompt bank JSONL for `doubao_phase1_collect.py` (`validate-prompts`
 *   rules: each line needs a non-empty immutable `id` and `text`, ids
 *   unique; `intent`/`purpose` optional).
 * - Entity registry JSON for `doubao_extract.py` (`load_entities`
 *   rules: `{"entities": [{"brand_id", "canonical_name", "aliases"}]}`,
 *   aliases non-empty, no alias shared across entities after casefold).
 *
 * Prompt ids are the Prompt rows' UUIDs (immutable). Entity ids are
 * `brand:{id}` for the own brand and `competitor:{id}` for tracked
 * competitors — opaque to the extractor except for the `candidate:`
 * prefix, which this export never produces.
 */
class CollectorExporter
{
    public function __construct(private readonly PromptBankService $promptBank) {}

    /**
     * @return array{version: string, count: int, path: string}
     */
    public function exportPromptBank(Brand $brand, string $path, ?string $version = null): array
    {
        $version ??= $this->promptBank->activeVersion($brand) ?? $this->promptBank->latestVersion($brand);
        if ($version === null) {
            throw new InvalidArgumentException(sprintf('Brand "%s" has no prompt bank to export.', $brand->name));
        }

        $prompts = $brand->prompts()
            ->where('bank_version', $version)
            ->orderBy('id')
            ->get();

        if ($prompts->isEmpty()) {
            throw new InvalidArgumentException(sprintf(
                'Bank version "%s" has no prompts for brand "%s".',
                $version,
                $brand->name,
            ));
        }

        $lines = $prompts->map(static fn (Prompt $prompt): string => json_encode([
            'id' => $prompt->uuid,
            'text' => $prompt->canonical_text,
            'intent' => $prompt->intent_class,
            // The Prompt model has no purpose field: branded prompts are
            // labeled branded, everything else is an unbranded discovery
            // prompt (the collector's own vocabulary).
            'purpose' => $prompt->is_branded ? 'branded' : 'discovery',
        ], JSON_UNESCAPED_UNICODE))->all();

        $this->writeFile($path, implode("\n", $lines)."\n");

        return ['version' => $version, 'count' => count($lines), 'path' => $path];
    }

    /**
     * @return array{count: int, path: string}
     */
    public function exportEntities(Brand $brand, string $path): array
    {
        $entities = [];
        $entities[] = $this->entityRow("brand:{$brand->id}", $brand->name, $this->terms($brand->name, $brand->aliases));

        $competitors = $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($competitors as $competitor) {
            $entities[] = $this->entityRow(
                "competitor:{$competitor->id}",
                $competitor->name,
                $competitor->matchTerms(),
            );
        }

        $this->assertNoAliasCollisions($entities);

        $this->writeFile($path, json_encode(['entities' => $entities], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n");

        return ['count' => count($entities), 'path' => $path];
    }

    /**
     * @param  list<string>  $aliases
     * @return array{brand_id: string, canonical_name: string, aliases: list<string>}
     */
    private function entityRow(string $brandId, string $canonicalName, array $aliases): array
    {
        return [
            'brand_id' => $brandId,
            'canonical_name' => $canonicalName,
            'aliases' => $aliases,
        ];
    }

    /**
     * Brand name plus aliases, trimmed and de-duplicated. Handles both
     * plain-string aliases and `['alias' => ...]` records (the shape
     * Competitor::matchTerms() also accepts).
     *
     * @return list<string>
     */
    private function terms(string $name, mixed $aliases): array
    {
        $terms = collect([$name])
            ->merge(collect(is_array($aliases) ? $aliases : [])->map(
                static fn (mixed $term): string => is_array($term) ? (string) ($term['alias'] ?? '') : (string) $term
            ))
            ->map(static fn (string $term): string => trim($term))
            ->filter(static fn (string $term): bool => $term !== '')
            ->unique()
            ->values();

        return $terms->all();
    }

    /**
     * The extractor rejects an entity file whose aliases collide across
     * entities (casefolded) — fail here with a clear message instead of
     * producing a file the extractor will refuse.
     *
     * @param  array<int, array{brand_id: string, canonical_name: string, aliases: list<string>}>  $entities
     */
    private function assertNoAliasCollisions(array $entities): void
    {
        $seen = [];
        foreach ($entities as $entity) {
            foreach ($entity['aliases'] as $alias) {
                $folded = mb_strtolower($alias);
                if (isset($seen[$folded]) && $seen[$folded] !== $entity['brand_id']) {
                    throw new InvalidArgumentException(sprintf(
                        'Alias "%s" belongs to both "%s" and "%s". Remove it from one entity before exporting.',
                        $alias,
                        $seen[$folded],
                        $entity['brand_id'],
                    ));
                }
                $seen[$folded] = $entity['brand_id'];
            }
        }
    }

    private function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        File::put($path, $contents);
    }
}
