<?php

namespace App\Services\GeoVis\PromptBank;

use App\Models\Brand;
use App\Models\Prompt;
use App\Models\Topic;
use App\Services\GeoVis\BrandUnderstanding\BrandUnderstandingService;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Stage 4 of the pipeline (dedup / review / versioning) plus the bank
 * operations P5's UI and the `geovis:bank` command call:
 *
 * - `generateBank()`: stages 1–3 via the injected generator, then
 *   canonical-hash dedup, branded classification, entity extraction,
 *   deterministic core-tier selection, and persistence as a new
 *   `bank_version` (v1, v2, … — one version per regeneration).
 * - `addManual()`: one prompt into the active version (or a fresh v1).
 * - `importRows()` / `importFile()`: CSV/JSON batch import into a NEW
 *   version (the reviewed bank is a snapshot — the old version is
 *   never mutated), deduplicated within the import.
 * - `exportBank()`: the bank as a reviewable array (JSON-serializable).
 * - `activate()` / `activeVersion()`: activation semantics — the
 *   active version is stored on the Brand (`active_bank_version`);
 *   probing defaults to it (ProbeCommand prefers it over latest).
 *
 * XLSX import is out of scope for v0.1 (CSV + JSON only).
 */
class PromptBankService
{
    public const MAX_PROMPT_CHARS = 2000;

    public const GENERATED_BANK_SIZE = 18;

    public const TIERS = ['core', 'full'];

    public function __construct(
        private readonly PromptGeneratorInterface $generator,
    ) {}

    /**
     * Generate a fresh bank for the brand (stages 1–4) and persist it
     * as the next version. Does NOT activate it — activation is the
     * caller's decision (onboard --auto-approve, or the review loop).
     *
     * @param  list<string>|null  $languages  Defaults to the brand language first, then `geovis.prompt_bank.languages`.
     * @return array{version: string, total: int, core: int, full: int, duplicates_dropped: int, truncated: int, intents: array<string, int>, branded: int, unbranded: int}
     */
    public function generateBank(Brand $brand, ?array $languages = null): array
    {
        $topics = $brand->topics()->orderBy('id')->get();
        if ($topics->isEmpty()) {
            throw new InvalidArgumentException(sprintf(
                'Brand "%s" has no topics — derive topics before generating a bank.',
                $brand->name,
            ));
        }

        $languages = $languages ?? $this->languagesForBrand($brand);
        $competitors = $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $candidates = $this->generator->generate($brand, $topics, $competitors, $languages);
        $version = $this->nextVersion($brand);

        return $this->persistCandidates($brand, $candidates, $version, self::GENERATED_BANK_SIZE);
    }

