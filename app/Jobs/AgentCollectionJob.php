<?php

namespace App\Jobs;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\AgentClient;
use App\Services\GeoVis\AgentException;
use App\Services\GeoVis\AgentUnreachableException;
use App\Services\Import\CollectorExporter;
use App\Services\Import\DoubaoExtractionImporter;
use App\Services\Import\DouyinSnapshotImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * One Doubao web collection run, driven through the host agent.
 *
 * The queue job is the only piece that spans both environments: it
 * exports the prompt bank + entities (container), asks the agent to
 * collect + extract + enrich (host), polls the job, then imports the
 * extraction (container). The agent never touches the database and
 * the job never touches a browser.
 *
 * Failed collections are recorded, not swallowed: for every exported
 * prompt with no imported run, the job creates a failed ProbeRun
 * (status `failed`, the agent's reason as `error_message`,
 * `external_id` `agent:{job_id}:{prompt_uuid}`). Those rows are what
 * the accounts page's last-outcome display and the overview's failure
 * banner read. They never pollute the metrics: every rate reads
 * answered (completed) runs only; failed runs count only in `n_runs`,
 * the attempted-runs count — the same as a failed API probe.
 *
 * The poll budget scales with the bank: 10 minutes + 2 minutes per
 * prompt, capped at 60 minutes. On timeout the job asks the agent to
 * cancel, then marks the run failed as "agent timed out". `$tries`
 * stays 1: a retry would re-collect the same prompts.
 */
