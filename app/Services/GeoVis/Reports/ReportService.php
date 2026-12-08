<?php

namespace App\Services\GeoVis\Reports;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Report;
use App\Services\GeoVis\Analysis\AnalysisFeatures;
use App\Services\GeoVis\Analysis\MetricsService;
use App\Services\GeoVis\Analysis\Sample;
use App\Services\GeoVis\Analysis\SourceMetrics;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Scheduled insight reports (P6): a frozen per-brand snapshot built
 * from the metrics engine, the gap analysis (all four gaps), the
 * cited-sources board, and competitor standings from the mentions
 * table. Per-assistant, never blended; every number states its `n`
 * and the report period.
 *
 * **Periods.** Weekly = the previous full calendar week (Mon–Sun);
 * monthly = the previous calendar month. Generation is idempotent: a
 * report for the same (brand, type, period) overwrites the payload
 * instead of minting a duplicate row.
 *
 * **What is period-scoped and what is not (read before quoting the
 * report).** The metrics engine has no date-range filter in v0.1, so
 * the rate metrics in a report are CUMULATIVE over all runs to date —
 * each carries its own `n`, and the payload says so in `scope_note`.
 * Period-scoped in v0.1: the per-assistant run/answer counts for the
 * period, and the competitor standings (mention rows on runs created
 * in the period). Period-scoped rates need an engine extension (a
 * date-range `Sample`) and are a documented future step, not a silent
 * approximation here.
 *
 * Email delivery is DEFERRED (out of scope for v0.1): reports are
 * read in-app and exported via the API.
 */
final class ReportService
{
    public function __construct(
        private readonly MetricsService $metrics,
        private readonly SourceMetrics $sources,
        private readonly AnalysisFeatures $features,
    ) {}

    /**
     * Generate (or regenerate) a report for one brand. `$asOf` anchors
     * the period (default now) — it exists so a past period can be
     * backfilled and so tests can pin the period.
     */
    public function generate(Brand $brand, string $type, ?Carbon $asOf = null): Report
    {
        $type = strtolower(trim($type));
        if (! in_array($type, Report::TYPES, true)) {
            throw new InvalidArgumentException(
                "Unknown report type '{$type}'. Expected 'weekly' or 'monthly'."
            );
        }

        [$start, $end] = $this->periodFor($type, $asOf);
        $payload = $this->buildPayload($brand, $type, $start, $end);

        // Idempotent upsert by (brand, type, period): the lookup uses
        // whereDate, not firstOrNew with a date string — Eloquent
        // serializes `date`-cast attributes as datetimes on write
        // ('2026-11-09 00:00:00'), so a plain `period_start =
        // '2026-11-09'` comparison never matches the stored row on
        // SQLite and the second generate would hit the unique pair.
        $report = Report::query()
            ->where('brand_id', (int) $brand->id)
            ->where('type', $type)
            ->whereDate('period_start', $start->toDateString())
            ->first();

        if (! $report instanceof Report) {
            $report = new Report([
                'brand_id' => (int) $brand->id,
                'type' => $type,
                'period_start' => $start->toDateString(),
            ]);
        }
        $report->period_end = $end->toDateString();
        $report->payload = $payload;
        $report->generated_at = now();
        $report->save();

        return $report;
    }

    /**
     * Generate a report of one type for every brand (the scheduled path).
     *
     * @return list<Report>
     */
    public function generateForAll(string $type, ?Carbon $asOf = null): array
    {
        $reports = [];
        foreach (Brand::query()->orderBy('id')->get() as $brand) {
            $reports[] = $this->generate($brand, $type, $asOf);
        }

        return $reports;
    }

