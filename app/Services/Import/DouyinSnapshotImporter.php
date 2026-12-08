<?php

namespace App\Services\Import;

use App\Models\Citation;
use App\Models\PlatformPost;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Imports Douyin snapshot JSONL (produced by GEOFlow's `web/rewriter`
 * branch `tools/douyin_metadata.py`, schema `douyin-source-v4`) into
 * `platform_posts`.
 *
 * Each snapshot is one cited Douyin video: title/description, author
 * follower and likes-received counts, and per-post engagement. Rows are
 * linked to the Citation that referenced the video (exact URL match)
 * where one exists; a snapshot whose URL was never cited imports
 * unlinked. `video_id` is the idempotency key: successful rows are kept,
 * while failed or blocked rows can recover from a captured-text snapshot.
 */
class DouyinSnapshotImporter
{
    public const EXPECTED_SCHEMA_VERSION = 'douyin-source-v4';

    /**
     * @return array{created: int, updated: int, skipped: int, failed: int, linked: int, failures: array<int, array{video_id: string, error: string}>, dry_run: bool}
     */
    public function import(string $file, bool $dryRun = false): array
    {
        if (! is_file($file)) {
            throw new InvalidArgumentException("Snapshots file not found: {$file}");
        }

        $rows = $this->readJsonl($file);

        $counts = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'failed' => 0,
            'linked' => 0,
            'failures' => [],
            'dry_run' => $dryRun,
        ];

        foreach ($rows as $row) {
            $videoId = (string) ($row['video_id'] ?? '');
            if ($videoId === '') {
                $counts['failed']++;
                $counts['failures'][] = ['video_id' => '', 'error' => 'video_id is required'];

                continue;
            }

            $schemaVersion = $row['schema_version'] ?? null;
            if ($schemaVersion !== null && $schemaVersion !== self::EXPECTED_SCHEMA_VERSION) {
                $counts['failed']++;
                $counts['failures'][] = [
                    'video_id' => $videoId,
                    'error' => 'Unsupported schema_version: '.var_export($schemaVersion, true)
                        .'. Expected '.self::EXPECTED_SCHEMA_VERSION.'.',
                ];

                continue;
            }

            $existing = PlatformPost::query()->where('video_id', $videoId)->first();
            $canRecover = $existing !== null
                && $existing->platform === 'douyin'
                && in_array($existing->state, ['failed', 'unavailable', 'challenge', 'login_required', 'unsupported'], true)
                && ($row['state'] ?? null) === 'partial'
                && ((is_string($row['title'] ?? null) && filled($row['title']))
                    || (is_string($row['description'] ?? null) && filled($row['description'])));
            if ($existing !== null && ! $canRecover) {
                $counts['skipped']++;

                continue;
            }

            $citationId = $existing?->citation_id ?? $this->findCitationId($row);

            if ($dryRun) {
                $counts[$existing === null ? 'created' : 'updated']++;
                if ($citationId !== null) {
                    $counts['linked']++;
                }

                continue;
            }

            try {
                DB::transaction(function () use ($row, $videoId, $citationId, $existing): void {
                    $author = is_array($row['author'] ?? null) ? $row['author'] : [];
                    $engagement = is_array($row['engagement'] ?? null) ? $row['engagement'] : [];

                    $attributes = [
                        'citation_id' => $citationId,
                        'platform' => 'douyin',
                        'video_id' => $videoId,
                        'url' => (string) ($row['url'] ?? ''),
                        'title' => is_string($row['title'] ?? null) ? $row['title'] : null,
                        'description' => is_string($row['description'] ?? null) ? $row['description'] : null,
                        'author_name' => $this->truncate(is_string($author['name'] ?? null) ? $author['name'] : null, 255),
                        'author_followers' => $this->truncate(is_string($author['followers'] ?? null) ? $author['followers'] : null, 40),
                        'author_likes_received' => $this->truncate(is_string($author['likes_received'] ?? null) ? $author['likes_received'] : null, 40),
                        'likes' => $this->truncate(is_string($engagement['likes'] ?? null) ? $engagement['likes'] : null, 40),
                        'comments' => $this->truncate(is_string($engagement['comments'] ?? null) ? $engagement['comments'] : null, 40),
                        'favorites' => $this->truncate(is_string($engagement['favorites'] ?? null) ? $engagement['favorites'] : null, 40),
                        'shares' => $this->truncate(is_string($engagement['shares'] ?? null) ? $engagement['shares'] : null, 40),
                        'state' => $this->truncate(is_string($row['state'] ?? null) ? $row['state'] : null, 40),
                        'captured_at' => $this->parseTimestamp($row['captured_at'] ?? null),
                        'metadata_json' => [
                            'source_ids' => $row['source_ids'] ?? null,
                            'observation_ids' => $row['observation_ids'] ?? null,
                            'meta_data' => $row['meta_data'] ?? null,
                        ],
                    ];
                    if ($existing !== null) {
                        $existing->update($attributes);
                    } else {
                        PlatformPost::query()->create($attributes);
                    }
                });
                $counts[$existing === null ? 'created' : 'updated']++;
                if ($citationId !== null) {
                    $counts['linked']++;
                }
            } catch (\Throwable $error) {
                $counts['failed']++;
                $counts['failures'][] = ['video_id' => $videoId, 'error' => $error->getMessage()];
            }
        }

        return $counts;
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

    /** @param array<string, mixed> $row */
    private function findCitationId(array $row): ?int
    {
        $url = (string) ($row['url'] ?? '');
        if ($url === '') {
            return null;
        }

        // The snapshot URL comes from the reference's canonical_url (the
        // collector only accepts parseable Douyin URLs), and the importer
        // stores the same canonical URL on the citation — so an exact
        // match is the norm. Where one video was cited by several runs,
        // the earliest citation wins.
        $citation = Citation::query()->where('url', $url)->orderBy('id')->first();

        return $citation !== null ? (int) $citation->id : null;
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
            return null;
        }
    }
}
