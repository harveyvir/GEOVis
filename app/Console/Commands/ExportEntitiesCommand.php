<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\Import\CollectorExporter;
use Illuminate\Console\Command;

/**
 * Export the entity registry JSON the Doubao extractor expects
 * (`collectors/doubao_extract.py --entities`): the brand plus its
 * tracked, active competitors, each with its canonical name and match
 * terms as aliases.
 *
 * Usage:
 *
 *   php artisan geovis:export-entities --brand-id=1 --output=/path/to/entities.json
 */
class ExportEntitiesCommand extends Command
{
    protected $signature = 'geovis:export-entities
                            {--brand-id= : Brand whose entity registry to export}
                            {--output= : Path to write the entities JSON to}';

    protected $description = 'Export the brand + tracked competitors entity registry for the Doubao extractor';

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
            $result = $exporter->exportEntities($brand, $output);
        } catch (\Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Exported %d entities to %s',
            $result['count'],
            $result['path'],
        ));

        return self::SUCCESS;
    }
}
