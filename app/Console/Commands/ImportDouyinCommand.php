<?php

namespace App\Console\Commands;

use App\Services\Import\DouyinSnapshotImporter;
use Illuminate\Console\Command;

/**
 * Import a Douyin snapshots file (GEOFlow `web/rewriter` branch
 * `tools/douyin_metadata.py` output, `snapshots.jsonl`) into
 * `platform_posts`.
 *
 * Usage:
 *
 *   php artisan geovis:import-douyin --file=/path/to/snapshots.jsonl
 *   php artisan geovis:import-douyin --file=/path/to/snapshots.jsonl --dry-run
 *
 * The import is idempotent on `video_id`: re-running it skips
 * successful videos, but recovers failed/blocked rows from captured text.
 * Snapshots are linked to the
 * citation that referenced the video (exact URL match) where one exists;
 * run `geovis:import-doubao` first so the citations exist to link to.
 */
class ImportDouyinCommand extends Command
{
    protected $signature = 'geovis:import-douyin
                            {--file= : Snapshots JSONL file (douyin-source-v4)}
                            {--dry-run : Validate and report counts without writing}';

    protected $description = 'Import Douyin video snapshots into platform posts';

    public function handle(DouyinSnapshotImporter $importer): int
    {
        $file = (string) $this->option('file');
        if ($file === '') {
            $this->error('Missing required option: --file');

            return self::FAILURE;
        }

        try {
            $counts = $importer->import($file, (bool) $this->option('dry-run'));
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $label = $counts['dry_run'] ? ' (dry run — nothing written)' : '';
        $this->info("Douyin import complete{$label}:");
        $this->line("  videos created: {$counts['created']}");
        $this->line("  videos recovered: {$counts['updated']}");
        $this->line("  videos skipped (already imported): {$counts['skipped']}");
        $this->line("  videos failed: {$counts['failed']}");
        $this->line("  linked to citations: {$counts['linked']}");

        foreach ($counts['failures'] as $failure) {
            $this->warn("  failed {$failure['video_id']}: {$failure['error']}");
        }

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
