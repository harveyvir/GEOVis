<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\Import\DoubaoExtractionImporter;
use Illuminate\Console\Command;

/**
 * Import a Doubao extraction directory (GEOFlow `web/rewriter` branch
 * `tools/doubao_extract.py` output) into GEOVis's canonical models.
 *
 * Usage:
 *
 *   php artisan geovis:import-doubao --dir=/path/to/extraction --brand-id=1
 *   php artisan geovis:import-doubao --dir=/path/to/extraction --brand-id=1 --dry-run
 *
 * The import is idempotent on the collector's observation id: re-running
 * it skips already-imported observations and reports them.
 */
class ImportDoubaoCommand extends Command
{
    protected $signature = 'geovis:import-doubao
                            {--dir= : Extraction directory (manifest.json + observations/references/mentions.jsonl)}
                            {--brand-id= : Brand the imported prompts and runs belong to}
                            {--dry-run : Validate and report counts without writing}';

    protected $description = 'Import a Doubao web extraction directory into probe runs, citations, and mentions';

    public function handle(DoubaoExtractionImporter $importer): int
    {
        $dir = (string) $this->option('dir');
        if ($dir === '') {
            $this->error('Missing required option: --dir');

            return self::FAILURE;
        }

        $brand = Brand::query()->find((int) $this->option('brand-id'));
        if ($brand === null) {
            $this->error('Brand not found: '.$this->option('brand-id'));

            return self::FAILURE;
        }

        try {
            $counts = $importer->import($dir, (int) $brand->id, (bool) $this->option('dry-run'));
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $label = $counts['dry_run'] ? ' (dry run — nothing written)' : '';
        $this->info("Doubao import complete{$label}:");
        $this->line("  observations created: {$counts['observations_created']}");
        $this->line("  observations skipped (already imported): {$counts['observations_skipped']}");
        $this->line("  observations failed: {$counts['observations_failed']}");
        $this->line("  citations created: {$counts['citations_created']}");
        $this->line("  mentions created: {$counts['mentions_created']}");
        $this->line("  candidate detections created: {$counts['candidate_detections_created']}");

        foreach ($counts['failures'] as $failure) {
            $this->warn("  failed {$failure['observation_id']}: {$failure['error']}");
        }

        return $counts['observations_failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