    /**
     * The period a report of this type covers, anchored at `$asOf`
     * (default now): weekly = the previous full Mon–Sun week, monthly =
     * the previous calendar month. Both bounds are Carbon dates at
     * day precision (start 00:00, end 23:59:59 is applied at query time).
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function periodFor(string $type, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? now())->copy();

        if ($type === Report::TYPE_MONTHLY) {
            $start = $asOf->copy()->subMonthNoOverflow()->startOfMonth();

            return [$start, $start->copy()->endOfMonth()];
        }

        $start = $asOf->copy()->startOfWeek()->subWeek();

        return [$start, $start->copy()->addDays(6)->endOfDay()];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(Brand $brand, string $type, Carbon $start, Carbon $end): array
    {
        $competitors = $this->trackedCompetitors($brand);
        $competitorNames = array_map(static fn (Competitor $c): string => (string) $c->name, $competitors);
        $domains = $this->brandDomains($brand);

        $assistants = [];
        foreach (ProbeRun::ASSISTANTS as $assistant) {
            $payload = $this->metrics->computeAll(
                $assistant, $brand->name, $competitorNames, $domains,
            );
            if (! $this->features->fanoutEnabled()) {
                unset($payload['query_fanout']);
            }
            if (! $this->features->persistenceEnabled()) {
                unset($payload['citation_persistence']);
            }

            $gaps = null;
            if ($this->features->gapsEnabled()) {
                $gaps = $this->metrics->gapAnalysis($assistant, $brand->name, $competitorNames, $domains);
                $gaps['recommended_never_cited'] = $this->metrics->recommendedNeverCited($assistant, $competitors, brandId: $brand->id);
            }

            $assistants[$assistant] = [
                'n_runs' => $payload['n_runs'],
                'n_answers' => $payload['n_answers'],
                'n_prompts' => $payload['n_prompts'],
                'period' => $this->periodCounts($brand, $assistant, $start, $end),
                'metrics' => $payload,
                'gaps' => $gaps,
                'top_sources' => $this->sources->domainBoard(new Sample($assistant, brandId: $brand->id), 10),
            ];
        }

        return [
            'brand' => $brand->name,
            'type' => $type,
            'period' => [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
            ],
            'generated_at' => now()->toDateTimeString(),
            'scope_note' => 'Metric rates are cumulative over all runs to date (the engine has no date-range filter in v0.1); each rate states its own n. Period run/answer counts and competitor standings are scoped to the report period.',
            'assistants' => $assistants,
            'competitors' => $this->competitorStandings($brand, $competitors, $start, $end),
            'suggested' => $brand->competitors()
                ->where('status', 'suggested')
                ->orderByDesc('mentions_30d')
                ->orderBy('id')
                ->limit(10)
                ->get()
                ->map(static fn (Competitor $competitor): array => [
                    'name' => (string) $competitor->name,
                    'mentions_30d' => (int) $competitor->mentions_30d,
                ])
                ->all(),
        ];
    }

    /**
     * Runs/answers for the brand + assistant created inside the period
     * (the report's period-scoped activity signal).
     *
     * @return array{n_runs: int, n_answers: int}
     */
    private function periodCounts(Brand $brand, string $assistant, Carbon $start, Carbon $end): array
    {
        $query = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', (int) $brand->id))
            ->where('assistant', $assistant)
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()]);

        return [
            'n_runs' => (clone $query)->count(),
            'n_answers' => (clone $query)
                ->where('status', ProbeRun::STATUS_COMPLETED)
                ->whereNotNull('answer_text')
                ->count(),
        ];
    }

    /**
     * Tracked-competitor standings for the period: mention rows on runs
     * created in the period (all assistants — standings are a
     * cross-assistant table), plus the rolling `mentions_30d` from the
     * competitor row. Ordered by period mentions DESC, name ASC.
     *
     * @param  list<Competitor>  $competitors
     * @return list<array{name: string, status: string, mentions_30d: int, period_mentions: int, period_answers: int}>
     */
    private function competitorStandings(Brand $brand, array $competitors, Carbon $start, Carbon $end): array
    {
        $runIds = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', (int) $brand->id))
            ->whereBetween('created_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()])
            ->pluck('id')
            ->all();

        $byEntity = [];
        if ($runIds !== []) {
            foreach (Mention::query()->whereIn('probe_run_id', $runIds)->select('entity', 'probe_run_id', 'competitor_id')->get() as $mention) {
                $key = mb_strtolower(trim((string) $mention->entity));
                if ($key === '') {
                    continue;
                }
                $byEntity[$key] ??= ['count' => 0, 'runs' => []];
                $byEntity[$key]['count']++;
                $byEntity[$key]['runs'][(int) $mention->probe_run_id] = true;
            }
        }

        $rows = [];
        foreach ($competitors as $competitor) {
            $mentions = 0;
            $answerIds = [];
            foreach ($competitor->matchTerms() as $term) {
                $entry = $byEntity[mb_strtolower(trim($term))] ?? null;
                if ($entry === null) {
                    continue;
                }
                $mentions += $entry['count'];
                $answerIds += $entry['runs'];
            }
            $rows[] = [
                'name' => (string) $competitor->name,
                'status' => (string) $competitor->status,
                'mentions_30d' => (int) $competitor->mentions_30d,
                'period_mentions' => $mentions,
                'period_answers' => count($answerIds),
            ];
        }

        usort($rows, static function (array $a, array $b): int {
            $byMentions = $b['period_mentions'] <=> $a['period_mentions'];

            return $byMentions !== 0 ? $byMentions : $a['name'] <=> $b['name'];
        });

        return $rows;
    }

    /**
     * @return list<Competitor>
     */
    private function trackedCompetitors(Brand $brand): array
    {
        return $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @return list<string>|null
     */
    private function brandDomains(Brand $brand): ?array
    {
        $domains = collect($brand->domains ?? [])
            ->map(static fn (mixed $domain): string => trim((string) $domain))
            ->filter(static fn (string $domain): bool => $domain !== '')
            ->unique()
            ->values()
            ->all();

        if ($domains !== []) {
            return $domains;
        }

        $host = parse_url((string) $brand->website_url, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? [preg_replace('/^www\./', '', mb_strtolower($host))] : null;
    }
}
