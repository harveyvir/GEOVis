<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Competitor;
use App\Models\Prompt;

/**
 * Gap analysis, ported from `code/geoflow/metrics.py::gap_analysis`:
 * where the brand is losing — lost answers, topic gaps, source gaps.
 *
 * - `lost_answers`: answers naming a competitor but not the brand.
 * - `topic_gaps`: intent classes where a competitor's mention rate beats
 *   the brand's.
 * - `source_gaps`: domains frequently cited in lost answers but rarely
 *   or never in answers that mention the brand.
 *
 * The answer is folded into the run in Laravel, so `answer_id` and
 * `probe_run_id` are both the run's uuid, and `prompt_id` is the
 * prompt-bank row's uuid. Gap analysis is defined on the pooled
 * (all-runs) sample only — there is no per-day gap view in v0.1.
 */
final class GapAnalysisService
{
    public function __construct(
        private readonly RateMetrics $rates,
    ) {}

    /**
     * @param  list<string>  $competitors
     * @param  list<string>|null  $brandDomains  Accepted for signature
     *                                           symmetry with the prototype;
     *                                           unused (gaps are decided by
     *                                           entity match, not domains).
     * @return array<string, mixed>
     */
    public function gapAnalysis(string $assistant, string $brand, array $competitors = [], ?array $brandDomains = null, int $limit = 50, ?string $channel = null): array
    {
        $competitors = array_values($competitors);
        $sample = new Sample($assistant, null, null, $channel, Brand::query()->where('name', $brand)->value('id'));

        [$lostAnswers, $lostRunIds, $brandRunIds] = $this->lostAnswers($sample, $brand, $competitors, $limit);

        return [
            'assistant' => $assistant,
            'channel' => $channel,
            'brand' => $brand,
            'competitors' => $competitors,
            'base' => MetricsService::BASE_ALL_RUNS,
            'lost_answers' => $lostAnswers,
            'n_lost_answers' => count($lostRunIds),
            'topic_gaps' => $this->topicGaps($assistant, $brand, $competitors, $channel, $sample->brandId),
            'source_gaps' => $this->sourceGaps($lostRunIds, $brandRunIds),
        ];
    }

    /**
     * The 4th gap (P6): "recommended but never cited".
     *
     * **Definition.** A TRACKED competitor is flagged when, in the
     * assistant's pooled all-runs sample (the same sample the other
     * gaps read):
     * - **recommended:** it has ≥ 1 mention row whose entity matches the
     *   competitor's name or one of its aliases (case-insensitive). The
     *   threshold is deliberately "≥ 1 mention", NOT "positive
     *   sentiment": v0.1 sentiment is `neutral` everywhere (the
     *   extractor does not score sentiment yet), so a sentiment gate
     *   would flag nothing. A sentiment-gated variant is a future
     *   refinement once sentiment is real.
     * - **never cited:** zero citations in the same sample whose domain
     *   matches any of the competitor's configured `domains` (exact
     *   host match, or a subdomain of one).
     *
     * Competitors with NO configured domains are excluded: without
     * domains the "never cited" half cannot be evaluated, and flagging
     * them would be a statement about missing config, not about the
     * answers.
     *
     * **Parity note:** this is a SEPARATE method, merged into the
     * `/gaps` response and the dashboard at the API/controller layer
     * only. `gapAnalysis()` above is byte-identical to the ported
     * prototype output — the parity gate compares it, and this method
     * does not touch it.
     *
     * @param  list<Competitor>  $competitors  Tracked competitors (with domains).
     * @return list<array{competitor: string, domains: list<string>, mentions: int, answers_mentioned: int, citations: int}>
     */
    public function recommendedNeverCited(string $assistant, array $competitors = [], ?string $channel = null, ?int $brandId = null): array
    {
        $sample = new Sample($assistant, null, null, $channel, $brandId);
        if ($sample->runIds() === []) {
            return [];
        }

        // Mention counts per normalized entity in the sample, with the
        // distinct run ids behind each entity.
        $mentionsByEntity = [];
        foreach ($sample->mentions()->select('entity', 'probe_run_id')->get() as $mention) {
            $key = mb_strtolower(trim((string) $mention->entity));
            if ($key === '') {
                continue;
            }
            $mentionsByEntity[$key] ??= ['count' => 0, 'runs' => []];
            $mentionsByEntity[$key]['count']++;
            $mentionsByEntity[$key]['runs'][(int) $mention->probe_run_id] = true;
        }

        $citationDomains = $sample->citations()
            ->whereNotNull('domain')
            ->pluck('domain')
            ->map(static fn (mixed $domain): string => mb_strtolower(trim((string) $domain)))
            ->filter(static fn (string $domain): bool => $domain !== '')
            ->unique()
            ->values()
            ->all();

        $flagged = [];
        foreach ($competitors as $competitor) {
            $domains = $this->normalizedDomains($competitor);
            if ($domains === []) {
                continue;
            }

            $mentionCount = 0;
            $answerIds = [];
            foreach ($competitor->matchTerms() as $term) {
                $entry = $mentionsByEntity[mb_strtolower(trim($term))] ?? null;
                if ($entry === null) {
                    continue;
                }
                $mentionCount += $entry['count'];
                $answerIds += $entry['runs'];
            }
            if ($mentionCount === 0) {
                continue;
            }

            if ($this->isCited($citationDomains, $domains)) {
                continue;
            }

            $flagged[] = [
                'competitor' => (string) $competitor->name,
                'domains' => $domains,
                'mentions' => $mentionCount,
                'answers_mentioned' => count($answerIds),
                'citations' => 0,
            ];
        }

        usort($flagged, static function (array $a, array $b): int {
            $byMentions = $b['mentions'] <=> $a['mentions'];

            return $byMentions !== 0 ? $byMentions : $a['competitor'] <=> $b['competitor'];
        });

        return $flagged;
    }

