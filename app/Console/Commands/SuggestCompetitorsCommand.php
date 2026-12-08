<?php

namespace App\Console\Commands;

use App\Models\Brand;
use App\Services\GeoVis\Competitors\CompetitorSuggestionService;
use Illuminate\Console\Command;

/**
 * Refresh the competitor suggestion set from detection rows (P6):
 * brands named in the project's own monitored answers surface as
 * `suggested` (top 20 by 30-day mentions) for the user to accept.
 *
 * A refresh never creates a `tracked` row — the tracked set only grows
 * through an explicit user accept or manual add. `--brand=` limits the
 * refresh to one brand (id or name); without it, every brand refreshes.
 */
class SuggestCompetitorsCommand extends Command
{
    protected $signature = 'geovis:suggest-competitors
                            {--brand= : Brand id or name (default: all brands)}';

    protected $description = 'Refresh suggested competitors from detected brands in monitored answers (top 20 by 30-day mentions)';

    public function handle(CompetitorSuggestionService $suggestions): int
    {
        $days = (int) config('geovis.competitors.suggestion_window_days', CompetitorSuggestionService::WINDOW_DAYS);
        $limit = (int) config('geovis.competitors.suggestion_top_n', CompetitorSuggestionService::TOP_N);

        $identifier = trim((string) ($this->option('brand') ?? ''));
        if ($identifier !== '') {
            $brand = is_numeric($identifier)
                ? Brand::query()->find((int) $identifier)
                : Brand::query()->where('name', $identifier)->first();
            if (! $brand instanceof Brand) {
                $this->error(sprintf('Brand not found: %s.', $identifier));

                return self::FAILURE;
            }
            $results = [$suggestions->refresh($brand, $days, $limit)];
        } else {
            $results = $suggestions->refreshAll($days, $limit);
        }

        foreach ($results as $result) {
            $this->info(sprintf(
                'Suggestions for %s: %d names detected in the last %d days, %d new suggestions, %d refreshed.',
                $result['brand'],
                $result['detected_names'],
                $result['window_days'],
                count($result['created']),
                $result['refreshed'],
            ));
            foreach ($result['created'] as $name) {
                $this->line("  suggested: {$name}");
            }
        }

        return self::SUCCESS;
    }
}
