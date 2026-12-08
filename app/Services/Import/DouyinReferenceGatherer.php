<?php

namespace App\Services\Import;

use App\Models\Brand;
use App\Models\Citation;
use Illuminate\Support\Facades\File;

/**
 * Gathers the Douyin reference URLs a brand's imported citations point
 * at, in the shape `douyin_metadata.py` reads (`source_rows`): one row
 * per distinct video URL with `canonical_url`, `source_id`, and
 * `observation_id`.
 *
 * Only citations whose URL parses as a Douyin video URL (the tool's
 * `video_id()` rule: douyin.com / iesdouyin.com host, /video/<id> or
 * /share/video/<id> path) and that carry a citation key are gathered —
 * the tool skips rows without a `source_id`.
 */
class DouyinReferenceGatherer
{
    /**
     * @return array<int, array{canonical_url: string, source_id: string, observation_id: string|null}>
     */
    public function gather(Brand $brand): array
    {
        $citations = Citation::query()
            ->join('probe_runs', 'citations.probe_run_id', '=', 'probe_runs.id')
            ->join('prompts', 'probe_runs.prompt_id', '=', 'prompts.id')
            ->where('prompts.brand_id', $brand->id)
            ->where(function ($query): void {
                $query->where('citations.domain', 'douyin.com')
                    ->orWhere('citations.domain', 'like', '%.douyin.com')
                    ->orWhere('citations.domain', 'iesdouyin.com')
                    ->orWhere('citations.domain', 'like', '%.iesdouyin.com');
            })
            ->whereNotNull('citations.url')
            ->whereNotNull('citations.citation_key')
            ->orderBy('citations.id')
            ->get(['citations.url', 'citations.citation_key', 'probe_runs.external_id']);

        $rows = [];
        foreach ($citations as $citation) {
            $url = (string) $citation->url;
            if (! $this->isDouyinVideoUrl($url) || isset($rows[$url])) {
                continue;
            }
            $rows[$url] = [
                'canonical_url' => $url,
                'source_id' => (string) $citation->citation_key,
                'observation_id' => $citation->external_id !== null ? (string) $citation->external_id : null,
            ];
        }

        return array_values($rows);
    }

    /**
     * @param  array<int, array{canonical_url: string, source_id: string, observation_id: string|null}>  $rows
     */
    public function writeReferences(array $rows, string $path): int
    {
        $lines = array_map(
            static fn (array $row): string => json_encode($row, JSON_UNESCAPED_UNICODE),
            $rows,
        );

        $dir = dirname($path);
        if (! File::isDirectory($dir)) {
            File::makeDirectory($dir, 0755, true);
        }
        File::put($path, implode("\n", $lines)."\n");

        return count($lines);
    }

    /**
     * Mirrors `douyin_metadata.video_id()`: a Douyin video URL on a
     * Douyin host with a numeric video id in the path.
     */
    public function isDouyinVideoUrl(string $url): bool
    {
        $parsed = parse_url($url);
        if (! is_array($parsed) || ($parsed['scheme'] ?? '') !== 'https') {
            return false;
        }
        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($host, ['www.iesdouyin.com', 'iesdouyin.com', 'www.douyin.com', 'douyin.com'], true)) {
            return false;
        }

        return preg_match('#^/(share/)?video/\d+/?$#', (string) ($parsed['path'] ?? '')) === 1;
    }
}
