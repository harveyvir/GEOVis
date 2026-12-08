<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Models\Report;
use App\Services\GeoVis\Reports\ReportService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Generate scheduled insight reports (P6): weekly (the previous full
 * Mon–Sun week) or monthly (the previous calendar month). `--brand=`
 * limits generation to one brand (id or name); without it, every brand
 * gets a report. `--date=` anchors the period (Y-m-d) for backfills.
 *
 * Generation is idempotent: re-running for the same (brand, type,
 * period) overwrites the payload instead of minting a duplicate row.
 * Email delivery is deferred — reports are read in-app and exported
 * via the API.
 */
class GenerateReportsCommand extends Command
{
    protected $signature = 'geovis:reports:generate
                            {--type=weekly : Report type: weekly or monthly}
                            {--brand= : Brand id or name (default: all brands)}
                            {--date= : Anchor date for the period (Y-m-d, default: today)}';

    protected $description = 'Generate scheduled insight reports (weekly or monthly) from the metrics engine';

    public function handle(ReportService $reports): int
    {
        $type = strtolower(trim((string) $this->option('type')));
        if (! in_array($type, Report::TYPES, true)) {
            $this->error(sprintf("Unknown report type '%s'. Expected 'weekly' or 'monthly'.", $type));

            return self::FAILURE;
        }

        $asOf = null;
        $date = trim((string) ($this->option('date') ?? ''));
        if ($date !== '') {
            try {
                $asOf = Carbon::parse($date);
            } catch (InvalidArgumentException) {
                $this->error(sprintf("Invalid --date '%s'. Expected a date like 2026-11-18.", $date));

                return self::FAILURE;
            }
        }

        $identifier = trim((string) ($this->option('brand') ?? ''));
        if ($identifier !== '') {
            $brand = is_numeric($identifier)
                ? Brand::query()->find((int) $identifier)
                : Brand::query()->where('name', $identifier)->first();
            if (! $brand instanceof Brand) {
                $this->error(sprintf('Brand not found: %s.', $identifier));

                return self::FAILURE;
            }
            $generated = [$reports->generate($brand, $type, $asOf)];
        } else {
            $generated = $reports->generateForAll($type, $asOf);
        }

        foreach ($generated as $report) {
            $this->info(sprintf(
                '%s report for %s: %s to %s (id %d).',
                ucfirst($report->type),
                $report->brand->name,
                $report->period_start->toDateString(),
                $report->period_end->toDateString(),
                (int) $report->id,
            ));
        }

        return self::SUCCESS;
    }
}
