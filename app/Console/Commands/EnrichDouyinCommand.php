<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\Import\DouyinReferenceGatherer;
use App\Services\Import\DouyinSnapshotImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

/**
 * Enrich a brand's cited Douyin videos with metadata (title, author
 * followers, engagement) and import the results into `platform_posts`.
 *
 * Three steps:
 *
 * 1. References — from `--references`, or gathered from the brand's
 *    imported citations (Douyin video URLs only).
 * 2. Collect — runs the vendored `collectors/douyin_metadata.py` via
 *    Symfony Process (anonymous headless Chrome by default; `--cdp-port`
 *    attaches to a logged-in Chrome instead).
 * 3. Import — the resulting `snapshots.jsonl` goes through the Douyin
 *    snapshot importer (idempotent on `video_id`).
 *
 * Usage:
 *
 *   php artisan geovis:enrich-douyin --brand-id=1
 *   php artisan geovis:enrich-douyin --brand-id=1 --cdp-port=18810 --limit=10
 *   php artisan geovis:enrich-douyin --brand-id=1 --references=/path/to/references.jsonl
 *
 * Host/container split: the collect step needs Python + Playwright +
 * Chrome, which the GEOVis container does not have. In the Docker setup,
 * run the collector on the host and import with `--skip-collect`:
 *
 *   python3 collectors/douyin_metadata.py --references <refs> \
 *       --output-dir <dir> --headless --limit 10
 *   docker compose exec app php artisan geovis:enrich-douyin \
 *       --brand-id=1 --skip-collect --output-dir=<dir>
 *
 * The output dir must be under the shared collector data dir so both
 * sides see the same files (see config/collectors.php).
 */
class EnrichDouyinCommand extends Command
{
    protected $signature = 'geovis:enrich-douyin
                            {--brand-id= : Brand whose cited Douyin videos to enrich}
                            {--references= : References JSONL to collect from (default: gather from the brand citations)}
                            {--output-dir= : Output directory for snapshots (default: a timestamped dir under the collector data dir)}
                            {--limit=3 : Max videos to collect}
                            {--cdp-port= : Attach to a logged-in Chrome on this CDP port instead of headless mode}
                            {--skip-collect : Skip the collector; import snapshots.jsonl from --output-dir}
                            {--dry-run : Report what would be collected without running the collector or importing}';

    protected $description = 'Collect Douyin metadata for a brand cited videos and import it into platform posts';

    public function handle(
        DouyinReferenceGatherer $gatherer,
        DouyinSnapshotImporter $importer,
    ): int {
        $brand = Brand::query()->find((int) $this->option('brand-id'));
        if ($brand === null) {
            $this->error('Brand not found: '.$this->option('brand-id'));

            return self::FAILURE;
        }

        $outputDir = $this->resolveOutputDir();
        $skipCollect = (bool) $this->option('skip-collect');
        $dryRun = (bool) $this->option('dry-run');

        if ($skipCollect) {
            return $this->importOnly($importer, $outputDir);
        }

        $references = $this->resolveReferences($gatherer, $brand, $outputDir, $dryRun);
        if ($references === null) {
            return self::FAILURE;
        }
        [$referencesFile, $referenceCount] = $references;

        if ($dryRun) {
            $this->info(sprintf(
                'Dry run — would collect up to %d of %d Douyin videos (nothing written, nothing collected).',
                min((int) $this->option('limit'), $referenceCount),
                $referenceCount,
            ));

            return self::SUCCESS;
        }

        if (! $this->runCollector($referencesFile, $outputDir)) {
            return self::FAILURE;
        }

        return $this->importOnly($importer, $outputDir);
    }

    private function resolveOutputDir(): string
    {
        $given = (string) ($this->option('output-dir') ?? '');
        if ($given !== '') {
            return rtrim($given, DIRECTORY_SEPARATOR);
        }

        $dataDir = rtrim((string) config('collectors.data_dir'), DIRECTORY_SEPARATOR);

        return $dataDir.'/douyin/'.now()->format('YmdHis');
    }

