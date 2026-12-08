<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Services\GeoVis\Analysis\AnalysisFeatures;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\PromptStatsService;
use App\Services\GeoVis\Analysis\RecommendationRankExtractor;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The analysis endpoints (`/brands/{brand}/metrics|gaps|sources|prompts|
 * runs|answers/{run}`) — the GEOFlow analysis JSON contracts, ported to
 * GEOVis's brand-scoped REST API v1. Response shapes mirror the GEOFlow
 * admin-web API; the deltas are the brand scope in the path, the
 * `market` filter, and the `domain_board` extension on `/sources`.
 *
 * Answers are folded into runs in Laravel, so answer ids ARE run uuids:
 * `/runs` returns `answer_id` (the run's uuid when it has an answer) and
 * `/answers/{id}` resolves a run by uuid.
 */
class AnalysisController extends Controller
{
    public function __construct(
        private readonly MetricsService $metrics,
        private readonly SourceMetrics $sources,
        private readonly PromptStatsService $promptStats,
        private readonly AnalysisFeatures $features,
    ) {}

    public function metrics(Brand $brand, Request $request): JsonResponse
    {
        $assistant = $this->requireAssistant($request);
        if ($assistant instanceof JsonResponse) {
            return $assistant;
        }
        $base = $this->requireBase($request);
        if ($base instanceof JsonResponse) {
            return $base;
        }
        $market = $this->requireMarket($request, $brand);
        if ($market instanceof JsonResponse) {
            return $market;
        }
        [$marketLabel, $promptIds] = $market;
        $channel = $this->requireChannel($request);
        if ($channel instanceof JsonResponse) {
            return $channel;
        }

        $payload = $this->metrics->computeAll(
            $assistant,
            $brand->name,
            $this->brandCompetitors($brand),
            $this->brandDomains($brand),
            $base,
            $promptIds,
            $channel,
        );
        $payload['market'] = $marketLabel;

        // Flagged-off metrics are ABSENT from the response, never
        // zero-filled: a missing key means "disabled", n = 0 means "no data".
        if (! $this->features->fanoutEnabled()) {
            unset($payload['query_fanout']);
        }
        if (! $this->features->persistenceEnabled()) {
            unset($payload['citation_persistence']);
        }

        return response()->json($payload);
    }

    public function gaps(Brand $brand, Request $request): JsonResponse
    {
        if (! $this->features->gapsEnabled()) {
            return response()->json(['detail' => 'Gap analysis is disabled (GEOVIS_GAPS_ENABLED=false).'], 404);
        }

        $assistant = $this->requireAssistant($request);
        if ($assistant instanceof JsonResponse) {
            return $assistant;
        }

        // Gap analysis is pooled-only in v0.1: a market filter would be
        // silently ignored, so a non-default market is refused outright.
        $market = $request->query('market');
        if ($market !== null && trim((string) $market) !== '' && strtolower(trim((string) $market)) !== 'all') {
            return response()->json([
                'detail' => 'Gap analysis is pooled-only in v0.1; the market filter is not supported here.',
            ], 400);
        }

        // The 4th gap ("recommended but never cited", P6) is merged here,
        // at the API layer only — `gapAnalysis()` itself is the parity-
        // gated port and its output is untouched (see
        // GapAnalysisService::recommendedNeverCited).
        $channel = $this->requireChannel($request);
        if ($channel instanceof JsonResponse) {
            return $channel;
        }

        $payload = $this->metrics->gapAnalysis(
            $assistant,
            $brand->name,
            $this->brandCompetitors($brand),
            $this->brandDomains($brand),
            50,
            $channel,
        );
        $payload['recommended_never_cited'] = $this->metrics->recommendedNeverCited(
            $assistant,
            $this->brandCompetitorRecords($brand),
            $channel,
            $brand->id,
        );

        return response()->json($payload);
    }

    public function sources(Brand $brand, Request $request): JsonResponse
    {
        $assistant = $this->requireAssistant($request);
        if ($assistant instanceof JsonResponse) {
            return $assistant;
        }
        $market = $this->requireMarket($request, $brand);
        if ($market instanceof JsonResponse) {
            return $market;
        }
        [$marketLabel, $promptIds] = $market;
        $channel = $this->requireChannel($request);
        if ($channel instanceof JsonResponse) {
            return $channel;
        }

        $sample = new Sample($assistant, $promptIds, null, $channel, $brand->id);

        return response()->json([
            'assistant' => $assistant,
            'channel' => $channel,
            'market' => $marketLabel,
            'source_mix' => $this->sources->sourceMix($sample),
            'ai_da' => $this->sources->aiDa($sample),
            'domain_board' => $this->sources->domainBoard($sample),
        ]);
    }

    public function prompts(Brand $brand): JsonResponse
    {
        return response()->json($this->promptStats->prompts($brand));
    }

    public function runs(Brand $brand, Request $request): JsonResponse
    {
        $assistant = $request->query('assistant');
        if ($assistant !== null) {
            $assistant = $this->requireAssistant($request);
            if ($assistant instanceof JsonResponse) {
                return $assistant;
            }
        }
        $channel = $this->requireChannel($request);
        if ($channel instanceof JsonResponse) {
            return $channel;
        }

        $query = ProbeRun::query()
            ->with('prompt')
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brand->id));
        if ($assistant !== null) {
            $query->where('assistant', $assistant);
        }
        if ($channel !== null) {
            $query->where('channel', $channel);
        }
        if ($request->query('prompt_id') !== null) {
            $promptId = $this->resolvePromptId((string) $request->query('prompt_id'));
            // An unknown prompt id matches nothing (the prototype's
            // semantics: the filter just filters).
            $query->where('prompt_id', $promptId ?? -1);
        }

        // Clamped, not rejected: limit/offset are dashboard paging knobs,
        // and clamping keeps a stale dashboard working.
        $limit = max(1, min(500, (int) $request->query('limit', 50)));
        $offset = max(0, (int) $request->query('offset', 0));

        $total = (clone $query)->count();
        $runs = $query->orderBy('created_at')->orderBy('id')
            ->limit($limit)->offset($offset)->get();

        return response()->json([
            'runs' => $runs->map(fn (ProbeRun $run): array => $this->runPayload($run))->all(),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
        ]);
    }

    public function answer(Brand $brand, string $id): JsonResponse
    {
        // Reject non-UUID ids before querying: Postgres raises "invalid
        // input syntax for type uuid" on `uuid = '...'` with a malformed
        // value (SQLite silently matches nothing — the two drivers
        // diverge here, so the guard must be explicit).
        if (! Str::isUuid($id)) {
            return response()->json(['detail' => 'Answer not found'], 404);
        }

        $run = ProbeRun::query()
            ->with(['prompt', 'citations', 'mentions'])
            ->where('uuid', $id)
            ->first();

        if (! $run instanceof ProbeRun || $run->prompt === null || (int) $run->prompt->brand_id !== (int) $brand->id) {
            return response()->json(['detail' => 'Answer not found'], 404);
        }

        return response()->json([
            'id' => $run->uuid,
            'probe_run_id' => $run->uuid,
            'full_text' => $run->answer_text,
            'sentiment_status' => 'under_development',
            'recommendation_rank' => (new RecommendationRankExtractor)->extract(
                (string) $run->answer_text, $brand->name, (string) $run->prompt->canonical_text,
            ),
            'parser_version' => $run->parser_version,
            'completion_state' => $run->completion_state,
            'raw_capture_json' => ($run->analysis_json['raw_capture'] ?? null),
            'probe_run' => $this->runPayload($run),
            'citations' => $run->citations
                ->sortBy([['position', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($citation): array => [
                    'id' => $citation->id,
                    'position' => $citation->position,
                    'rank' => $citation->rank,
                    'title' => $citation->title,
                    'url' => $citation->url,
                    'domain' => $citation->domain,
                    'platform_id' => $citation->platform_id,
                    'media_type' => $citation->media_type,
                    'source_class' => $citation->source_class,
                    'source_platform' => $citation->source_platform,
                    'confidence' => $citation->confidence,
                ])
                ->all(),
            'mentions' => $run->mentions
                ->sortBy([['position', 'asc'], ['id', 'asc']])
                ->values()
                ->map(fn ($mention): array => [
                    'id' => $mention->id,
                    'entity' => $mention->entity,
                    'entity_type' => $mention->entity_type,
                    'position' => $mention->position,
                    'linked' => $mention->linked,
                    'sentiment' => null,
                    'claim_text' => $mention->claim_text,
                ])
                ->all(),
        ]);
    }
}
