<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesBrandMetrics;
use App\Jobs\AgentCollectionJob;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\PlatformPost;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\Report;
use App\Models\Setting;
use App\Services\GeoVis\AgentClient;
use App\Services\GeoVis\AgentException;
use App\Services\GeoVis\AgentUnreachableException;
use App\Services\GeoVis\Analysis\AnalysisFeatures;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\PromptStatsService;
use App\Services\GeoVis\Analysis\RecommendationRankExtractor;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use App\Services\GeoVis\Competitors\CompetitorAliasConflictException;
use App\Services\GeoVis\Competitors\CompetitorRegistry;
use App\Services\GeoVis\Onboarding\BrandSetupService;
use App\Services\GeoVis\Probing\ProbeTrigger;
use App\Services\GeoVis\PromptBank\PromptBankService;
use App\Services\GeoVis\ProviderSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * The GEOly-style dashboard (P5 — original implementation, Blade +
 * Tailwind v3; no GEOFlow UI code). Server-rendered from the same
 * services the REST API uses; the interactive parts (assistant
 * switcher, market filter) fetch from `/api/v1` via `dashboard.js` —
 * one contract, two consumers.
 *
 * Every number is per (assistant, channel) pair, side by side, with `n`
 * stated; GEOVis visibility v1 exposes its components and formula. The
 * overview's per-market matrix restricts the sample to one market's
 * prompts (`Sample`'s prompt-id filter); a null prompt country means
 * "assistant default" and falls under "All markets" only.
 *
 * Lost answers are the one exception: they stay per-assistant pooled,
 * because the gaps page they link to is per-assistant — a per-pair
 * count would link to a page whose numbers don't match it. The API
 * `/gaps` endpoint does accept `?channel=`, so the data is available
 * for a future channel-aware gaps page.
 */
class DashboardController extends Controller
{
    use ResolvesBrandMetrics;

    public function __construct(
        private readonly MetricsService $metrics,
        private readonly SourceMetrics $sources,
        private readonly PromptStatsService $promptStats,
        private readonly AnalysisFeatures $features,
        private readonly ProbeTrigger $probeTrigger,
        private readonly CompetitorRegistry $competitorRegistry,
        private readonly AgentClient $agentClient,
        private readonly BrandSetupService $brandSetup,
    ) {}

    /**
     * Overview: per-(assistant, channel) component-metric cards + the
     * per-pair × per-market matrix + gap counts + recent answers.
     * `?brand=` selects the brand; otherwise reuse the remembered selection. With
     * no brand at all, the product has nothing to show — go onboard one.
     */
    public function overview(Request $request): View|RedirectResponse
    {
        $brand = $this->resolveBrand($request);
        if ($brand === null) {
            return redirect()->route('onboarding.create');
        }

        $assistants = ProbeRun::ASSISTANTS;
        $pairs = $this->brandChannelPairs($brand);
        $markets = $this->brandMarkets($brand);
        $competitors = $this->brandCompetitors($brand);
        $domains = $this->brandDomains($brand);

        // All-markets payloads (one computeAll per pair) — the cards
        // and the matrix's "All markets" row read these. Keyed by
        // "assistant:channel", e.g. "doubao:web".
        $metrics = [];
        foreach ($pairs as $pair) {
            $metrics["{$pair['assistant']}:{$pair['channel']}"] = $this->metrics->computeAll(
                $pair['assistant'], $brand->name, $competitors, $domains,
                MetricsService::BASE_ALL_RUNS, null, $pair['channel'],
            );
        }

        // The matrix: one computeAll per (market, pair). Markets
        // with no prompts cannot occur here (the list comes from the
        // prompts themselves), so no [-1] sentinel is needed.
        $matrix = ['all' => $this->matrixRow($metrics)];
        foreach ($markets as $market) {
            $promptIds = $brand->prompts()->where('country', $market)->pluck('id')->all();
            $row = [];
            foreach ($pairs as $pair) {
                $payload = $this->metrics->computeAll(
                    $pair['assistant'], $brand->name, $competitors, $domains,
                    MetricsService::BASE_ALL_RUNS, $promptIds, $pair['channel'],
                );
                $row["{$pair['assistant']}:{$pair['channel']}"] = [
                    'mention_rate' => $payload['mention_rate'],
                    'citation_share' => $payload['citation_share'],
                    'n_answers' => $payload['n_answers'],
                ];
            }
            $matrix[$market] = $row;
        }

        // Lost answers stay per-assistant pooled (see the class
        // docblock): the gaps page they link to is per-assistant.
        $lostAnswers = [];
        if ($this->features->gapsEnabled()) {
            foreach ($assistants as $assistant) {
                $lostAnswers[$assistant] = $this->metrics->gapAnalysis(
                    $assistant, $brand->name, $competitors, $domains,
                )['n_lost_answers'];
            }
        }

        $recentRuns = ProbeRun::query()
            ->with('prompt')
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('dashboard.overview', [
            'brand' => $brand,
            // Non-null only while setup is incomplete (no active bank
            // version) — drives the resume/delete banner.
            'setupState' => $this->brandSetup->state($brand),
            'assistants' => $assistants,
            'webAccounts' => $this->configuredAccountIds(),
            'promptBanks' => $brand->prompts()->select('bank_version')->selectRaw('COUNT(*) as prompt_count')->groupBy('bank_version')->orderByDesc('bank_version')->get(),
            'probeSchedules' => \App\Models\ProbeSchedule::query()->where('brand_id', $brand->id)->orderBy('id')->get(),
            'pairs' => $pairs,
            'markets' => $markets,
            'metrics' => $metrics,
            'matrix' => $matrix,
            'lostAnswers' => $lostAnswers,
            'gapsEnabled' => $this->features->gapsEnabled(),
            'fanoutEnabled' => $this->features->fanoutEnabled(),
            'persistenceEnabled' => $this->features->persistenceEnabled(),
            'recentRuns' => $recentRuns,
            'latestWebFailure' => $this->latestWebFailure(),
            'trackedCompetitors' => $brand->competitors()->where('status', 'tracked')->orderBy('id')->get(),
            'suggestedCompetitors' => $brand->competitors()->where('status', 'suggested')->orderByDesc('mentions_30d')->orderBy('id')->get(),
        ]);
    }

    /**
     * AI Answers: the runs behind the numbers. Filters: `assistant`,
     * `market` (prompt country), `prompt_id` (uuid or row id). Invalid
     * filters are 400s — a drill-down must never silently show the
     * wrong slice.
     */
    public function answers(Brand $brand, Request $request): View
    {
        $assistant = $this->assistantFilter($request);
        $channel = $this->channelFilter($request);
        $market = $this->marketFilter($request);
        $promptId = $request->query('prompt_id') !== null
            ? $this->resolvePromptId((string) $request->query('prompt_id'))
            : null;

        $query = ProbeRun::query()
            ->with(['prompt', 'mentions'])
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text');
        if ($assistant !== null) {
            $query->where('assistant', $assistant);
        }
        if ($channel !== null) {
            $query->where('channel', $channel);
        }
        if ($market !== null) {
            $query->whereHas('prompt', static fn ($q) => $q->where('country', $market));
        }
        if ($request->query('prompt_id') !== null) {
            $query->where('prompt_id', $promptId ?? -1);
        }

        $runs = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(20)
            ->appends($request->query());

        $prompt = $promptId !== null
            ? $brand->prompts()->find($promptId)
            : null;

        return view('dashboard.answers', [
            'brand' => $brand,
            'runs' => $runs,
            'assistant' => $assistant,
            'channel' => $channel,
            'market' => $market,
            'markets' => $this->brandMarkets($brand),
            'prompt' => $prompt,
        ]);
    }

    /**
     * One answer: full text, brands named, brand rank, sentiment,
     * citations.
     */
    public function answer(Brand $brand, string $run): View
    {
        if (! Str::isUuid($run)) {
            abort(404);
        }

        $probeRun = ProbeRun::query()
            ->with(['prompt', 'citations', 'mentions'])
            ->where('uuid', $run)
            ->first();

        if (! $probeRun instanceof ProbeRun || $probeRun->prompt === null || (int) $probeRun->prompt->brand_id !== (int) $brand->id) {
            abort(404);
        }

        $brandLower = mb_strtolower($brand->name);
        $brandMentions = $probeRun->mentions->filter(
            static fn ($mention): bool => mb_strtolower((string) $mention->entity) === $brandLower,
        );
        $firstMentionPosition = $brandMentions->min('position');

        return view('dashboard.answer', [
            'brand' => $brand,
            'run' => $probeRun,
            'firstMentionPosition' => $firstMentionPosition,
            'recommendationRank' => (new RecommendationRankExtractor)->extract(
                (string) $probeRun->answer_text, $brand->name, (string) $probeRun->prompt->canonical_text,
            ),
            'citations' => $probeRun->citations->sortBy([['position', 'asc'], ['id', 'asc']])->values(),
            'mentions' => $probeRun->mentions->sortBy([['position', 'asc'], ['id', 'asc']])->values(),
        ]);
    }

    /**
     * Cited-sources board: domain, type, citations, answers, share.
     * `?assistant=` selects the assistant (default gpt).
     */
    public function sources(Brand $brand, Request $request): View
    {
        $assistant = $this->assistantFilter($request) ?? 'gpt';
        $sample = new Sample($assistant, brandId: $brand->id);

        return view('dashboard.sources', [
            'brand' => $brand,
            'assistant' => $assistant,
            'sourceMix' => $this->sources->sourceMix($sample),
            'aiDa' => $this->sources->aiDa($sample),
            'domainBoard' => $this->sources->domainBoard($sample),
        ]);
    }

    /**
     * Gap lists: the 3 ported gaps (lost answers, topic gaps, source
     * gaps) + the 4th gap, "recommended but never cited" (P6 — merged
     * here at the controller layer, like the API; `gapAnalysis()`
     * itself is the parity-gated port and is untouched).
     */
    public function gaps(Brand $brand, Request $request): View
    {
        $assistant = $this->assistantFilter($request) ?? 'gpt';

        $gaps = $this->features->gapsEnabled()
            ? $this->metrics->gapAnalysis(
                $assistant,
                $brand->name,
                $this->brandCompetitors($brand),
                $this->brandDomains($brand),
            )
            : null;

        return view('dashboard.gaps', [
            'brand' => $brand,
            'assistant' => $assistant,
            'gaps' => $gaps,
            'gapsEnabled' => $this->features->gapsEnabled(),
            'recommendedNeverCited' => $this->features->gapsEnabled()
                ? $this->metrics->recommendedNeverCited($assistant, $this->brandCompetitorRecords($brand), brandId: $brand->id)
                : [],
        ]);
    }

    /**
     * Competitor rail: tracked vs suggested vs removed states. The
     * accept/remove buttons post to the registry actions below (P6) —
     * the same service the API uses, so the two can never drift apart.
     */
    public function competitors(Brand $brand): View
    {
        $runs = ProbeRun::query()->whereHas('prompt', fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)->whereNotNull('answer_text')->get()
            ->filter(fn ($run) => trim((string) $run->answer_text) !== ''
                && ($run->raw_response_json['fixture'] ?? false) !== true && ($run->analysis_json['fixture'] ?? false) !== true);

        return view('dashboard.competitors', [
            'brand' => $brand,
            'tracked' => $brand->competitors()->where('status', 'tracked')->orderBy('id')->get(),
            'suggested' => $brand->competitors()->where('status', 'suggested')->orderByDesc('mentions_30d')->orderBy('id')->get(),
            'removed' => $brand->competitors()->where('status', 'removed')->orderBy('id')->get(),
            'discoveryCompleted' => $runs->filter(fn ($run) => $run->competitor_detection_at !== null && ! filled($run->analysis_json['discovery_error'] ?? null))->count(),
            'discoveryPending' => $runs->filter(fn ($run) => $run->competitor_detection_at === null && ! filled($run->analysis_json['discovery_error'] ?? null))->count(),
            'discoveryErrors' => $runs->filter(fn ($run) => filled($run->analysis_json['discovery_error'] ?? null))->count(),
        ]);
    }

    public function discoverCompetitors(Brand $brand): RedirectResponse
    {
        $runs = ProbeRun::query()->whereHas('prompt', fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)->whereNotNull('answer_text')->get();
        $count = 0;
        foreach ($runs as $run) {
            app(\App\Services\GeoVis\Analysis\MentionExtractor::class)->extractForRun($run);
            if ($run->competitor_detection_at === null && trim((string) $run->answer_text) !== ''
                && ($run->raw_response_json['fixture'] ?? false) !== true && ($run->analysis_json['fixture'] ?? false) !== true) {
                \App\Jobs\DetectCompetitorsJob::enqueue($run);
                $count++;
            }
        }

        return back()->with('competitor_status', __('Known brands refreshed; discovery queued for :count saved answers. No searches are repeated.', ['count' => $count]));
    }

    /**
     * Accept a suggested (or removed) competitor into the tracked set.
     * Same-row re-track — history and spellings come along.
     */
    public function acceptCompetitor(Brand $brand, Competitor $competitor): RedirectResponse
    {
        if ((int) $competitor->brand_id !== (int) $brand->id) {
            abort(404);
        }

        $result = $this->competitorRegistry->accept($brand, $competitor);

        return redirect()->back()->with(
            'competitor_status',
            $result['re_tracked']
                ? __(':name is now tracked.', ['name' => $competitor->name])
                : __(':name was already tracked.', ['name' => $competitor->name]),
        );
    }

    /**
     * Remove a tracked/suggested competitor (reversible via accept).
     */
    public function removeCompetitor(Brand $brand, Competitor $competitor): RedirectResponse
    {
        if ((int) $competitor->brand_id !== (int) $brand->id) {
            abort(404);
        }

        $this->competitorRegistry->remove($brand, $competitor);

        return redirect()->back()->with(
            'competitor_status',
            __(':name was removed from the tracked set. You can re-track it any time.', ['name' => $competitor->name]),
        );
    }

    /**
     * Manual add from the competitors page: name + comma-separated
     * domains/aliases. A name matching a suggested/removed row
     * re-tracks it instead of minting a duplicate.
     */
    public function addCompetitor(Brand $brand, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'domains' => ['nullable', 'string'],
            'aliases' => ['nullable', 'string'],
        ]);

        try {
            $result = $this->competitorRegistry->add(
                $brand,
                $validated['name'],
                $this->splitList($validated['domains'] ?? ''),
                $this->splitList($validated['aliases'] ?? ''),
            );
        } catch (CompetitorAliasConflictException $exception) {
            return redirect()->back()->with('competitor_error', $exception->getMessage());
        }

        return redirect()->back()->with(
            'competitor_status',
            $result['created']
                ? __(':name was added to the tracked set.', ['name' => $validated['name']])
                : __(':name was re-tracked (its history and spellings were kept).', ['name' => $validated['name']]),
        );
    }

    /**
     * Scheduled reports (P6): the latest report, or `?report=` for a
     * specific one, plus the report list. With no reports yet the page
     * says so honestly — reports are generated by the schedule (or
     * `geovis:reports:generate`).
     */
    public function reports(Brand $brand, Request $request): View
    {
        $reports = $brand->reports()
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $reportId = $request->query('report');
        if ($reportId !== null) {
            $report = $brand->reports()->find($reportId);
            if (! $report instanceof Report) {
                abort(404);
            }
        } else {
            $report = $reports->first();
        }

        return view('dashboard.reports', [
            'brand' => $brand,
            'report' => $report,
            'reports' => $reports,
        ]);
    }

    /**
     * Prompt performance table (per-prompt stats from the API's service).
     */
    public function prompts(Brand $brand, PromptBankService $bank): View
    {
        $stats = $this->promptStats->prompts($brand);
        $topicIds = $brand->prompts()->pluck('topic_id', 'uuid')->all();
        $frozen = array_fill_keys($brand->prompts()->whereHas('probeRuns')->pluck('uuid')->all(), true);
        foreach ($stats['prompts'] as &$row) {
            // Protect every stored run, including legacy/unmapped providers
            // that are absent from the per-assistant counts.
            $row['has_runs'] = isset($frozen[$row['id']]);
            // The stats row carries the topic name only; the edit form
            // needs the id to pre-select it.
            $row['topic_id'] = $topicIds[$row['id']] ?? null;
        }
        unset($row);

        return view('dashboard.prompts', [
            'brand' => $brand,
            'stats' => $stats,
            'topics' => $brand->topics()->orderBy('name')->get(['id', 'name']),
            'languages' => $bank->languagesForBrand($brand),
        ]);
    }

    /**
     * Account status: collection health plus provider tokens — one place
     * to answer "can we collect right now". A challenged Doubao/Douyin
     * session is resolved in the browser; provider tokens are set in
     * `.env` or saved on this page (environment wins). Status rows read
     * from rows the collectors already wrote; there is no accounts
     * table — the only new table here is `settings`, for the tokens.
     *
     * Doubao web rows: configured accounts (one per CDP port in
     * `collectors.cdp_ports.doubao`, account-0..N) merged with any
     * `account_cohort` seen on imported web runs. Status comes ONLY
     * from the last run's outcome — never from age, because panel
     * cadence varies. A dead Doubao session leaves no failed run
     * behind (the collector raises before recording an observation),
     * so it shows up as a stale last-seen time, not as a failure row.
     * Login/challenge is not a structured field on imported Doubao
     * runs — the stored reason is the observation status + answer
     * state — so the view shows that instead.
     */
    public function accounts(): View
    {
        $since = now()->subDays(7);

        // --- Doubao web accounts ----------------------------------
        $configured = $this->configuredAccountIds();
        $observed = ProbeRun::query()
            ->where('channel', ProbeRun::CHANNEL_WEB)
            ->whereNotNull('account_cohort')
            ->distinct()
            ->pluck('account_cohort')
            ->all();
        $accountIds = array_values(array_unique(array_merge($configured, $observed)));
        sort($accountIds, SORT_NATURAL);

        $doubao = [];
        foreach ($accountIds as $accountId) {
            $lastRun = ProbeRun::query()
                ->with('prompt.brand')
                ->where('channel', ProbeRun::CHANNEL_WEB)
                ->where('account_cohort', $accountId)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $counts = ProbeRun::query()
                ->where('channel', ProbeRun::CHANNEL_WEB)
                ->where('account_cohort', $accountId)
                ->where('created_at', '>=', $since)
                ->selectRaw('status, count(*) as n')
                ->groupBy('status')
                ->pluck('n', 'status')
                ->all();

            $captureState = $lastRun !== null && is_array($lastRun->analysis_json['reference_summary'] ?? null)
                ? ($lastRun->analysis_json['reference_summary']['capture_state'] ?? null)
                : null;

            $doubao[] = [
                'account' => $accountId,
                'configured' => in_array($accountId, $configured, true),
                'status' => $this->doubaoAccountStatus($lastRun, $captureState),
                'reason' => $this->doubaoAccountReason($lastRun, $captureState),
                // Login failure is matched on the collector's own
                // message — a heuristic, not a structured state: the
                // collector's pre-collect login check raises before any
                // observation is recorded, so a dead session leaves no
                // other trace on the run. The panel uses it only to
                // offer "Open browser to continue" next to the failure.
                'login_failed' => $lastRun !== null
                    && $lastRun->status === ProbeRun::STATUS_FAILED
                    && str_contains((string) $lastRun->error_message, 'log in with this same profile first'),
                'last_run_at' => $lastRun !== null ? ($lastRun->completed_at ?? $lastRun->created_at) : null,
                'last_outcome' => $lastRun?->status,
                'capture_state' => $captureState,
                'brand' => $lastRun?->prompt?->brand?->name,
                'brand_id' => $lastRun?->prompt?->brand?->id,
                'completed_7d' => (int) ($counts[ProbeRun::STATUS_COMPLETED] ?? 0),
                'failed_7d' => (int) ($counts[ProbeRun::STATUS_FAILED] ?? 0),
            ];
        }

        // --- Douyin session ---------------------------------------
        $latestPost = PlatformPost::query()
            ->where('platform', 'douyin')
            ->orderByRaw('COALESCE(captured_at, created_at) DESC')
            ->orderByDesc('id')
            ->first();
        $stateCounts = PlatformPost::query()
            ->where('platform', 'douyin')
            ->whereRaw('COALESCE(captured_at, created_at) >= ?', [$since])
            ->selectRaw('state, count(*) as n')
            ->groupBy('state')
            ->pluck('n', 'state')
            ->all();
        ksort($stateCounts);

        $douyin = [
            'status' => $latestPost === null
                ? 'never_run'
                : (in_array($latestPost->state, ['challenge', 'login_required', 'failed', 'unavailable', 'unsupported'], true) ? 'needs_attention' : 'healthy'),
            'reason' => match ($latestPost?->state) {
                'challenge' => __('Most recent snapshot hit a verification challenge — resolve it in the browser.'),
                'login_required' => __('Most recent snapshot needs login — log in through the browser.'),
                'failed' => __('Most recent snapshot failed: :error', ['error' => Str::limit(explode("\n", (string) ($latestPost->metadata_json['meta_data']['error'] ?? __('unknown error')))[0], 240)]),
                'unavailable', 'unsupported' => __('Most recent snapshot did not expose supported metadata.'),
                null => $latestPost === null ? __('No snapshots imported yet.') : null,
                default => null,
            },
            'last_snapshot_at' => $latestPost?->captured_at ?? $latestPost?->created_at,
            'last_state' => $latestPost?->state,
            'state_counts_7d' => $stateCounts,
            'cdp_port' => config('collectors.cdp_ports.douyin'),
        ];

        // --- API channels -----------------------------------------
        $api = [];
        foreach (ProbeRun::ASSISTANTS as $assistant) {
            $lastRun = ProbeRun::query()
                ->where('channel', ProbeRun::CHANNEL_API)
                ->where('assistant', $assistant)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $api[] = [
                'assistant' => $assistant,
                'label' => (string) (config("geovis.assistants.{$assistant}.label") ?? ucfirst($assistant)),
                'status' => $lastRun === null ? 'never_run' : match ($lastRun->status) {
                    ProbeRun::STATUS_COMPLETED => 'healthy',
                    ProbeRun::STATUS_FAILED => 'needs_attention',
                    default => 'running',
                },
                'last_run_at' => $lastRun !== null ? ($lastRun->completed_at ?? $lastRun->created_at) : null,
                'last_outcome' => $lastRun?->status,
                'error' => $lastRun?->error_message !== null
                    ? Str::limit($lastRun->error_message, 120)
                    : null,
            ];
        }

        return view('dashboard.accounts', [
            'agent' => $this->agentStatus(),
            'agentAccounts' => $this->configuredAccountIds(),
            'brands' => Brand::query()->orderBy('id')->get(),
            'doubao' => $doubao,
            'douyin' => $douyin,
            'api' => $api,
            'tokens' => $this->providerTokens(),
        ]);
    }

    /**
     * The host agent's status for the accounts page: online/offline
     * plus the job currently running, if any. Offline is a
     * plain-language reason — it never promises a restart fixes it
     * (the agent only auto-starts when the launcher was installed;
     * see collectors/AGENT.md), and never shows a command.
     *
     * @return array{online: bool, reason: string|null, version: string|null, current_job: array|null}
     */
    private function agentStatus(): array
    {
        $health = $this->agentClient->health();

        if ($health === null) {
            return [
                'online' => false,
                'reason' => __('The collection agent is not running right now. It starts automatically when you sign in, if it was set up that way — otherwise see the setup guide in collectors/AGENT.md. If it keeps happening, the agent may need to be reinstalled.'),
                'version' => null,
                'current_job' => null,
            ];
        }

        $current = $health['current_job'] ?? null;

        return [
            'online' => true,
            'reason' => null,
            'version' => is_string($health['version'] ?? null) ? $health['version'] : null,
            'current_job' => is_array($current) ? $current : null,
        ];
    }

    /**
     * Account ids the app configures for Doubao web collection — one
     * per CDP port in `collectors.cdp_ports.doubao` (account-0..N).
     * The agent's own config must agree (same ids, same ports).
     *
     * @return list<string>
     */
    private function configuredAccountIds(): array
    {
        $ids = [];
        foreach (config('collectors.cdp_ports.doubao', []) as $index => $port) {
            $ids[] = 'account-'.$index;
        }

        return $ids;
    }

    /**
     * Start a Doubao web collection through the host agent: one
     * collection run for a brand + account + prompt limit. The agent
     * is checked first — offline or busy means no dispatch, just a
     * plain-language error. The job itself (AgentCollectionJob)
     * exports, polls, and imports; this action only starts it.
     */
    public function runAgentCollection(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'brand_id' => ['required', 'integer', 'exists:brands,id'],
            'account_id' => ['required', 'string', 'in:'.implode(',', $this->configuredAccountIds())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $error = $this->agentCollectionError();
        if ($error !== null) {
            return redirect()->route('dashboard.accounts')->with('agent_error', $error);
        }

        $brand = Brand::query()->findOrFail((int) $validated['brand_id']);
        $limit = (int) ($validated['limit'] ?? 3);

        AgentCollectionJob::dispatch((int) $brand->id, (string) $validated['account_id'], $limit);

        return redirect()->route('dashboard.accounts')->with(
            'agent_status',
            __('Collection started for :account — :brand, :count prompt(s). Results appear on this page as the job runs.', [
                'account' => $validated['account_id'],
                'brand' => $brand->name,
                'count' => $limit,
            ]),
        );
    }

    /**
     * Why a Doubao web collection cannot start right now, or null when
     * the agent is online and idle. Shared by Accounts → Run now and
     * the overview probe form's Doubao web option.
     */
    private function agentCollectionError(): ?string
    {
        $health = $this->agentClient->health();
        if ($health === null) {
            return __('The collection agent is not running right now, so the collection was not started. It starts automatically when you sign in, if it was set up that way — otherwise see the setup guide in collectors/AGENT.md.');
        }

        $current = $health['current_job'] ?? null;
        if (is_array($current)) {
            return __('A collection is already running (:account, started :started). Wait for it to finish before starting another.', [
                'account' => $current['account_id'] ?? __('unknown account'),
                'started' => $current['started_at'] ?? __('recently'),
            ]);
        }

        return null;
    }

    /**
     * Open the browser for a Doubao account (Connect Doubao / Open
     * browser to continue). The agent opens Chrome with the account's
     * profile — the user logs in or clears the challenge in that
     * window, and collection later attaches to the same browser.
     * Works as a normal form post (redirect + flash) or as JSON for
     * the accounts page's polling script.
     */
    public function openBrowser(string $account, Request $request): RedirectResponse|JsonResponse
    {
        if (! in_array($account, $this->configuredAccountIds(), true)) {
            abort(404);
        }

        try {
            $result = $this->agentClient->openBrowser($account);
        } catch (AgentUnreachableException) {
            return $this->openBrowserFailure(
                $request,
                __('The collection agent is not running right now, so the browser could not be opened. It starts automatically when you sign in, if it was set up that way — otherwise see the setup guide in collectors/AGENT.md.')
            );
        } catch (AgentException $exception) {
            return $this->openBrowserFailure($request, $this->openBrowserErrorMessage($exception->getMessage()));
        }

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        $message = ($result['already_running'] ?? false)
            ? __('The browser for :account is already open — log into Doubao there if you have not already.', ['account' => $account])
            : __('The browser for :account is open — log into Doubao there, then come back here. The session status updates on its own.', ['account' => $account]);

        return redirect()->route('dashboard.accounts')->with('agent_status', $message);
    }

    private function openBrowserFailure(Request $request, string $message): RedirectResponse|JsonResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => $message], 502);
        }

        return redirect()->route('dashboard.accounts')->with('agent_error', $message);
    }

    /**
     * The agent's own error, in plain language. The collector's
     * messages name environment variables (CHROME_PATH) — the panel
     * never shows a command, so those are translated here; anything
     * else is shown as the agent reported it.
     */
    private function openBrowserErrorMessage(string $reason): string
    {
        if (str_contains($reason, 'Chrome not found')) {
            return __('Chrome could not be found on this machine, so the browser could not be opened.');
        }

        if (str_contains($reason, 'Chrome CDP did not start')) {
            return __('The browser opened, but GEOVis could not connect to it. Close the Chrome window for this account, then try Connect again.');
        }

        return $reason;
    }

    /**
     * Session state for one Doubao account, for the accounts page's
     * polling script. `known` is false when the agent is down, the
     * check failed, or the check could not tell (a collection is
     * running, or the browser is not running) — the page shows
     * Unknown then, not Not connected.
     */
    public function accountSession(string $account): JsonResponse
    {
        if (! in_array($account, $this->configuredAccountIds(), true)) {
            abort(404);
        }

        $session = $this->agentClient->session($account);

        return response()->json([
            'account_id' => $account,
            'known' => $session !== null && ($session['connected'] ?? null) !== null,
            'connected' => (bool) ($session['connected'] ?? false),
            'reason' => is_string($session['reason'] ?? null) ? $session['reason'] : null,
            'browser_running' => (bool) ($session['browser_running'] ?? false),
        ]);
    }

    /**
     * The latest Doubao web failure, for the overview banner — but
     * only when the most recent web collection is the failed one. A
     * newer completed run means the failure is already superseded
     * and the banner stays hidden.
     */
    private function latestWebFailure(): ?ProbeRun
    {
        $latest = ProbeRun::query()
            ->where('channel', ProbeRun::CHANNEL_WEB)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $latest !== null && $latest->status === ProbeRun::STATUS_FAILED ? $latest : null;
    }

    /**
     * The provider-token rows for the accounts page: one per assistant,
     * in assistant order. A stored key's value is never included — the
     * form shows only where each value comes from, and the key input
     * is always empty (blank means "keep the saved key"). The model
     * input is prefilled with the effective model id.
     *
     * @return list<array{provider: string, label: string, key_source: string, key_stored: bool, model: string, model_source: string}>
     */
    private function providerTokens(): array
    {
        $tokens = [];
        foreach (ProbeRun::ASSISTANTS as $assistant) {
            $tokens[] = [
                'provider' => $assistant,
                'label' => (string) (config("geovis.assistants.{$assistant}.label") ?? ucfirst($assistant)),
                'key_source' => ProviderSettings::source($assistant, 'api_key'),
                'key_stored' => ProviderSettings::hasStoredKey($assistant),
                'model' => ProviderSettings::effectiveModel($assistant),
                'model_source' => ProviderSettings::source($assistant, 'model'),
            ];
        }

        return $tokens;
    }

    /**
     * Save provider tokens (API keys + model ids) from the accounts
     * page. Environment always wins: a field the environment provides
     * is never written, so a stored value there would be dead the
     * moment it lands. Keys: a blank field keeps the saved key, a
     * ticked Clear removes it, a typed key replaces it (typed wins
     * over Clear). Models: the input is prefilled with the effective
     * value, so an unchanged submission writes nothing (saving the
     * file default would flip the badge from "Default" to "Saved in
     * app" for the same value); a cleared field removes the stored
     * model and falls back to the default.
     */
    public function storeTokens(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'tokens' => ['nullable', 'array'],
            'tokens.*.api_key' => ['nullable', 'string', 'max:500'],
            'tokens.*.model' => ['nullable', 'string', 'max:100'],
            'tokens.*.clear_api_key' => ['nullable', 'boolean'],
        ]);

        foreach ($validated['tokens'] ?? [] as $provider => $fields) {
            if (! isset(ProviderSettings::PROVIDERS[$provider])) {
                continue;
            }

            if (! ProviderSettings::envProvides($provider, 'api_key')) {
                if (! empty($fields['clear_api_key'])) {
                    Setting::set("providers.{$provider}.api_key", null);
                }

                $newKey = trim((string) ($fields['api_key'] ?? ''));
                if ($newKey !== '') {
                    Setting::set("providers.{$provider}.api_key", $newKey);
                }
            }

            if (! ProviderSettings::envProvides($provider, 'model')) {
                $newModel = trim((string) ($fields['model'] ?? ''));
                if ($newModel !== '' && $newModel !== ProviderSettings::effectiveModel($provider)) {
                    Setting::set("providers.{$provider}.model", $newModel);
                } elseif ($newModel === '') {
                    Setting::set("providers.{$provider}.model", null);
                }
            }
        }

        return redirect()->route('dashboard.accounts')->with('status', __('Provider tokens saved.'));
    }

    private function doubaoAccountStatus(?ProbeRun $lastRun, ?string $captureState): string
    {
        if ($lastRun === null) {
            return 'never_run';
        }

        if ($lastRun->status === ProbeRun::STATUS_COMPLETED) {
            // A completed run with a poor/missing reference-panel
            // capture is a data-quality problem, not an account or
            // session failure.
            return in_array($captureState, ['captured', 'captured_empty'], true)
                ? 'healthy'
                : 'degraded';
        }

        return 'needs_attention';
    }

    private function doubaoAccountReason(?ProbeRun $lastRun, ?string $captureState): ?string
    {
        if ($lastRun === null) {
            return __('No runs imported for this account yet.');
        }

        if ($lastRun->status === ProbeRun::STATUS_FAILED) {
            return $lastRun->error_message ?? __('Last run failed.');
        }

        if ($lastRun->status !== ProbeRun::STATUS_COMPLETED) {
            return __('Last run status: :status.', ['status' => __($lastRun->status)]);
        }

        return match ($captureState) {
            'captured', 'captured_empty' => null,
            'partial' => __('Last run completed but the reference panel was only partially captured.'),
            'unavailable' => __('Last run completed but the reference panel was unavailable.'),
            'extraction_failed' => __('Last run completed but panel extraction failed.'),
            null => __('Last run completed but no reference-panel state was recorded.'),
            default => __("Last run completed with panel state ':state'.", ['state' => $captureState]),
        };
    }

    /**
     * The dashboard's probe form. API assistants use the same trigger
     * as the API endpoint (`ProbeTrigger`), so the two callers can
     * never drift apart. The extra `doubao_web` option is the web
     * channel instead: one agent collection for a connected account,
     * exactly like Accounts → Run now — never blended with Ark.
     */
    public function probe(Brand $brand, Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'assistant' => ['required', 'string', 'in:'.implode(',', [...ProbeRun::ASSISTANTS, 'doubao_web'])],
            'tier' => ['nullable', 'string', 'in:core,full'],
            'bank_version' => ['nullable', 'string', \Illuminate\Validation\Rule::in($brand->prompts()->distinct()->pluck('bank_version')->all())],
            'repeats' => ['nullable', 'integer', 'min:1', 'max:10'],
            'account_id' => ['nullable', 'string', 'in:'.implode(',', $this->configuredAccountIds())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        if ($validated['assistant'] === 'doubao_web') {
            $account = $validated['account_id'] ?? $this->configuredAccountIds()[0] ?? null;
            if ($account === null) {
                return redirect()->back()->with('probe_error', __('No Doubao web account is configured yet.'));
            }

            $error = $this->agentCollectionError();
            if ($error !== null) {
                return redirect()->back()->with('probe_error', $error);
            }

            $limit = (int) ($validated['limit'] ?? 3);
            AgentCollectionJob::dispatch((int) $brand->id, $account, $limit);

            return redirect()->back()->with('probe_status', __(
                'Doubao web collection started for :account — :brand, :count prompt(s). Track it on the Accounts page.',
                ['account' => $account, 'brand' => $brand->name, 'count' => $limit],
            ));
        }

        try {
            $result = $this->probeTrigger->trigger($brand, $validated['assistant'], [
                'tier' => $validated['tier'] ?? null,
                'bank_version' => $validated['bank_version'] ?? null,
                'repeats' => $validated['repeats'] ?? null,
            ]);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('probe_error', $e->getMessage());
        }

        return redirect()->back()->with('probe_status', __(
            'Dispatched :count probe runs for :assistant (:tier tier, bank :version, :repeats repeats each). Results appear as the queue processes them.',
            [
                'count' => $result['dispatched'],
                'assistant' => __($this->assistantLabel($result['assistant'])),
                'tier' => __($result['tier']),
                'version' => $result['bank_version'],
                'repeats' => $result['repeats'],
            ],
        ));
    }

    /**
     * Split a comma-separated form field into a trimmed, non-empty list.
     *
     * @return list<string>
     */
    private function splitList(string $value): array
    {
        return collect(explode(',', $value))
            ->map(static fn (string $item): string => trim($item))
            ->filter(static fn (string $item): bool => $item !== '')
            ->values()
            ->all();
    }

    /**
     * Explicit selection wins, then the remembered brand, then the first
     * remaining brand. An explicitly unknown id still returns 404.
     */
    private function resolveBrand(Request $request): ?Brand
    {
        $brandId = $request->query('brand');
        if ($brandId !== null) {
            $brand = Brand::query()->find($brandId);
            if (! $brand instanceof Brand) {
                abort(404);
            }

            return $brand;
        }

        $remembered = $request->hasSession() ? $request->session()->get('dashboard.brand_id') : null;

        return ($remembered !== null ? Brand::query()->find($remembered) : null)
            ?? Brand::query()->orderBy('id')->first();
    }

    /**
     * The optional `assistant` filter: null when absent, the validated
     * assistant when present, 400 when invalid.
     */
    private function assistantFilter(Request $request): ?string
    {
        $assistant = $request->query('assistant');
        if ($assistant === null || trim((string) $assistant) === '') {
            return null;
        }

        $value = strtolower(trim((string) $assistant));
        if (! in_array($value, ProbeRun::ASSISTANTS, true)) {
            abort(400, __('Invalid assistant \':assistant\'; expected one of gpt, doubao, deepseek.', ['assistant' => $assistant]));
        }

        return $value;
    }

    /**
     * The optional `channel` filter: null when absent, the validated
     * channel when present, 400 when invalid.
     */
    private function channelFilter(Request $request): ?string
    {
        $channel = $request->query('channel');
        if ($channel === null || trim((string) $channel) === '') {
            return null;
        }

        $value = strtolower(trim((string) $channel));
        if (! in_array($value, ProbeRun::CHANNELS, true)) {
            abort(400, __('Invalid channel \':channel\'; expected one of api, web.', ['channel' => $channel]));
        }

        return $value;
    }

    /**
     * The optional `market` filter: null when absent/`all`, the
     * uppercased 2-letter country code when present, 400 when invalid.
     */
    private function marketFilter(Request $request): ?string
    {
        $market = $request->query('market');
        if ($market === null || trim((string) $market) === '' || strtolower(trim((string) $market)) === 'all') {
            return null;
        }

        $code = strtoupper(trim((string) $market));
        if (preg_match('/^[A-Z]{2}$/', $code) !== 1) {
            abort(400, __('Invalid market \':market\'; expected \'all\' or a 2-letter country code.', ['market' => $market]));
        }

        return $code;
    }

    /**
     * Resolve a `prompt_id` filter value to a prompt-bank row id (uuid
     * or numeric row id; malformed → null, matches nothing — the same
     * guard the API uses, so Postgres never sees a bad uuid literal).
     */
    private function resolvePromptId(string $value): ?int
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
     * @param  array<string, array<string, mixed>>  $metrics  Per-pair `computeAll()` payloads, keyed by "assistant:channel".
     * @return array<string, array<string, mixed>>
     */
    private function matrixRow(array $metrics): array
    {
        $row = [];
        foreach ($metrics as $assistant => $payload) {
            $row[$assistant] = [
                'mention_rate' => $payload['mention_rate'],
                'citation_share' => $payload['citation_share'],
                'n_answers' => $payload['n_answers'],
            ];
        }

        return $row;
    }

    /**
     * The (assistant, channel) pairs present in the brand's completed
     * answered runs, ordered by assistant then api-before-web. Only
     * these pairs get metric cards — a pair with no answered runs has
     * no card (never an n=0 pair).
     *
     * @return list<array{assistant: string, channel: string}>
     */
    private function brandChannelPairs(Brand $brand): array
    {
        $present = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brand->id))
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->whereIn('assistant', ProbeRun::ASSISTANTS)
            ->whereIn('channel', ProbeRun::CHANNELS)
            ->select('assistant', 'channel')
            ->distinct()
            ->get()
            ->map(static fn ($row): string => "{$row->assistant}:{$row->channel}")
            ->all();

        $pairs = [];
        foreach (ProbeRun::ASSISTANTS as $assistant) {
            foreach (ProbeRun::CHANNELS as $channel) {
                if (in_array("{$assistant}:{$channel}", $present, true)) {
                    $pairs[] = ['assistant' => $assistant, 'channel' => $channel];
                }
            }
        }

        return $pairs;
    }
}