    /**
     * Add one prompt manually (GEOly's manual add, ≤ 2,000 chars).
     * Lands in the active version (or a fresh v1 when the brand has no
     * bank yet); duplicates against the active bank are rejected.
     *
     * @param  array{topic_id?: int|null, intent?: string|null, tier?: string|null, language?: string|null, country?: string|null}  $options
     */
    public function addManual(Brand $brand, string $text, array $options = []): Prompt
    {
        $text = trim($text);
        if ($text === '') {
            throw new InvalidArgumentException('Prompt text must not be empty.');
        }
        if (mb_strlen($text) > self::MAX_PROMPT_CHARS) {
            throw new InvalidArgumentException(sprintf(
                'Prompt text exceeds the %d-character limit.',
                self::MAX_PROMPT_CHARS,
            ));
        }

        $version = $this->activeVersion($brand) ?? $this->nextVersion($brand);
        $hash = PromptCanonicalizer::hash($text);

        $duplicate = $brand->prompts()
            ->where('bank_version', $version)
            ->get()
            ->first(fn (Prompt $prompt): bool => PromptCanonicalizer::hash($prompt->canonical_text) === $hash);
        if ($duplicate !== null) {
            throw new InvalidArgumentException(sprintf(
                'Prompt already exists in bank version %s (id %d).',
                $version,
                $duplicate->id,
            ));
        }

        $intent = $options['intent'] ?? null;
        if ($intent !== null && ! in_array($intent, PromptTemplateSet::INTENTS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown intent "%s".', $intent));
        }
        $tier = $options['tier'] ?? 'full';
        if (! in_array($tier, self::TIERS, true)) {
            throw new InvalidArgumentException(sprintf('Unknown tier "%s".', $tier));
        }

        return $this->createPrompt($brand, [
            'text' => $text,
            'topic_id' => $options['topic_id'] ?? null,
            'topic_name' => null,
            'intent' => $intent,
            'language' => $options['language'] ?? 'en',
            'country' => $options['country'] ?? null,
            'tier' => $tier,
        ], $version);
    }

    /**
     * Recompute a prompt's branded flag and entities after its text
     * changes (the editor's update path). Same computation as
     * createPrompt does on insert: brand name + aliases, tracked
     * competitors' match terms.
     */
    public function reclassify(Prompt $prompt, string $text): void
    {
        $brand = $prompt->brand;
        $brandTerms = array_merge([$brand->name], $brand->aliases ?? []);
        $competitorTerms = $brand->competitors()->where('status', 'tracked')->where('is_active', true)->get()
            ->flatMap(fn ($competitor) => $competitor->matchTerms())->values()->all();

        $entities = PromptClassifier::entities($text, $brandTerms, $competitorTerms);

        $prompt->update([
            'entities' => $entities !== [] ? $entities : null,
            'is_branded' => PromptClassifier::isBranded($text, $brandTerms),
        ]);
    }

    /**
     * Import a reviewed bank (the export format, or a plain list of
     * prompt rows) as a NEW version, deduplicated within the import.
     * Invalid rows are skipped and reported, never fatal. Optionally
     * applies `brand_terms` from the file via the terms update, and
     * activates the new version (the review-loop default).
     *
     * @param  array<int|string, mixed>  $data  Decoded JSON, or a list of rows.
     * @param  array{activate?: bool, apply_terms?: bool}  $options
     * @return array{version: string, total: int, core: int, full: int, duplicates_dropped: int, truncated: int, intents: array<string, int>, branded: int, unbranded: int, skipped: list<string>, terms_applied: bool}
     */
    public function importRows(Brand $brand, array $data, array $options = []): array
    {
        $rows = $data['prompts'] ?? $data;
        if (! is_array($rows)) {
            throw new InvalidArgumentException('Import data has no prompt rows.');
        }

        $topicsByName = $brand->topics()->orderBy('id')->get()
            ->mapWithKeys(fn (Topic $topic): array => [mb_strtolower($topic->name) => $topic]);

        $candidates = [];
        $skipped = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                $skipped[] = sprintf('row %d: not an object', $index);

                continue;
            }
            $text = trim((string) ($row['text'] ?? $row['canonical_text'] ?? ''));
            if ($text === '') {
                $skipped[] = sprintf('row %d: empty text', $index);

                continue;
            }
            if (mb_strlen($text) > self::MAX_PROMPT_CHARS) {
                $skipped[] = sprintf('row %d: exceeds %d characters', $index, self::MAX_PROMPT_CHARS);

                continue;
            }

            $topicId = null;
            $topicName = isset($row['topic']) && is_string($row['topic']) ? trim($row['topic']) : null;
            if ($topicName !== null && $topicName !== '') {
                $topic = $topicsByName->get(mb_strtolower($topicName));
                if ($topic === null) {
                    $topic = $brand->topics()->create(['name' => $topicName, 'intent' => 'discovery']);
                    $topicsByName->put(mb_strtolower($topicName), $topic);
                }
                $topicId = $topic->id;
            } elseif (isset($row['topic_id']) && is_numeric($row['topic_id'])) {
                $topicId = (int) $row['topic_id'];
            }

            $intent = isset($row['intent']) && is_string($row['intent']) ? trim($row['intent']) : null;
            if ($intent !== null && ! in_array($intent, PromptTemplateSet::INTENTS, true)) {
                $skipped[] = sprintf('row %d: unknown intent "%s"', $index, $intent);

                continue;
            }

            $tier = isset($row['tier']) && is_string($row['tier']) ? trim($row['tier']) : null;
            if ($tier !== null && ! in_array($tier, self::TIERS, true)) {
                $skipped[] = sprintf('row %d: unknown tier "%s"', $index, $tier);

                continue;
            }

            $candidates[] = [
                'text' => $text,
                'topic_id' => $topicId,
                'topic_name' => $topicName,
                'intent' => $intent,
                'language' => isset($row['language']) && is_string($row['language']) ? trim($row['language']) : 'en',
                'country' => isset($row['country']) && is_string($row['country']) ? trim($row['country']) : null,
                'tier' => $tier,
            ];
        }

