<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ResolvesBrandMetrics;
use App\Http\Controllers\Controller as BaseController;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Shared helpers for the v1 API: the per-assistant 400 guard, the
 * sampling-base guard, the prompt-id resolver, and the run payload —
 * ported from GEOFlow's `AiVisibilityAnalysisController` (fork-authored,
 * Haodi-owned) and adapted to GEOVis's brand-scoped routes and models.
 *
 * Invariants (enforced here, tested in `ApiV1Test`):
 * - Every endpoint that takes an `assistant` param returns HTTP 400 on a
 *   missing/invalid assistant — never a blended cross-assistant response.
 * - `channel` (optional, `api` | `web`) scopes the sample to one
 *   collection channel; absent means pooled (backwards compatible),
 *   invalid means 400. Ark results and doubao.com results are never
 *   blended without the caller asking for the pooled view.
 * - `base=all_runs|per_day` (default `all_runs`); invalid base → 400.
 *   Every metric response states its `n` and `base`.
 * - `market` (optional, ISO country code or `all`) restricts the sample
 *   to one market's prompts via `Sample`'s prompt-id filter; a market
 *   with no prompts yields an empty sample (n = 0), never the unfiltered
 *   sample.
 * - Thin controllers: validate → call the engine / models → JSON. No
 *   business logic lives here.
 */
abstract class Controller extends BaseController
{
    use ResolvesBrandMetrics;

    /**
     * The per-assistant 400 guard: missing or invalid `assistant` → a JSON
     * 400, never a blended response and never a silent fallback.
     *
     * @return string|JsonResponse the validated assistant, or the 400 response
     */
    protected function requireAssistant(Request $request): string|JsonResponse
    {
        $assistant = $request->input('assistant');
        if ($assistant === null || trim((string) $assistant) === '') {
            return response()->json([
                'detail' => "Missing required param 'assistant' (gpt | doubao | deepseek). Metrics are never blended across assistants.",
            ], 400);
        }

        $value = strtolower(trim((string) $assistant));
        if (! in_array($value, ProbeRun::ASSISTANTS, true)) {
            return response()->json([
                'detail' => "Invalid assistant '{$assistant}'; expected one of gpt, doubao, deepseek.",
            ], 400);
        }

        return $value;
    }

    /**
     * The optional `channel` filter: absent/blank → null (pooled across
     * channels, backwards compatible); invalid → a JSON 400, never a
     * silently pooled response.
     *
     * @return string|null|JsonResponse the validated channel, null for pooled, or the 400 response
     */
    protected function requireChannel(Request $request): string|JsonResponse|null
    {
        $channel = $request->input('channel');
        if ($channel === null || trim((string) $channel) === '') {
            return null;
        }

        $value = strtolower(trim((string) $channel));
        if (! in_array($value, ProbeRun::CHANNELS, true)) {
            return response()->json([
                'detail' => "Invalid channel '{$channel}'; expected one of api, web.",
            ], 400);
        }

        return $value;
    }

    /**
     * @return string|JsonResponse the validated sampling base, or the 400 response
     */
    protected function requireBase(Request $request): string|JsonResponse
    {
        $base = strtolower(trim((string) $request->query('base', MetricsService::BASE_ALL_RUNS)));
        if (! in_array($base, [MetricsService::BASE_ALL_RUNS, MetricsService::BASE_PER_DAY], true)) {
            return response()->json([
                'detail' => "Invalid sampling base '{$base}'; expected 'all_runs' or 'per_day'.",
            ], 400);
        }

        return $base;
    }

    /**
     * Resolve the optional `market` filter to a prompt-id list for
     * `Sample`. Returns `[label, promptIds]`: the label is `all` or the
     * uppercased country code; the ids are null (no filter) or the
     * brand's prompt ids for that market. A market with no prompts
     * resolves to `[-1]` — an empty sample — because `Sample` treats an
     * empty list as "no filter", which would silently return unfiltered
     * metrics for a market that has no data.
     *
     * @return array{0: string, 1: list<int>|null}|JsonResponse
     */
    protected function requireMarket(Request $request, Brand $brand): array|JsonResponse
    {
        $market = $request->query('market');
        if ($market === null || trim((string) $market) === '' || strtolower(trim((string) $market)) === 'all') {
            return ['all', null];
        }

        $code = strtoupper(trim((string) $market));
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            return response()->json([
                'detail' => "Invalid market '{$market}'; expected 'all' or a 2-letter country code.",
            ], 400);
        }

        $promptIds = $brand->prompts()->where('country', $code)->pluck('id')->all();

        return [$code, $promptIds !== [] ? $promptIds : [-1]];
    }

    /**
     * Resolve a `prompt_id` filter value to a prompt-bank row id. Accepts
     * the prompt uuid (what `/prompts` returns) or a numeric row id. A
     * malformed value resolves to null (matches nothing) — it must never
     * reach a `uuid = ...` comparison, which Postgres rejects outright.
     */
    protected function resolvePromptId(string $value): ?int
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        if (! Str::isUuid($value)) {
            return null;
        }

        return Prompt::query()->where('uuid', $value)->value('id');
    }

    /**
     * One run as the API presents it (shared by `/runs`, the `probe_run`
     * block of `/answers/{id}`, and the export). `answer_id` is the run's
     * own uuid when it has an answer, null otherwise — answers are folded
     * into runs in Laravel. `prompt_id` is the prompt-bank row's uuid.
     *
     * @return array<string, mixed>
     */
    protected function runPayload(ProbeRun $run): array
    {
        $prompt = $run->prompt;

        return [
            'id' => $run->uuid,
            'uuid' => $run->uuid,
            'assistant' => $run->assistant,
            'channel' => $run->channel,
            'provider_type' => $run->provider_type,
            'status' => $run->status,
            'keyword' => $run->keyword,
            'model' => $run->model_id,
            'prompt_id' => $prompt?->uuid,
            'prompt_text' => $prompt?->canonical_text,
            'intent_class' => $prompt?->intent_class,
            'account_cohort' => $run->account_cohort,
            'completion_state' => $run->completion_state,
            'parser_version' => $run->parser_version,
            'started_at' => $run->started_at?->toDateTimeString(),
            'completed_at' => $run->completed_at?->toDateTimeString(),
            'created_at' => $run->created_at?->toDateTimeString(),
            'answer_id' => $run->answer_text !== null ? $run->uuid : null,
        ];
    }
}