    /**
     * The competitor's domains, normalized the way citation domains are
     * stored: lowercased, `www.` stripped, deduplicated.
     *
     * @return list<string>
     */
    private function normalizedDomains(Competitor $competitor): array
    {
        $domains = [];
        foreach ((array) ($competitor->domains ?? []) as $domain) {
            $domain = mb_strtolower(trim((string) $domain));
            if (str_starts_with($domain, 'www.')) {
                $domain = substr($domain, 4);
            }
            if ($domain !== '' && ! in_array($domain, $domains, true)) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    /**
     * Does any cited domain match any of the competitor's domains —
     * exact host match, or a subdomain of one?
     *
     * @param  list<string>  $citationDomains
     * @param  list<string>  $competitorDomains
     */
    private function isCited(array $citationDomains, array $competitorDomains): bool
    {
        foreach ($citationDomains as $cited) {
            foreach ($competitorDomains as $domain) {
                if ($cited === $domain || str_ends_with($cited, '.'.$domain)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $competitors
     * @return array{0: list<array<string, mixed>>, 1: list<int>, 2: list<int>}
     */
    private function lostAnswers(Sample $sample, string $brand, array $competitors, int $limit): array
    {
        // Ordered by prompt-bank row then run (insertion order). The
        // prototype orders by (prompt_id, answer_id) TEXT; on fixture data
        // insertion order IS id order, so the two orders agree there.
        // Ordering by uuid would not reproduce it: the seeder's UUIDv5
        // mapping is a hash.
        $runs = $sample->answeredRuns()
            ->join('prompts', 'prompts.id', '=', 'probe_runs.prompt_id')
            ->orderBy('prompts.id')
            ->orderBy('probe_runs.id')
            ->select(
                'probe_runs.id',
                'probe_runs.uuid',
                'probe_runs.answer_text',
                'prompts.uuid as prompt_uuid',
                'prompts.canonical_text as prompt_text',
                'prompts.intent_class as intent_class',
            )
            ->get();

        $mentionsByRun = $sample->mentions()
            ->select('probe_run_id', 'entity')
            ->get()
            ->groupBy('probe_run_id');

        $lostAnswers = [];
        $lostRunIds = [];
        $brandRunIds = [];
        $brandLower = mb_strtolower($brand);

        foreach ($runs as $run) {
            $entities = [];
            foreach ($mentionsByRun->get((int) $run->id, []) as $mention) {
                $entities[mb_strtolower((string) $mention->entity)] = true;
            }

            $hasBrand = isset($entities[$brandLower]);
            $compsHit = [];
            foreach ($competitors as $competitor) {
                if (isset($entities[mb_strtolower($competitor)])) {
                    $compsHit[] = $competitor;
                }
            }

            if ($hasBrand) {
                $brandRunIds[] = (int) $run->id;
            }

            if ($compsHit !== [] && ! $hasBrand) {
                $lostRunIds[] = (int) $run->id;
                $lostAnswers[] = [
                    'answer_id' => (string) $run->uuid,
                    'probe_run_id' => (string) $run->uuid,
                    'prompt_id' => (string) $run->prompt_uuid,
                    'prompt_text' => (string) $run->prompt_text,
                    'intent_class' => $run->intent_class,
                    'competitors_mentioned' => $compsHit,
                    // Python slices characters (`full_text[:240]`), not bytes.
                    'snippet' => mb_substr((string) $run->answer_text, 0, 240),
                ];
            }
        }

        return [array_slice($lostAnswers, 0, $limit), $lostRunIds, $brandRunIds];
    }

    /**
     * @param  list<string>  $competitors
     * @return list<array<string, mixed>>
     */
    private function topicGaps(string $assistant, string $brand, array $competitors, ?string $channel = null, ?int $brandId = null): array
    {
        // Distinct intents with completed runs (no answer join — the
        // prototype's intent query doesn't join answers either). Ordered
        // by intent for determinism; the final sort by gap is stable.
        $intentsQuery = Prompt::query()
            ->join('probe_runs', 'probe_runs.prompt_id', '=', 'prompts.id')
            ->where('probe_runs.assistant', $assistant)
            ->where('probe_runs.status', 'completed')
            ->whereNotNull('prompts.intent_class');
        if ($channel !== null) {
            $intentsQuery->where('probe_runs.channel', $channel);
        }
        if ($brandId !== null) {
            $intentsQuery->where('prompts.brand_id', $brandId);
        }
        $intents = $intentsQuery
            ->distinct()
            ->orderBy('prompts.intent_class')
            ->pluck('prompts.intent_class')
            ->all();

        $topicGaps = [];
        foreach ($intents as $intent) {
            // All prompt-bank rows with this intent — not just the ones
            // with runs — matching the prototype's `SELECT id FROM prompts
            // WHERE intent_class = ?`.
            $promptIds = Prompt::query()
                ->where('intent_class', $intent)
                ->when($brandId !== null, fn ($query) => $query->where('brand_id', $brandId))
                ->pluck('id')
                ->all();

            $intentSample = new Sample($assistant, $promptIds, null, $channel, $brandId);
            $brandMentionRate = $this->rates->mentionRate($intentSample, $brand);

            $bestCompetitor = null;
            $bestRate = -1.0;
            foreach ($competitors as $competitor) {
                $rate = $this->rates->mentionRate($intentSample, $competitor)['rate'];
                if ($rate > $bestRate) {
                    $bestRate = $rate;
                    $bestCompetitor = $competitor;
                }
            }

            if ($bestCompetitor !== null && $bestRate > $brandMentionRate['rate']) {
                $topicGaps[] = [
                    'intent_class' => $intent,
                    'n_answers' => $brandMentionRate['n'],
                    'brand_mention_rate' => $brandMentionRate['rate'],
                    'leader' => $bestCompetitor,
                    'leader_mention_rate' => $bestRate,
                    'gap' => $bestRate - $brandMentionRate['rate'],
                ];
            }
        }

        // Stable sort by gap DESC (PHP sorts are stable since 8.0), matching
        // the prototype's `list.sort(key=gap, reverse=True)`.
        usort($topicGaps, static fn (array $a, array $b): int => $b['gap'] <=> $a['gap']);

        return $topicGaps;
    }

    /**
     * @param  list<int>  $lostRunIds
     * @param  list<int>  $brandRunIds
     * @return list<array<string, mixed>>
     */
    private function sourceGaps(array $lostRunIds, array $brandRunIds): array
    {
        if ($lostRunIds === []) {
            return [];
        }

        // The prototype orders by count DESC only (ties unspecified); this
        // port adds deterministic tie-breakers (domain, class, platform).
        $cited = Citation::query()
            ->whereIn('probe_run_id', $lostRunIds)
            ->selectRaw("COALESCE(domain, 'unknown') as domain, COALESCE(source_class, 'unknown') as source_class, COALESCE(source_platform, 'unknown') as source_platform, COUNT(*) as cnt")
            ->groupByRaw("COALESCE(domain, 'unknown'), COALESCE(source_class, 'unknown'), COALESCE(source_platform, 'unknown')")
            ->orderByDesc('cnt')
            ->orderBy('domain')
            ->orderBy('source_class')
            ->orderBy('source_platform')
            ->limit(20)
            ->get();

        $sourceGaps = [];
        foreach ($cited as $row) {
            $inBrand = 0;
            if ($brandRunIds !== []) {
                $domain = (string) $row->domain;
                $inBrand = Citation::query()
                    ->whereIn('probe_run_id', $brandRunIds)
                    ->where(function ($query) use ($domain): void {
                        if ($domain === 'unknown') {
                            $query->whereNull('domain')->orWhere('domain', 'unknown');
                        } else {
                            $query->where('domain', $domain);
                        }
                    })
                    ->count();
            }

            $sourceGaps[] = [
                'domain' => (string) $row->domain,
                'source_class' => (string) $row->source_class,
                'source_platform' => (string) $row->source_platform,
                'citations_in_lost_answers' => (int) $row->cnt,
                'citations_in_brand_answers' => $inBrand,
            ];
        }

        return $sourceGaps;
    }
}