        $version = $this->nextVersion($brand);
        $result = $this->persistCandidates($brand, $candidates, $version);
        $result['skipped'] = $skipped;

        $termsApplied = false;
        if (($options['apply_terms'] ?? true) && isset($data['brand_terms']) && is_array($data['brand_terms'])) {
            $terms = array_values(array_filter(array_map(
                static fn (mixed $term): string => trim((string) $term),
                $data['brand_terms'],
            )));
            if ($terms !== []) {
                app(BrandUnderstandingService::class)
                    ->updateTerms($brand, $terms);
                $termsApplied = true;
            }
        }
        $result['terms_applied'] = $termsApplied;

        if ($options['activate'] ?? true) {
            $this->activate($brand, $version);
        }

        return $result;
    }

    /**
     * Import a bank file: JSON (export format or a plain row list) or
     * CSV (header row: text,topic,intent,tier,language[,country]).
     * XLSX is out of scope for v0.1.
     *
     * @param  array{activate?: bool, apply_terms?: bool}  $options
     * @return array{version: string, total: int, core: int, full: int, duplicates_dropped: int, truncated: int, intents: array<string, int>, branded: int, unbranded: int, skipped: list<string>, terms_applied: bool}
     */
    public function importFile(Brand $brand, string $path, array $options = []): array
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException(sprintf('Import file not found: %s', $path));
        }

        $extension = mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === 'json') {
            $decoded = json_decode((string) file_get_contents($path), true);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException(sprintf('Import file is not valid JSON: %s', $path));
            }

            return $this->importRows($brand, $decoded, $options);
        }

        if ($extension === 'csv') {
            return $this->importRows($brand, ['prompts' => $this->readCsv($path)], $options);
        }

        throw new InvalidArgumentException(sprintf(
            'Unsupported import format ".%s" — v0.1 supports JSON and CSV (XLSX is out of scope).',
            $extension,
        ));
    }

    /**
     * Export a bank version as the reviewable structure (what
     * `geovis:bank export` writes and `import` reads back).
     *
     * @return array{brand: string, website: string|null, bank_version: string, active_bank_version: string|null, brand_terms: list<string>, topics: list<array{name: string, intent: string|null}>, prompts: list<array{text: string, topic: string|null, intent: string|null, tier: string, language: string, country: string|null}>}
     */
    public function exportBank(Brand $brand, ?string $version = null): array
    {
        $version ??= $this->activeVersion($brand) ?? $this->latestVersion($brand);
        if ($version === null) {
            throw new InvalidArgumentException(sprintf('Brand "%s" has no prompt bank to export.', $brand->name));
        }

        $prompts = $brand->prompts()
            ->with('topic')
            ->where('bank_version', $version)
            ->orderBy('id')
            ->get();

        return [
            'brand' => $brand->name,
            'website' => $brand->website_url,
            'bank_version' => $version,
            'active_bank_version' => $brand->active_bank_version,
            'brand_terms' => $brand->aliases ?? [],
            'topics' => $brand->topics()->orderBy('id')->get()
                ->map(fn (Topic $topic): array => ['name' => $topic->name, 'intent' => $topic->intent])
                ->values()->all(),
            'prompts' => $prompts->map(fn (Prompt $prompt): array => [
                'text' => $prompt->canonical_text,
                'topic' => $prompt->topic?->name,
                'intent' => $prompt->intent_class,
                'tier' => $prompt->tier,
                'language' => $prompt->language,
                'country' => $prompt->country,
            ])->values()->all(),
        ];
    }

    /**
     * Mark a bank version active: probing defaults to it from now on.
     */
    public function activate(Brand $brand, string $version): Brand
    {
        $exists = $brand->prompts()->where('bank_version', $version)->exists();
        if (! $exists) {
            throw new InvalidArgumentException(sprintf(
                'Bank version "%s" does not exist for brand "%s".',
                $version,
                $brand->name,
            ));
        }

        $brand->active_bank_version = $version;
        $brand->save();

        return $brand;
    }

    public function activeVersion(Brand $brand): ?string
    {
        return $brand->active_bank_version !== null && $brand->active_bank_version !== ''
            ? $brand->active_bank_version
            : null;
    }

    public function latestVersion(Brand $brand): ?string
    {
        $versions = $brand->prompts()->distinct()->orderBy('bank_version')->pluck('bank_version')->all();
        if ($versions === []) {
            return null;
        }

        usort($versions, fn (string $a, string $b): int => $this->versionNumber($b) <=> $this->versionNumber($a));

        return $versions[0];
    }

    public function nextVersion(Brand $brand): string
    {
        $latest = $this->latestVersion($brand);

        return 'v'.($latest === null ? 1 : $this->versionNumber($latest) + 1);
    }

    /**
     * Stage 4: canonical-hash dedup, branded classification, entity
     * extraction, core-tier selection, persistence.
     *
     * @param  list<array{text: string, topic_id?: int|null, topic_name?: string|null, intent?: string|null, language?: string, country?: string|null, tier?: string|null}>  $candidates
     * @return array{version: string, total: int, core: int, full: int, duplicates_dropped: int, truncated: int, intents: array<string, int>, branded: int, unbranded: int}
     */
    private function persistCandidates(Brand $brand, array $candidates, string $version, ?int $generatedSize = null): array
    {
        // Dedup by canonical hash (case/whitespace/punctuation
        // insensitive), first occurrence wins, deterministic order.
        $seen = [];
        $unique = [];
        $duplicates = 0;
        foreach ($candidates as $candidate) {
            $hash = PromptCanonicalizer::hash($candidate['text']);
            if (isset($seen[$hash])) {
                $duplicates++;

                continue;
            }
            $seen[$hash] = true;
            $unique[] = $candidate;
        }

        // Generated banks start small; manual/imported banks keep the larger cap.
        $maxPrompts = max(1, (int) config('geovis.prompt_bank.max_prompts', 400));
        $limit = min($generatedSize ?? $maxPrompts, $maxPrompts);
        $truncated = max(0, count($unique) - $limit);
        $unique = $generatedSize !== null
            ? $this->starterCandidates($unique, $limit)
            : array_slice($unique, 0, $limit);

        $tiered = $this->assignTiers($brand, $unique);

        $intents = [];
        $branded = 0;
        foreach ($tiered as $candidate) {
            $this->createPrompt($brand, $candidate, $version);
            $intent = $candidate['intent'] ?? 'discovery';
            $intents[$intent] = ($intents[$intent] ?? 0) + 1;
            if (($candidate['is_branded'] ?? false) === true) {
                $branded++;
            }
        }

        $core = count(array_filter($tiered, fn (array $c): bool => ($c['tier'] ?? 'full') === 'core'));

        return [
            'version' => $version,
            'total' => count($tiered),
            'core' => $core,
            'full' => count($tiered) - $core,
            'duplicates_dropped' => $duplicates,
            'truncated' => $truncated,
            'intents' => $intents,
            'branded' => $branded,
            'unbranded' => count($tiered) - $branded,
        ];
    }

    /**
     * Spread a small starter bank across languages, question types, and topics.
     * Each bilingual round yields 8 discovery, 4 comparison, 4 use-case,
     * and 2 branded prompts; use the least-represented available topic next.
     */
    private function starterCandidates(array $candidates, int $limit): array
    {
        $pools = [];
        foreach ($candidates as $candidate) {
            $pools[$candidate['language']][$candidate['intent']][$candidate['topic_id'] ?? 0][] = $candidate;
        }
        $schedule = ['discovery', 'comparison', 'use-case', 'discovery', 'comparison', 'use-case', 'discovery', 'discovery', 'branded'];
        $selected = [];
        $topicCounts = [];
        do {
            $before = count($selected);
            foreach ($schedule as $intent) {
                foreach (array_keys($pools) as $language) {
                    $topics = array_keys($pools[$language][$intent] ?? []);
                    usort($topics, fn ($a, $b): int => ($topicCounts[$a] ?? 0) <=> ($topicCounts[$b] ?? 0));
                    foreach ($topics as $topic) {
                        if ($pools[$language][$intent][$topic] === []) {
                            continue;
                        }
                        $selected[] = array_shift($pools[$language][$intent][$topic]);
                        $topicCounts[$topic] = ($topicCounts[$topic] ?? 0) + 1;
                        if (count($selected) >= $limit) {
                            return $selected;
                        }
                        break;
                    }
                }
            }
        } while (count($selected) > $before);

        return $selected;
    }

    /**
     * Classify + tier a deduplicated candidate list. Imported rows keep
     * their explicit tier when present; generated candidates (no tier)
     * get the core tier by deterministic round-robin: topics in id
     * order, one prompt per topic per round, prompts within a topic
     * ordered by intent priority then text — so the core tier covers
     * every topic instead of filling up on the first one.
     *
     * @param  list<array{text: string, topic_id?: int|null, topic_name?: string|null, intent?: string|null, language?: string, country?: string|null, tier?: string|null}>  $candidates
     * @return list<array{text: string, topic_id: int|null, topic_name: string|null, intent: string|null, language: string, country: string|null, tier: string, is_branded: bool, entities: list<string>}>
     */
    private function assignTiers(Brand $brand, array $candidates): array
    {
        $brandTerms = array_merge([$brand->name], $brand->aliases ?? []);
        $competitorTerms = $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->get()
            ->flatMap(fn ($competitor) => $competitor->matchTerms())
            ->values()->all();

        $enriched = [];
        foreach ($candidates as $candidate) {
            $entities = PromptClassifier::entities($candidate['text'], $brandTerms, $competitorTerms);
            $enriched[] = [
                'text' => $candidate['text'],
                'topic_id' => $candidate['topic_id'] ?? null,
                'topic_name' => $candidate['topic_name'] ?? null,
                'intent' => $candidate['intent'] ?? null,
                'language' => $candidate['language'] ?? 'en',
                'country' => $candidate['country'] ?? null,
                'tier' => $candidate['tier'] ?? null,
                'is_branded' => $entities !== [] && PromptClassifier::isBranded($candidate['text'], $brandTerms),
                'entities' => $entities,
            ];
        }

        $coreSize = max(1, (int) config('geovis.prompt_bank.core_size', 50));

        // Explicit tiers (imports) stand; count them against the core budget.
        $coreCount = count(array_filter($enriched, fn (array $c): bool => $c['tier'] === 'core'));
        $unassigned = array_filter($enriched, fn (array $c): bool => $c['tier'] === null);
        if ($unassigned === []) {
            return $enriched;
        }

        // Group unassigned prompts by topic (null-topic last), each
        // group ordered by intent priority then text.
        $byTopic = [];
        foreach ($unassigned as $index => $candidate) {
            $byTopic[$candidate['topic_id'] ?? 0][$index] = $candidate;
        }
        ksort($byTopic);
        foreach ($byTopic as &$group) {
            uasort($group, static function (array $a, array $b): int {
                $branded = $a['is_branded'] <=> $b['is_branded'];
                if ($branded !== 0) {
                    return $branded;
                }
                $priority = PromptTemplateSet::intentPriority((string) ($a['intent'] ?? ''))
                    <=> PromptTemplateSet::intentPriority((string) ($b['intent'] ?? ''));

                return $priority !== 0 ? $priority : strcmp($a['text'], $b['text']);
            });
        }
        unset($group);

        $remaining = $coreSize - $coreCount;
        if ($remaining > 0) {
            // Round-robin: one prompt per topic per round until the
            // core budget is spent. Queues hold enriched-list indexes,
            // so the tier assignment below is exact.
            $queues = [];
            foreach ($byTopic as $group) {
                $queues[] = array_keys($group);
            }

            $coreIndexes = [];
            while ($remaining > 0) {
                $progress = false;
                foreach ($queues as &$queue) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $index = array_shift($queue);
                    if ($index === null) {
                        continue;
                    }
                    $progress = true;
                    $remaining--;
                    $coreIndexes[$index] = true;
                }
                unset($queue);
                if (! $progress) {
                    break;
                }
            }

            foreach ($enriched as $index => &$candidate) {
                if ($candidate['tier'] === null) {
                    $candidate['tier'] = isset($coreIndexes[$index]) ? 'core' : 'full';
                }
            }
            unset($candidate);
        } else {
            foreach ($enriched as &$candidate) {
                if ($candidate['tier'] === null) {
                    $candidate['tier'] = 'full';
                }
            }
            unset($candidate);
        }

        return $enriched;
    }

    /**
     * @param  array{text: string, topic_id?: int|null, topic_name?: string|null, intent?: string|null, language?: string, country?: string|null, tier?: string, is_branded?: bool, entities?: list<string>}  $candidate
     */
    private function createPrompt(Brand $brand, array $candidate, string $version): Prompt
    {
        $text = $candidate['text'];
        $entities = $candidate['entities']
            ?? PromptClassifier::entities(
                $text,
                array_merge([$brand->name], $brand->aliases ?? []),
                $brand->competitors()->where('status', 'tracked')->where('is_active', true)->get()
                    ->flatMap(fn ($competitor) => $competitor->matchTerms())->values()->all(),
            );
        $isBranded = $candidate['is_branded']
            ?? PromptClassifier::isBranded($text, array_merge([$brand->name], $brand->aliases ?? []));

        return Prompt::query()->create([
            'uuid' => (string) Str::uuid(),
            'canonical_text' => $text,
            'intent_class' => $candidate['intent'] ?? null,
            'entities' => $entities !== [] ? $entities : null,
            'bank_version' => $version,
            'tier' => $candidate['tier'] ?? 'full',
            'language' => $candidate['language'] ?? 'en',
            'brand_id' => $brand->id,
            'topic_id' => $candidate['topic_id'] ?? null,
            'country' => $candidate['country'] ?? null,
            'is_branded' => $isBranded,
        ]);
    }

    /**
     * @return list<array<string, string|null>>
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Could not open CSV file: %s', $path));
        }

        $rows = [];
        try {
            $headers = fgetcsv($handle);
            if ($headers === false) {
                return [];
            }
            $headers = array_map(static fn (mixed $header): string => mb_strtolower(trim((string) $header)), $headers);
            while (($line = fgetcsv($handle)) !== false) {
                $row = [];
                foreach ($headers as $index => $header) {
                    $row[$header] = $line[$index] ?? null;
                }
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    private function versionNumber(string $version): int
    {
        if (preg_match('/^v(\d+)$/i', trim($version), $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * Languages for a brand when no explicit set is given: the brand
     * language first (so generation order and any truncation favour
     * it), then the configured languages, deduplicated and restricted
     * to the template set's supported languages. An unsupported brand
     * language falls back to the configured set.
     *
     * @return list<string>
     */
    public function languagesForBrand(Brand $brand): array
    {
        $configured = array_values(array_filter(
            $this->defaultLanguages(),
            static fn (string $language): bool => in_array($language, PromptTemplateSet::LANGUAGES, true),
        ));

        $brandLanguage = trim((string) $brand->language);
        if (in_array($brandLanguage, PromptTemplateSet::LANGUAGES, true)) {
            return array_values(array_unique([$brandLanguage, ...$configured]));
        }

        return $configured !== [] ? $configured : PromptTemplateSet::LANGUAGES;
    }

    /**
     * @return list<string>
     */
    private function defaultLanguages(): array
    {
        $languages = config('geovis.prompt_bank.languages', ['en', 'zh-CN']);
        if (is_string($languages)) {
            $languages = explode(',', $languages);
        }

        if (! is_array($languages)) {
            return ['en', 'zh-CN'];
        }

        $languages = array_values(array_unique(array_filter(array_map(
            static fn (mixed $language): string => trim((string) $language),
            $languages,
        ))));

        return $languages !== [] ? $languages : ['en', 'zh-CN'];
    }
}