final class AgentCollectionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** The poll budget caps at 60 minutes, so the worker timeout matches. */
    public int $timeout = 3600;

    public bool $failOnTimeout = true;

    /** Parser version recorded on the failed placeholder runs. */
    public const PARSER_VERSION = 'agent-v1';

    public function __construct(
        public readonly int $brandId,
        public readonly string $accountId,
        public readonly int $limit = 3,
        public readonly ?string $jobId = null,
        public readonly int $pollIntervalSeconds = 10,
        public readonly ?int $pollTimeoutSeconds = null,
    ) {}

    public function handle(
        AgentClient $agent,
        CollectorExporter $exporter,
        DoubaoExtractionImporter $importer,
        DouyinSnapshotImporter $douyinImporter,
    ): void {
        $brand = Brand::query()->find($this->brandId);
        if (! $brand instanceof Brand) {
            Log::warning('geovis_agent_job_brand_missing', ['brand_id' => $this->brandId]);

            return;
        }

        $jobId = $this->jobId ?? (string) Str::uuid();
        $startedAt = now();
        $dataDir = rtrim((string) config('collectors.data_dir'), DIRECTORY_SEPARATOR);
        $jobRelDir = "agent-runs/{$jobId}";
        $promptsRel = "{$jobRelDir}/prompts.jsonl";
        $entitiesRel = "{$jobRelDir}/entities.json";
        $runRelDir = "{$jobRelDir}/runs/{$jobId}";

        try {
            $bank = $exporter->exportPromptBank($brand, $dataDir.'/'.$promptsRel);
            $exporter->exportEntities($brand, $dataDir.'/'.$entitiesRel);
        } catch (Throwable $exception) {
            // No prompt list to record a failure against — log and stop.
            Log::warning('geovis_agent_job_export_failed', [
                'job_id' => $jobId,
                'brand_id' => $this->brandId,
                'account_id' => $this->accountId,
                'error' => $exception->getMessage(),
            ]);

            return;
        }

        $prompts = $this->readPrompts($dataDir.'/'.$promptsRel);

        try {
            $agent->createJob([
                'job_id' => $jobId,
                'account_id' => $this->accountId,
                'run_dir' => $runRelDir,
                'prompts' => $promptsRel,
                'entities' => $entitiesRel,
                'limit' => $this->limit,
            ]);
        } catch (AgentUnreachableException) {
            $this->markFailed($prompts, $jobId, $startedAt,
                'The collection agent is not reachable. It starts automatically when you sign in, if it was set up that way — otherwise see the setup guide in collectors/AGENT.md.');

            return;
        } catch (AgentException $exception) {
            $this->markFailed($prompts, $jobId, $startedAt, $exception->getMessage());

            return;
        }

        $deadline = now()->addSeconds($this->pollTimeoutSeconds($bank['count']));
        $status = [];
        while (true) {
            try {
                $status = $agent->getJob($jobId);
            } catch (AgentUnreachableException) {
                $this->markFailed($prompts, $jobId, $startedAt,
                    'The collection agent stopped responding while the collection was running.', $status);

                return;
            } catch (AgentException $exception) {
                $this->markFailed($prompts, $jobId, $startedAt, $exception->getMessage(), $status);

                return;
            }

            $state = (string) ($status['status'] ?? 'unknown');
            if ($state === 'completed') {
                break;
            }
            if ($state === 'failed') {
                $this->markFailed($prompts, $jobId, $startedAt,
                    (string) ($status['error'] ?? 'Collection failed.'), $status);

                return;
            }
            if ($state === 'cancelled') {
                $this->markFailed($prompts, $jobId, $startedAt, 'Collection was cancelled.', $status);

                return;
            }
            if (now()->greaterThanOrEqualTo($deadline)) {
                try {
                    $agent->cancelJob($jobId);
                } catch (Throwable) {
                    // Best effort: the job is failed regardless.
                }
                $this->markFailed($prompts, $jobId, $startedAt, 'agent timed out', $status);

                return;
            }

            if ($this->pollIntervalSeconds > 0) {
                sleep($this->pollIntervalSeconds);
            }
        }

        $extractionRel = $status['output_dir'] ?? null;
        if (! is_string($extractionRel) || $extractionRel === '') {
            $this->markFailed($prompts, $jobId, $startedAt,
                'The agent finished but reported no extraction directory.', $status);

            return;
        }

        $extractionAbs = $dataDir.'/'.$extractionRel;
        try {
            $counts = $importer->import($extractionAbs, (int) $brand->id, false);
        } catch (Throwable $exception) {
            $this->markFailed($prompts, $jobId, $startedAt,
                'Import failed: '.$exception->getMessage(), $status);

            return;
        }

        // Douyin snapshots, when the agent enriched any cited videos.
        // A Douyin import failure must not fail the Doubao import that
        // already landed — it is a warning, not the job's outcome.
        $douyinRel = $status['douyin_dir'] ?? null;
        if (is_string($douyinRel) && $douyinRel !== '') {
            $snapshots = $dataDir.'/'.$douyinRel.'/snapshots.jsonl';
            if (is_file($snapshots)) {
                try {
                    $douyinImporter->import($snapshots);
                } catch (Throwable $exception) {
                    Log::warning('geovis_agent_job_douyin_import_failed', [
                        'job_id' => $jobId,
                        'brand_id' => $this->brandId,
                        'account_id' => $this->accountId,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }

        Log::info('geovis_agent_job_completed', [
            'job_id' => $jobId,
            'brand_id' => $this->brandId,
            'account_id' => $this->accountId,
            'observations_created' => $counts['observations_created'] ?? 0,
            'observations_failed' => $counts['observations_failed'] ?? 0,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('geovis_agent_job_failed', [
            'brand_id' => $this->brandId,
            'account_id' => $this->accountId,
            'job_id' => $this->jobId,
            'exception_type' => $exception ? $exception::class : null,
        ]);
    }

    private function pollTimeoutSeconds(int $promptCount): int
    {
        if ($this->pollTimeoutSeconds !== null) {
            return max(1, $this->pollTimeoutSeconds);
        }

        return min(600 + 120 * $promptCount, 3600);
    }

    /**
     * The exported bank, as the agent saw it: one row per prompt.
     *
     * @return list<array{uuid: string, text: string}>
     */
    private function readPrompts(string $path): array
    {
        $prompts = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! is_string($row['text'] ?? null)) {
                continue;
            }
            $prompts[] = ['uuid' => $row['id'], 'text' => $row['text']];
        }

        return $prompts;
    }

    /**
     * Record one failed run per exported prompt that has no imported
     * run for this job. Prompts the extraction did cover (read from
     * its observations.jsonl) already have their real runs and are
     * skipped, so a partial collection never double-counts. The
     * external id is unique per (job, prompt), so a re-poll of the
     * same job cannot duplicate the rows.
     *
     * @param  list<array{uuid: string, text: string}>  $prompts
     * @param  array<string, mixed>  $agentStatus
     */
    private function markFailed(array $prompts, string $jobId, Carbon $startedAt, string $reason, array $agentStatus = []): void
    {
        // Only the prompts the agent was asked to collect (the limit)
        // were attempted — the rest of the bank was never touched.
        $prompts = array_slice($prompts, 0, max(1, $this->limit));
        $covered = $this->coveredPromptUuids($agentStatus);
        $reason = $this->truncate($reason, 2000);
        $created = 0;

        foreach ($prompts as $prompt) {
            if (in_array($prompt['uuid'], $covered, true)) {
                continue;
            }

            $promptId = Prompt::query()->where('uuid', $prompt['uuid'])->value('id');
            if ($promptId === null) {
                continue;
            }

            ProbeRun::query()->firstOrCreate(
                ['external_id' => "agent:{$jobId}:{$prompt['uuid']}"],
                [
                    'assistant' => 'doubao',
                    'provider_type' => ProbeRun::PROVIDER_DOUBAO_WEB,
                    'channel' => ProbeRun::CHANNEL_WEB,
                    'account_cohort' => $this->accountId,
                    'prompt_id' => (int) $promptId,
                    'keyword' => mb_substr($prompt['text'], 0, 255),
                    'status' => ProbeRun::STATUS_FAILED,
                    'completion_state' => 'error',
                    'error_message' => $reason,
                    'parser_version' => self::PARSER_VERSION,
                    'analysis_json' => ['agent_job_id' => $jobId],
                    'started_at' => $startedAt,
                    'completed_at' => now(),
                ],
            );
            $created++;
        }

        Log::warning('geovis_agent_job_marked_failed', [
            'job_id' => $jobId,
            'brand_id' => $this->brandId,
            'account_id' => $this->accountId,
            'reason' => $reason,
            'failed_runs' => $created,
        ]);
    }

    /**
     * Prompt UUIDs the extraction already turned into runs (its
     * observations.jsonl carries one prompt_id per row). Empty when
     * there is no extraction — a login failure, for example, leaves
     * no observations behind.
     *
     * @param  array<string, mixed>  $agentStatus
     * @return list<string>
     */
    private function coveredPromptUuids(array $agentStatus): array
    {
        $extractionRel = $agentStatus['output_dir'] ?? null;
        if (! is_string($extractionRel) || $extractionRel === '') {
            return [];
        }

        $observations = rtrim((string) config('collectors.data_dir'), DIRECTORY_SEPARATOR)
            .'/'.$extractionRel.'/observations.jsonl';
        if (! is_file($observations)) {
            return [];
        }

        $covered = [];
        foreach (file($observations, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (is_array($row) && is_string($row['prompt_id'] ?? null)) {
                $covered[] = $row['prompt_id'];
            }
        }

        return array_values(array_unique($covered));
    }

    private function truncate(string $value, int $limit): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'Collection failed.';
        }

        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1).'…' : $value;
    }
}
