<?php

namespace App\Jobs;

use App\Models\Citation;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MentionExtractor;
use App\Services\GeoVis\Analysis\SourceTaxonomy;
use App\Services\GeoVis\Probing\DeepSeekResponsesClient;
use App\Services\GeoVis\Probing\DoubaoArkClient;
use App\Services\GeoVis\Probing\GptResponsesClient;
use App\Services\GeoVis\Probing\ProbeResult;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * One repeat of one prompt-bank prompt via one API provider.
 *
 * Dispatched N× per prompt by `geovis:probe` (and the scheduler): each
 * repeat is a separate `ProbeRun` row — the metrics engine's all-runs base
 * counts runs, not prompts, so repeats are never deduplicated.
 *
 * Lifecycle: create the run `running` with `assistant` SET at creation
 * (via `ProbeRun::assistantForProvider`), probe, then complete the run
 * with answer + sources + mentions in one transaction.
 *
 * FAILED PROBES ARE DATA: a client error / timeout / non-2xx persists the
 * run with status `failed`, `completion_state` `error` and the error
 * message, and the job returns normally — it never throws into a retry
 * loop (`$tries = 1`) and never fabricates an answer. Only programming or
 * configuration errors (unknown provider, Doubao panel) throw.
 *
 * Supported providers: `gpt_responses`, `deepseek_responses`,
 * `doubao_ark_responses` — unlike GEOFlow, GEOVis wires Ark into the
 * repeat job from the start. Doubao web-panel probing (`doubao_panel`)
 * is Phase 7 and is refused with a clear error.
 */
