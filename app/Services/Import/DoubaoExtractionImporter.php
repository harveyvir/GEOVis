<?php

namespace App\Services\Import;

use App\Jobs\DetectCompetitorsJob;
use App\Models\Citation;
use App\Models\CompetitorDetection;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MentionExtractor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Imports a Doubao extraction directory (produced by GEOFlow's
 * `web/rewriter` branch `tools/doubao_extract.py`) into GEOVis's
 * canonical models.
 *
 * Expected directory contents:
 *
 * - manifest.json (schema_version must be `doubao-extraction-v2`)
 * - observations.jsonl — one row per collected (prompt × account)
 * - references.jsonl — panel-scoped reference cards
 * - mentions.jsonl — answer-body brand mentions (registry + candidates)
 * - brand-aliases.json — the extraction vocabulary (read for reference
 *   only; the importer does not need it)
 *
 * Mapping:
 *
 * - Observation -> ProbeRun, keyed by observation_id as `external_id`
 *   (idempotency: re-import skips existing rows). Provider
 *   `doubao_web`, channel `web`, assistant `doubao`. The full
 *   observation row is preserved in `raw_response_json`; the reference
 *   summary, raw hash, and answer-structure provenance go in
 *   `analysis_json`.
 * - Reference -> Citation, 0-based `position` from `item_index`.
 *   Linkless cards are kept (url null) — they are evidence, not noise.
 * - Registry mention -> Mention (entity, start offset, raw span).
 * - Candidate mention (`brand_id` starting `candidate:`) -> one
 *   CompetitorDetection per (run, canonical name). Candidates are
 *   excluded from rates until identity review, so they must never
 *   become Mention rows.
 *
 * Each observation's inserts run in one transaction; a failing
 * observation is counted and reported, not fatal to the batch.
 */
class DoubaoExtractionImporter
{
    public const EXPECTED_SCHEMA_VERSION = 'doubao-extraction-v2';

    public const BANK_VERSION = 'doubao-web-import';

    /**
     * @return array{observations_created: int, observations_skipped: int, observations_failed: int, citations_created: int, mentions_created: int, candidate_detections_created: int, failures: array<int, array{observation_id: string, error: string}>, dry_run: bool}
     */
    public function import(string $dir, int $brandId, bool $dryRun = false): array
    {
        $dir = rtrim($dir, DIRECTORY_SEPARATOR);
        $this->validateDirectory($dir);

        $observations = $this->readJsonl($dir.'/observations.jsonl');
        $references = $this->groupByObservation($this->readJsonl($dir.'/references.jsonl'));
        $mentions = $this->groupByObservation($this->readJsonl($dir.'/mentions.jsonl'));

        $counts = [
            'observations_created' => 0,
            'observations_skipped' => 0,
            'observations_failed' => 0,
            'citations_created' => 0,
            'mentions_created' => 0,
            'candidate_detections_created' => 0,
            'failures' => [],
            'dry_run' => $dryRun,
        ];

        foreach ($observations as $observation) {
            $observationId = (string) ($observation['observation_id'] ?? '');
            if ($observationId === '') {
                $counts['observations_failed']++;
                $counts['failures'][] = ['observation_id' => '', 'error' => 'observation_id is required'];

                continue;
            }

            if (ProbeRun::query()->where('external_id', $observationId)->exists()) {
                $counts['observations_skipped']++;

                continue;
            }

            $rows = [
                'references' => $references[$observationId] ?? [],
                'mentions' => $mentions[$observationId] ?? [],
            ];

            if ($dryRun) {
                $counts['observations_created']++;
                $counts['citations_created'] += count($rows['references']);
                $counts['mentions_created'] += count(array_filter(
                    $rows['mentions'],
                    fn (array $row): bool => ! $this->isCandidate($row),
                ));
                $counts['candidate_detections_created'] += count($this->candidateNames($rows['mentions']));

                continue;
            }

            try {
                $created = DB::transaction(
                    fn (): array => $this->importObservation($observation, $rows, $brandId)
                );
                $counts['observations_created']++;
                $counts['citations_created'] += $created['citations'];
                $counts['mentions_created'] += $created['mentions'];
                $counts['candidate_detections_created'] += $created['candidate_detections'];
            } catch (\Throwable $error) {
                $counts['observations_failed']++;
                $counts['failures'][] = [
                    'observation_id' => $observationId,
                    'error' => $error->getMessage(),
                ];
            }
        }

        return $counts;
    }

