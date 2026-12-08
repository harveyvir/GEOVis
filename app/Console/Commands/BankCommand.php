<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Prompt-bank operations (P4 — the review loop's command surface):
 *
 *   geovis:bank export   --brand=<id|name> [--bank-version=v1] --file=<path>
 *   geovis:bank import   --brand=<id|name> --file=<path> [--no-activate]
 *   geovis:bank activate --brand=<id|name> --bank-version=v2
 *
 * Import always creates a NEW version (the reviewed bank is a
 * snapshot — the old version is untouched) and activates it unless
 * --no-activate is passed. Export defaults to the active version.
 * The bank file format is JSON (the export shape) or CSV
 * (text,topic,intent,tier,language[,country]); XLSX is out of scope.
 */
class BankCommand extends Command
{
    protected $signature = 'geovis:bank
                            {action : export, import, or activate}
                            {--brand= : Brand id or name (required)}
                            {--bank-version= : Bank version (export default: active; activate: required)}
                            {--file= : Bank file path (export/import: required)}
                            {--no-activate : Import without activating the new version}';

    protected $description = 'Export, import, or activate a GEOVis prompt bank version';

    public function handle(PromptBankService $bank): int
    {
        $action = mb_strtolower(trim((string) $this->argument('action')));
        if (! in_array($action, ['export', 'import', 'activate'], true)) {
            $this->error(sprintf('Unknown action "%s". Expected export, import, or activate.', $action));

            return self::FAILURE;
        }

        $brand = $this->resolveBrand();
        if ($brand === null) {
            return self::FAILURE;
        }

        try {
            return match ($action) {
                'export' => $this->export($bank, $brand),
                'import' => $this->import($bank, $brand),
                'activate' => $this->activate($bank, $brand),
            };
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function resolveBrand(): ?Brand
    {
        $identifier = trim((string) ($this->option('brand') ?? ''));
        if ($identifier === '') {
            $this->error('--brand is required (brand id or name).');

            return null;
        }

        $brand = is_numeric($identifier)
            ? Brand::query()->find((int) $identifier)
            : Brand::query()->where('name', $identifier)->first();

        if (! $brand instanceof Brand) {
            $this->error(sprintf('Brand not found: %s', $identifier));

            return null;
        }

        return $brand;
    }

    private function export(PromptBankService $bank, Brand $brand): int
    {
        $file = trim((string) ($this->option('file') ?? ''));
        if ($file === '') {
            $this->error('--file is required for export.');

            return self::FAILURE;
        }

        $version = $this->option('bank-version') !== null ? trim((string) $this->option('bank-version')) : null;
        $data = $bank->exportBank($brand, $version !== '' ? $version : null);

        $directory = dirname($file);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents(
            $file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n",
        );

        $this->info(sprintf(
            'Exported %d prompts (bank %s) for "%s" to %s',
            count($data['prompts']),
            $data['bank_version'],
            $brand->name,
            $file,
        ));

        return self::SUCCESS;
    }

    private function import(PromptBankService $bank, Brand $brand): int
    {
        $file = trim((string) ($this->option('file') ?? ''));
        if ($file === '') {
            $this->error('--file is required for import.');

            return self::FAILURE;
        }

        $result = $bank->importFile($brand, $file, [
            'activate' => ! (bool) $this->option('no-activate'),
        ]);

        $this->info(sprintf(
            'Imported bank %s for "%s": %d prompts (%d core / %d full), %d duplicates dropped%s',
            $result['version'],
            $brand->name,
            $result['total'],
            $result['core'],
            $result['full'],
            $result['duplicates_dropped'],
            (bool) $this->option('no-activate') ? ' (not activated)' : ' (activated)',
        ));
        foreach ($result['skipped'] as $skipped) {
            $this->warn(sprintf('Skipped %s', $skipped));
        }
        if ($result['terms_applied']) {
            $this->info('Brand terms updated from the file.');
        }

        return self::SUCCESS;
    }

    private function activate(PromptBankService $bank, Brand $brand): int
    {
        $version = trim((string) ($this->option('bank-version') ?? ''));
        if ($version === '') {
            $this->error('--bank-version is required for activate.');

            return self::FAILURE;
        }

        $bank->activate($brand, $version);
        $this->info(sprintf('Bank %s is now active for "%s".', $version, $brand->name));

        return self::SUCCESS;
    }
}
