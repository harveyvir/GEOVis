<?php

namespace App\Jobs;

use App\Models\ProbeRun;
use App\Services\GeoVis\Competitors\CompetitorDetectionService;
use App\Services\GeoVis\Competitors\CompetitorSuggestionService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Competitor detection for a completed answer, queued after collection
 * or explicitly by the saved-answer retry action/CLI.
 *
 * `$tries = 1` by design: a failed detection leaves the run's
 * `competitor_detection_at` unset, so the user can retry without
 * recollecting the answer. Detection
 * needs a live LLM key; without one the service throws a clear error
 * and this job fails loudly (never a fabricated detection).
 */
final class DetectCompetitorsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 1200;

    public function __construct(public readonly int $runId) {}

    public function uniqueId(): string
    {
        return (string) $this->runId;
    }

    /** Queue analysis after persistence; a dispatch failure must not lose the answer. */
    public static function enqueue(ProbeRun $run): void
    {
        if ($run->status !== ProbeRun::STATUS_COMPLETED || ! filled($run->answer_text)
            || ($run->raw_response_json['fixture'] ?? false) === true
            || ($run->analysis_json['fixture'] ?? false) === true) {
            return;
        }
        DB::afterCommit(static function () use ($run): void {
            try {
                self::dispatch((int) $run->id);
            } catch (Throwable $exception) {
                $saved = $run->fresh();
                if ($saved !== null) {
                    $analysis = $saved->analysis_json ?? [];
                    $analysis['discovery_error'] = mb_substr($exception->getMessage(), 0, 2000);
                    $saved->update(['analysis_json' => $analysis]);
                }
                Log::warning('geovis_discovery_dispatch_failed', ['run_id' => $run->id, 'exception_type' => $exception::class]);
            }
        });
    }

    public function handle(CompetitorDetectionService $detection, CompetitorSuggestionService $suggestions): void
    {
        $run = ProbeRun::find($this->runId);
        if ($run === null) {
            return;
        }
        try {
            $detection->detectRun($this->runId);
            if ($brand = $run->prompt?->brand) {
                $suggestions->refresh($brand);
            }
            $run->refresh();
            $analysis = $run->analysis_json ?? [];
            $analysis['discovery_error'] = null;
            $run->update(['analysis_json' => $analysis]);
        } catch (Throwable $exception) {
            $run->refresh();
            $analysis = $run->analysis_json ?? [];
            $analysis['discovery_error'] = mb_substr($exception->getMessage(), 0, 2000);
            $run->update(['analysis_json' => $analysis]);
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('geovis_competitor_detection_job_failed', [
            'run_id' => $this->runId,
            'exception_type' => $exception ? $exception::class : null,
            'message' => $exception?->getMessage(),
        ]);
    }
}
