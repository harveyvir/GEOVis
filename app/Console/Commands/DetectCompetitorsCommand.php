<?php

namespace App\Console\Commands;

use App\Jobs\DetectCompetitorsJob;
use App\Services\GeoVis\Competitors\CompetitorDetectionService;
use Illuminate\Console\Command;
use Throwable;

/**
 * LLM competitor detection over completed probe runs (P6).
 *
 * By default it dispatches one `DetectCompetitorsJob` per pending run
 * (up to --limit). `--run-id=` detects a single run synchronously;
 * `--sync` runs the whole batch in-process instead of queueing it.
 *
 * Detection requires a live OpenAI or DeepSeek key: the command
 * fails upfront with a clear error when none is configured — there is
 * no fixture-mode detection, so a keyless run must never look like it
 * succeeded.
 */
class DetectCompetitorsCommand extends Command
{
    protected $signature = 'geovis:detect-competitors
                            {--limit= : Max pending runs to process (default: geovis.competitors.detection_limit)}
                            {--run-id= : Detect competitors for a single probe run (by row id)}
                            {--sync : Run detection synchronously instead of dispatching jobs}';

    protected $description = 'Detect competitor brands named in completed probe answers (LLM extraction, literal-occurrence guard)';

    public function handle(CompetitorDetectionService $detection): int
    {
        if (! filled(config('geovis.providers.gpt.api_key')) && ! filled(config('geovis.providers.deepseek.api_key'))) {
            $this->error('Competitor detection needs a live LLM key: set OPENAI_API_KEY or DEEPSEEK_API_KEY in .env or on Accounts.');

            return self::FAILURE;
        }

        $runId = $this->option('run-id');
        if ($runId !== null) {
            return $this->detectOne($detection, (int) $runId);
        }

        $limit = $this->option('limit') !== null
            ? (int) $this->option('limit')
            : (int) config('geovis.competitors.detection_limit', CompetitorDetectionService::DEFAULT_LIMIT);

        if ((bool) $this->option('sync')) {
            try {
                $result = $detection->detect($limit);
            } catch (Throwable $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info(sprintf(
                'Competitor detection complete: %d runs processed, %d names discovered.',
                $result['processed'],
                count($result['discovered']),
            ));

            return self::SUCCESS;
        }

        $runIds = $detection->pendingRunIds($limit);
        foreach ($runIds as $id) {
            DetectCompetitorsJob::dispatch($id);
        }
        $this->info(sprintf('Competitor detection queued: %d runs.', count($runIds)));

        return self::SUCCESS;
    }

    private function detectOne(CompetitorDetectionService $detection, int $runId): int
    {
        try {
            $names = $detection->detectRun($runId);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Competitor detection for run %d: %s.',
            $runId,
            $names !== [] ? implode(', ', $names) : 'no brands detected',
        ));

        return self::SUCCESS;
    }
}