    /**
     * @return array{string, int}|null [references file, row count]
     */
    private function resolveReferences(
        DouyinReferenceGatherer $gatherer,
        Brand $brand,
        string $outputDir,
        bool $dryRun,
    ): ?array {
        $given = (string) ($this->option('references') ?? '');
        if ($given !== '') {
            if (! is_file($given)) {
                $this->error("References file not found: {$given}");

                return null;
            }
            // Count only rows the tool would actually collect: a Douyin
            // video URL plus a source_id (its source_rows filter).
            $count = 0;
            foreach (file($given, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
                if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                    continue;
                }
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    continue;
                }
                $url = (string) ($row['canonical_url'] ?? $row['url'] ?? '');
                if (($row['source_id'] ?? '') !== '' && $gatherer->isDouyinVideoUrl($url)) {
                    $count++;
                }
            }

            return [$given, $count];
        }

        $rows = $gatherer->gather($brand);
        if ($rows === []) {
            $this->error(sprintf(
                'No Douyin video citations found for brand "%s". Import a Doubao extraction first, or pass --references.',
                $brand->name,
            ));

            return null;
        }

        // The references file lives OUTSIDE the collector's output dir:
        // the tool refuses a non-fresh --output-dir, so writing the
        // references into it would make every run fail.
        $dataDir = rtrim((string) config('collectors.data_dir'), DIRECTORY_SEPARATOR);
        $referencesFile = $dataDir.'/douyin/references-brand-'.$brand->id.'-'.now()->format('YmdHis').'.jsonl';
        if (! $dryRun) {
            $gatherer->writeReferences($rows, $referencesFile);
            $this->line(sprintf('Gathered %d Douyin references to %s', count($rows), $referencesFile));
        }

        return [$referencesFile, count($rows)];
    }

    private function runCollector(string $referencesFile, string $outputDir): bool
    {
        $python = (string) config('collectors.python', 'python3');
        $collectorsDir = rtrim((string) config('collectors.dir'), DIRECTORY_SEPARATOR);
        $script = $collectorsDir.'/douyin_metadata.py';
        if (! is_file($script)) {
            $this->error("Douyin collector not found: {$script}");

            return false;
        }

        if (File::isDirectory($outputDir)) {
            $this->error("Output directory already exists (the collector needs a fresh one): {$outputDir}");

            return false;
        }

        $command = [
            $python,
            $script,
            '--references', $referencesFile,
            '--output-dir', $outputDir,
            '--limit', (string) max(1, (int) $this->option('limit')),
        ];
        $cdpPort = $this->option('cdp-port');
        if ($cdpPort !== null && (string) $cdpPort !== '') {
            $command[] = '--cdp-port';
            $command[] = (string) $cdpPort;
        } else {
            $command[] = '--headless';
        }

        $this->line('Running Douyin collector: '.implode(' ', $command));

        $timeout = (int) config('collectors.process_timeout', 1800);
        $process = new Process($command, $collectorsDir, null, null, $timeout === 0 ? null : $timeout);
        $process->run(function ($type, $buffer): void {
            $this->line(trim($buffer));
        });

        if (! $process->isSuccessful()) {
            $this->error('Douyin collector failed (exit '.$process->getExitCode().'):');
            $this->error(trim($process->getErrorOutput()) ?: trim($process->getOutput()) ?: 'no output');

            return false;
        }

        return true;
    }

    private function importOnly(DouyinSnapshotImporter $importer, string $outputDir): int
    {
        $snapshots = $outputDir.'/snapshots.jsonl';
        if (! is_file($snapshots)) {
            $this->error("Snapshots file not found: {$snapshots}");

            return self::FAILURE;
        }

        try {
            $counts = $importer->import($snapshots);
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Douyin import complete: created %d, skipped %d, failed %d, linked %d.',
            $counts['created'],
            $counts['skipped'],
            $counts['failed'],
            $counts['linked'],
        ));

        foreach ($counts['failures'] as $failure) {
            $this->warn("  failed {$failure['video_id']}: {$failure['error']}");
        }

        return $counts['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
