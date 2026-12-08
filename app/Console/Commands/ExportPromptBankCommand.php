<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\Import\CollectorExporter;
use Illuminate\Console\Command;

/**
 * Export a brand's active prompt bank as JSONL for the vendored Doubao
 * web collector (`collectors/doubao_phase1_collect.py`).
 *
 * Usage:
 *
 *   php artisan geovis:export-prompt-bank --brand-id=1 --output=/path/to/prompts.jsonl
 *
 * Each line is {"id", "text", "intent", "purpose"} — the collector's
 * `validate-prompts` schema. Ids are the Prompt rows' UUIDs. The bank
 * version defaults to the brand's active version (else its latest).
 */
class ExportPromptBankCommand extends Command
{
    protected $signature = 'geovis:export-prompt-bank
                            {--brand-id= : Brand whose prompt bank to export}
                            {--output= : Path to write the JSONL prompt bank to}
                            {--bank-version= : Bank version to export (default: active, else latest)}';

    protected $description = 'Export a brand prompt bank as JSONL for the Doubao web collector';

    public function handle(CollectorExporter $exporter): int
    {
        $brand = Brand::query()->find((int) $this->option('brand-id'));
        if ($brand === null) {
            $this->error('Brand not found: '.$this->option('brand-id'));

            return self::FAILURE;
        }

        $output = (string) $this->option('output');
        if ($output === '') {
            $this->error('Missing required option: --output');

            return self::FAILURE;
        }

        try {
            $result = $exporter->exportPromptBank(
                $brand,
                $output,
                $this->option('bank-version') !== null ? (string) $this->option('bank-version') : null,
            );
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Exported %d prompts (bank version %s) to %s',
            $result['count'],
            $result['version'],
            $result['path'],
        ));

        return self::SUCCESS;
    }
}