final class ProbeRepeatJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public bool $failOnTimeout = true;

    /** Parser version recorded on Responses-API probe runs. */
    public const PARSER_VERSION = 'responses-v1';

    /** @var list<string> */
    public const SUPPORTED_PROVIDERS = [
        ProbeRun::PROVIDER_GPT_RESPONSES,
        ProbeRun::PROVIDER_DEEPSEEK_RESPONSES,
        ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES,
    ];

    public function __construct(
        public readonly int $promptId,
        public readonly string $providerType,
        public readonly int $repeatIndex = 1,
        public readonly ?string $accountCohort = null,
        public readonly ?string $deviceProfile = null,
    ) {}

    public function handle(
        GptResponsesClient $gpt,
        DeepSeekResponsesClient $deepseek,
        DoubaoArkClient $ark,
        MentionExtractor $extractor,
        SourceTaxonomy $taxonomy,
    ): void {
        $prompt = Prompt::query()->with('brand')->find($this->promptId);
        if (! $prompt instanceof Prompt) {
            Log::warning('geovis_probe_prompt_missing', ['prompt_id' => $this->promptId]);

            return;
        }

        if ($this->providerType === 'doubao_panel') {
            throw new InvalidArgumentException(
                'Doubao web-panel probing is Phase 7 (gated on the M2 schema freeze) and is not available yet; supported providers are gpt_responses, deepseek_responses and doubao_ark_responses.'
            );
        }
        if (! in_array($this->providerType, self::SUPPORTED_PROVIDERS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported provider for repeat probing: %s. Supported providers are gpt_responses, deepseek_responses and doubao_ark_responses.',
                $this->providerType,
            ));
        }

        $assistant = ProbeRun::assistantForProvider($this->providerType);
        if ($assistant === null) {
            throw new InvalidArgumentException(sprintf(
                'Provider %s has no assistant mapping; cannot probe it.',
                $this->providerType,
            ));
        }

        $client = match ($this->providerType) {
            ProbeRun::PROVIDER_GPT_RESPONSES => $gpt,
            ProbeRun::PROVIDER_DEEPSEEK_RESPONSES => $deepseek,
            ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES => $ark,
        };

        $run = ProbeRun::query()->create([
            'keyword' => mb_substr($prompt->canonical_text, 0, 255),
            'provider_type' => $this->providerType,
            'provider_key' => $client::PROVIDER_KEY,
            'assistant' => $assistant,
            'prompt_id' => (int) $prompt->id,
            'account_cohort' => $this->accountCohort,
            'device_profile' => $this->deviceProfile ?? 'api',
            'parser_version' => self::PARSER_VERSION,
            'status' => ProbeRun::STATUS_RUNNING,
            'locale' => $prompt->language === 'zh' ? 'zh_CN' : 'en_US',
            'started_at' => now(),
        ]);

        try {
            $result = $client->answerWithWebSearch($prompt->canonical_text, [
                'repeat_index' => $this->repeatIndex,
            ]);
        } catch (Throwable $exception) {
            // A failed probe is a recorded outcome, not a job failure: do
            // not rethrow (no retry loop would re-probe).
            $this->failRun($run, $exception);

            return;
        }

        DB::transaction(function () use ($run, $result, $extractor, $taxonomy): void {
            $this->completeRun($run, $result, $taxonomy);
            $extractor->extractForRun($run->fresh() ?? $run);
            DetectCompetitorsJob::enqueue($run->fresh());
        });
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('geovis_probe_repeat_job_failed', [
            'prompt_id' => $this->promptId,
            'provider_type' => $this->providerType,
            'repeat_index' => $this->repeatIndex,
            'exception_type' => $exception ? $exception::class : null,
        ]);
    }

    private function completeRun(ProbeRun $run, ProbeResult $result, SourceTaxonomy $taxonomy): void
    {
        $metadata = $result->metadata;
        $metadata['repeat_index'] = $this->repeatIndex;

        $run->update([
            'provider_key' => $result->providerKey ?? $run->provider_key,
            'model_id' => $result->modelId ?? $run->model_id,
            'status' => ProbeRun::STATUS_COMPLETED,
            'completion_state' => 'complete',
            'answer_text' => $result->answerText !== '' ? $result->answerText : null,
            'latency_ms' => $result->latencyMs,
            'usage_json' => $result->usage !== [] ? $result->usage : null,
            'analysis_json' => $metadata !== [] ? $metadata : null,
            'raw_request_json' => $result->rawRequest !== [] ? $result->rawRequest : null,
            'raw_response_json' => $result->rawResponse !== [] ? $result->rawResponse : null,
            'error_message' => null,
            'completed_at' => now(),
        ]);

        Citation::query()->where('probe_run_id', (int) $run->id)->delete();
        foreach ($result->sources as $source) {
            [$sourceClass, $sourcePlatform] = $taxonomy->classify($source->url, $source->title);
            Citation::query()->create(array_replace(
                ['probe_run_id' => (int) $run->id],
                $source->toDatabaseAttributes(),
                [
                    // toDatabaseAttributes() already sets position = rank - 1.
                    'source_class' => $sourceClass,
                    'source_platform' => $sourcePlatform,
                    // Python parity: full confidence only with a URL (the
                    // normalizer falls back a missing title to the domain).
                    'confidence' => $source->url !== null && $source->url !== '' ? 1.0 : 0.5,
                    'failure_reason' => $source->url === null || $source->url === ''
                        ? 'annotation missing url'
                        : null,
                ],
            ));
        }
    }

    private function failRun(ProbeRun $run, Throwable $exception): void
    {
        // error_message is TEXT, but cap the stored detail: provider error
        // bodies can be large and the message is diagnostic, not the raw
        // capture (there is no response to store for a failed probe).
        $message = trim($exception->getMessage());
        if ($message === '') {
            $message = $exception::class;
        }
        if (mb_strlen($message) > 2000) {
            $message = mb_substr($message, 0, 2000).'…';
        }

        $run->update([
            'status' => ProbeRun::STATUS_FAILED,
            'completion_state' => 'error',
            'error_message' => $message,
            'completed_at' => now(),
        ]);
    }
}
