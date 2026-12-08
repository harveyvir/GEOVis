<?php

namespace App\Console\Commands;

use App\Models\ProbeSchedule;
use App\Services\GeoVis\Probing\ProbeTrigger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class RunProbeSchedulesCommand extends Command
{
    protected $signature = 'geovis:run-schedules';

    protected $description = 'Dispatch due user-created collection schedules';

    public function handle(ProbeTrigger $trigger): int
    {
        $lock = Cache::lock('geovis:run-schedules', 300);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            foreach (ProbeSchedule::query()->with('brand')->where('enabled', true)->where('next_run_at', '<=', now())->get() as $schedule) {
                try {
                    if (! filled(config("geovis.providers.{$schedule->assistant}.api_key"))
                        || config("geovis.providers.{$schedule->assistant}.fixture")) {
                        throw new RuntimeException(__('Configure a live API key on Accounts before scheduled collection.'));
                    }
                    $trigger->trigger($schedule->brand, $schedule->assistant, [
                        'bank_version' => $schedule->bank_version,
                        'tier' => $schedule->scope,
                        'repeats' => $schedule->repeats,
                    ]);
                    $schedule->last_error = null;
                } catch (Throwable $exception) {
                    $schedule->last_error = mb_substr($exception->getMessage(), 0, 2000);
                    $this->error("Schedule {$schedule->id}: {$schedule->last_error}");
                }
                // Resume after downtime once, without replaying every missed batch.
                $schedule->last_run_at = now();
                $schedule->next_run_at = $schedule->nextOccurrence();
                $schedule->save();
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
