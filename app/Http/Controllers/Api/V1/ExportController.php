<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Services\GeoVis\Analysis\AnalysisFeatures;
use App\Services\GeoVis\Analysis\MetricsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Metrics + runs export (`?format=csv|json&assistant=`). CSV and JSON
 * carry the same data — the same metric rows and the same run rows, in
 * the same order — so a client can round-trip one into the other
 * (`ApiV1ExportTest` verifies this). The CSV is one table with a
 * `section` column (`metric` rows fill metric/rate/count/n; `run` rows
 * fill the run fields); the JSON splits the same rows into `metrics`
 * and `runs` arrays.
 *
 * Metric rows flatten the headline values only (rate/count/n); the
 * nested breakdowns (source mix, AI DA, fanout keywords, daily series)
 * stay in the `/metrics` endpoint.
 */
class ExportController extends Controller
{
    /** @var list<string> */
    private const RATE_METRICS = [
        'mention_rate',
        'citation_share',
        'share_of_model',
        'citation_rate',
        'citation_persistence',
    ];

    /** @var list<string> */
    private const CSV_COLUMNS = [
        'section', 'metric', 'rate', 'count', 'n',
        'id', 'assistant', 'prompt_text', 'intent_class', 'status',
        'completion_state', 'keyword', 'provider_type',
        'started_at', 'completed_at', 'created_at',
    ];

    public function __construct(
        private readonly MetricsService $metrics,
        private readonly AnalysisFeatures $features,
    ) {}

    public function export(Brand $brand, Request $request): JsonResponse|Response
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

        $format = strtolower(trim((string) $request->query('format', 'json')));
        if (! in_array($format, ['csv', 'json'], true)) {
            return response()->json([
                'detail' => "Invalid format '{$format}'; expected 'csv' or 'json'.",
            ], 400);
        }

        $payload = $this->metrics->computeAll(
            $assistant,
            $brand->name,
            $this->brandCompetitors($brand),
            $this->brandDomains($brand),
            $base,
            $promptIds,
        );

        $metricRows = $this->metricRows($payload);
        $runRows = $this->runRows($brand, $assistant);

        $filename = sprintf(
            'geovis-%s-%s-export-%s',
            Str::slug($brand->name),
            $assistant,
            now()->format('Y-m-d'),
        );

        $meta = [
            'brand' => $brand->name,
            'assistant' => $assistant,
            'base' => $base,
            'market' => $marketLabel,
            'generated_at' => now()->toDateTimeString(),
            'visibility_methodology' => $payload['visibility_score'],
            'recommendation_rank' => $payload['recommendation_rank'],
            'sentiment' => $payload['sentiment'],
        ];

        if ($format === 'json') {
            return response()->json(array_merge($meta, [
                'metrics' => $metricRows,
                'runs' => $runRows,
            ]))->header(
                'Content-Disposition',
                "attachment; filename=\"{$filename}.json\"",
            );
        }

        return response($this->csvContent($metricRows, $runRows), 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
        ]);
    }

    /**
     * The CSV body: one table with a `section` column. Built in memory
     * (a `php://temp` stream) rather than streamed — v0.1 exports are
     * small, and a plain response keeps the endpoint testable.
     */
    private function csvContent(array $metricRows, array $runRows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::CSV_COLUMNS);
        foreach ($metricRows as $row) {
            fputcsv($out, $this->csvRow('metric', $row, []));
        }
        foreach ($runRows as $row) {
            fputcsv($out, $this->csvRow('run', [], $row));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv === false ? '' : $csv;
    }

    /**
     * @param  array<string, mixed>  $payload  A `computeAll()` payload.
     * @return list<array{metric: string, rate: float, count: int, n: int}>
     */
    private function metricRows(array $payload): array
    {
        $rows = [];
        foreach (self::RATE_METRICS as $key) {
            // Flagged-off metrics are absent from the export, same as
            // from `/metrics`: a missing row means "disabled".
            if ($key === 'citation_persistence' && ! $this->features->persistenceEnabled()) {
                continue;
            }
            if (! isset($payload[$key])) {
                continue;
            }
            $rows[] = [
                'metric' => $key,
                'rate' => (float) $payload[$key]['rate'],
                'count' => (int) $payload[$key]['count'],
                'n' => (int) $payload[$key]['n'],
            ];
        }

        if (isset($payload['first_mention_position'])) {
            $position = $payload['first_mention_position'];
            $rows[] = [
                'metric' => 'first_mention_position',
                'rate' => (float) $position['mean'],
                'count' => (int) $position['n'],
                'n' => (int) $position['n'],
            ];
        }

        foreach ([
            ['visibility_score_v1', $payload['visibility_score']['score'], $payload['visibility_score']['n']],
            ['mean_explicit_rank', $payload['recommendation_rank']['mean'], $payload['recommendation_rank']['ranked_mentions']],
            ['first_place_rate', $payload['recommendation_rank']['first_place_rate'], $payload['recommendation_rank']['n']],
        ] as [$metric, $value, $n]) {
            $rows[] = ['metric' => $metric, 'rate' => $value, 'count' => null, 'n' => $n];
        }

        return $rows;
    }

    /**
     * All runs of the brand for the assistant, oldest first — the full
     * dump, no pagination (an export is not a page).
     *
     * @return list<array<string, mixed>>
     */
    private function runRows(Brand $brand, string $assistant): array
    {
        $runs = ProbeRun::query()
            ->with('prompt')
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brand->id))
            ->where('assistant', $assistant)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $runs->map(function (ProbeRun $run): array {
            $payload = $this->runPayload($run);

            return [
                'id' => $payload['id'],
                'assistant' => $payload['assistant'],
                'prompt_text' => $payload['prompt_text'],
                'intent_class' => $payload['intent_class'],
                'status' => $payload['status'],
                'completion_state' => $payload['completion_state'],
                'keyword' => $payload['keyword'],
                'provider_type' => $payload['provider_type'],
                'started_at' => $payload['started_at'],
                'completed_at' => $payload['completed_at'],
                'created_at' => $payload['created_at'],
            ];
        })->all();
    }

    /**
     * One CSV row: the metric columns filled for `metric` rows, the run
     * columns filled for `run` rows, everything else empty.
     *
     * @param  array<string, mixed>  $metric
     * @param  array<string, mixed>  $run
     * @return list<string>
     */
    private function csvRow(string $section, array $metric, array $run): array
    {
        $values = ['section' => $section];
        foreach (self::CSV_COLUMNS as $column) {
            if ($column === 'section') {
                continue;
            }
            $values[$column] = $metric[$column] ?? $run[$column] ?? '';
        }

        // Keep the column order stable regardless of how the row arrays
        // were built.
        return array_map(
            static fn (string $column): string => (string) $values[$column],
            self::CSV_COLUMNS,
        );
    }
}