    private function validateDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            throw new InvalidArgumentException("Extraction directory not found: {$dir}");
        }

        foreach (['manifest.json', 'observations.jsonl', 'references.jsonl', 'mentions.jsonl'] as $file) {
            if (! is_file($dir.'/'.$file)) {
                throw new InvalidArgumentException("Extraction directory is missing {$file}: {$dir}");
            }
        }

        $manifest = json_decode((string) file_get_contents($dir.'/manifest.json'), true);
        if (! is_array($manifest)) {
            throw new InvalidArgumentException("manifest.json is not valid JSON: {$dir}/manifest.json");
        }

        $schemaVersion = $manifest['schema_version'] ?? null;
        if ($schemaVersion !== self::EXPECTED_SCHEMA_VERSION) {
            throw new InvalidArgumentException(
                'Unsupported extraction schema_version: '.var_export($schemaVersion, true)
                .'. Expected '.self::EXPECTED_SCHEMA_VERSION.'.'
            );
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function readJsonl(string $path): array
    {
        $rows = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) as $lineNumber => $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                throw new InvalidArgumentException("{$path}:".($lineNumber + 1).': invalid JSON');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function groupByObservation(array $rows): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $observationId = (string) ($row['observation_id'] ?? '');
            if ($observationId === '') {
                continue;
            }
            $grouped[$observationId][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  array<string, mixed>  $observation
     * @param  array{references: array<int, array<string, mixed>>, mentions: array<int, array<string, mixed>>}  $rows
     * @return array{citations: int, mentions: int, candidate_detections: int}
     */
    private function importObservation(array $observation, array $rows, int $brandId): array
    {
        $promptRow = is_array($observation['prompt'] ?? null) ? $observation['prompt'] : [];
        $promptText = $this->normalizeText((string) ($promptRow['text'] ?? ''));
        if ($promptText === '') {
            throw new InvalidArgumentException('Observation has no prompt text.');
        }

        $prompt = Prompt::query()->firstOrCreate(
            ['brand_id' => $brandId, 'canonical_text' => $promptText],
            [
                'intent_class' => $this->truncate(is_string($promptRow['intent'] ?? null) ? $promptRow['intent'] : null, 80),
                'bank_version' => self::BANK_VERSION,
                'tier' => 'core',
                'language' => $this->detectLanguage($promptText),
            ],
        );

        $answer = is_array($observation['answer'] ?? null) ? $observation['answer'] : [];
        $answerExtracted = ($answer['state'] ?? null) === 'extracted';
        $status = (string) ($observation['status'] ?? '');
        $completed = $status === 'complete';

        $run = ProbeRun::query()->create([
            'external_id' => (string) $observation['observation_id'],
            'assistant' => 'doubao',
            'provider_type' => ProbeRun::PROVIDER_DOUBAO_WEB,
            'channel' => 'web',
            'account_cohort' => $this->truncate(is_string($observation['account_id'] ?? null) ? $observation['account_id'] : null, 80),
            'prompt_id' => $prompt->id,
            'keyword' => mb_substr($promptText, 0, 255),
            'status' => $completed ? ProbeRun::STATUS_COMPLETED : ProbeRun::STATUS_FAILED,
            'completion_state' => $this->truncate(is_string($observation['answer_state'] ?? null) ? $observation['answer_state'] : null, 40),
            'answer_text' => $answerExtracted && is_string($answer['text'] ?? null) ? $answer['text'] : null,
            'parser_version' => $this->truncate(is_string($observation['schema_version'] ?? null) ? $observation['schema_version'] : null, 80),
            'raw_capture_path' => $this->truncate(is_string($observation['raw_file'] ?? null) ? $observation['raw_file'] : null, 500),
            'completed_at' => $this->parseTimestamp($observation['completed_at'] ?? null),
            'error_message' => $completed ? null : $this->failureMessage($observation),
            'analysis_json' => [
                'reference_summary' => $observation['reference_summary'] ?? null,
                'raw_sha256' => $observation['raw_sha256'] ?? null,
                'answer' => [
                    'structure_state' => $answer['structure_state'] ?? null,
                    'boundary_review_required' => $answer['boundary_review_required'] ?? null,
                    'snapshot_start' => $answer['snapshot_start'] ?? null,
                    'snapshot_end' => $answer['snapshot_end'] ?? null,
                ],
                'run_id' => $observation['run_id'] ?? null,
                'surface' => $observation['surface'] ?? null,
            ],
            'raw_response_json' => $observation,
        ]);

        $citations = 0;
        foreach ($rows['references'] as $reference) {
            $this->importReference($run, $reference);
            $citations++;
        }

        $mentions = 0;
        $candidates = [];
        foreach ($rows['mentions'] as $mention) {
            if ($this->isCandidate($mention)) {
                $candidates[(string) ($mention['canonical_name'] ?? '')] = $mention;

                continue;
            }
            $this->importMention($run, $mention);
            $mentions++;
        }

        $detections = 0;
        foreach ($candidates as $canonicalName => $mention) {
            if (trim($canonicalName) === '') {
                continue;
            }
            CompetitorDetection::query()->firstOrCreate(
                ['probe_run_id' => $run->id, 'name' => mb_substr($canonicalName, 0, 120)],
                [
                    // No model ran: the provenance payload is the audit
                    // trail, and `doubao_import` marks the method.
                    'model_id' => 'doubao_import',
                    'raw_response' => json_encode([
                        'source' => 'doubao_import',
                        'brand_id' => $mention['brand_id'] ?? null,
                        'canonical_name' => $canonicalName,
                        'matched_alias' => $mention['matched_alias'] ?? null,
                        'raw_span' => $mention['raw_span'] ?? null,
                        'start' => $mention['start'] ?? null,
                        'end' => $mention['end'] ?? null,
                        'resolution_confidence' => $mention['resolution_confidence'] ?? null,
                        'mention_surface' => $mention['mention_surface'] ?? null,
                        'observation_id' => $observation['observation_id'],
                    ], JSON_UNESCAPED_UNICODE),
                ],
            );
            $detections++;
        }

        if ($completed && filled($run->answer_text)) {
            app(MentionExtractor::class)->extractForRun($run);
            DetectCompetitorsJob::enqueue($run);
        }

        return ['citations' => $citations, 'mentions' => $mentions, 'candidate_detections' => $detections];
    }

    /** @param array<string, mixed> $reference */
    private function importReference(ProbeRun $run, array $reference): void
    {
        $itemIndex = (int) ($reference['item_index'] ?? 0);

        Citation::query()->create([
            'probe_run_id' => $run->id,
            'url' => $reference['canonical_url'] ?? $reference['observed_url'] ?? null,
            'domain' => is_string($reference['domain'] ?? null) ? $reference['domain'] : null,
            'title' => $this->truncate(is_string($reference['title'] ?? null) ? $reference['title'] : null, 500),
            'position' => $itemIndex,
            'rank' => $itemIndex + 1,
            'citation_key' => $this->truncate(is_string($reference['source_id'] ?? null) ? $reference['source_id'] : null, 40),
            'content_excerpt' => is_string($reference['card_text'] ?? null) ? $reference['card_text'] : null,
            'metadata_json' => [
                'entry_index' => $reference['entry_index'] ?? null,
                'display_position' => $reference['display_position'] ?? null,
                'link_state' => $reference['link_state'] ?? null,
                'source_id' => $reference['source_id'] ?? null,
                'card_text' => $reference['card_text'] ?? null,
                'observed_url' => $reference['observed_url'] ?? null,
            ],
        ]);
    }

    /** @param array<string, mixed> $mention */
    private function importMention(ProbeRun $run, array $mention): void
    {
        // firstOrCreate: the extractor dedupes overlapping spans, but a
        // hand-edited file could repeat (entity, position) — and the
        // mentions table has a unique constraint on that triple.
        Mention::query()->firstOrCreate(
            [
                'probe_run_id' => $run->id,
                'entity' => mb_substr((string) ($mention['canonical_name'] ?? ''), 0, 255),
                'position' => (int) ($mention['start'] ?? 0),
            ],
            [
                'entity_type' => 'brand',
                'linked' => false,
                'sentiment' => null,
                'claim_text' => is_string($mention['raw_span'] ?? null) ? $mention['raw_span'] : null,
            ],
        );
    }

    /** @param array<string, mixed> $mention */
    private function isCandidate(array $mention): bool
    {
        return str_starts_with((string) ($mention['brand_id'] ?? ''), 'candidate:');
    }

    /** @param array<int, array<string, mixed>> $mentions @return array<int, string> */
    private function candidateNames(array $mentions): array
    {
        $names = [];
        foreach ($mentions as $mention) {
            if (! $this->isCandidate($mention)) {
                continue;
            }
            $name = trim((string) ($mention['canonical_name'] ?? ''));
            if ($name !== '') {
                $names[$name] = $name;
            }
        }

        return array_values($names);
    }

    private function normalizeText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function detectLanguage(string $text): string
    {
        return preg_match('/[\x{4e00}-\x{9fff}]/u', $text) ? 'zh' : 'en';
    }

    private function truncate(?string $value, int $length): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $length);
    }

    private function parseTimestamp(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->format('Y-m-d H:i:s');
        } catch (\Exception) {
            throw new RuntimeException("Invalid completed_at timestamp: {$value}");
        }
    }

    /** @param array<string, mixed> $observation */
    private function failureMessage(array $observation): string
    {
        $status = (string) ($observation['status'] ?? 'unknown');
        $answerState = (string) ($observation['answer_state'] ?? 'unknown');

        return "Doubao web observation ended with status '{$status}' (answer_state: '{$answerState}').";
    }
}
