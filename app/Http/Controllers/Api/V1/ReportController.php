<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Brand;
use App\Models\Report;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Scheduled insight reports (P6): list, read, export. A report is a
 * frozen snapshot — the payload was built at `generated_at` and never
 * changes afterwards (regeneration overwrites the row, it does not
 * append a version).
 *
 * The export flattens the payload into one CSV table with a `section`
 * column (`assistant_metric`, `competitor`, `recommended_never_cited`,
 * `source`), mirroring the metrics export; the JSON export returns the
 * payload as stored. Both carry the same rows.
 */
class ReportController extends Controller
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
        'section', 'assistant', 'metric', 'rate', 'count', 'n',
        'name', 'status', 'mentions_30d', 'period_mentions', 'period_answers',
        'mentions', 'answers_mentioned', 'citations',
        'domain', 'type', 'share',
    ];

    public function index(Brand $brand): JsonResponse
    {
        $reports = $brand->reports()
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'brand' => $brand->name,
            'reports' => $reports->map(fn (Report $report): array => $this->summary($report))->all(),
            'total' => $reports->count(),
        ]);
    }

    public function show(Brand $brand, Report $report): JsonResponse
    {
        if ((int) $report->brand_id !== (int) $brand->id) {
            return response()->json(['detail' => 'Report not found'], 404);
        }

        return response()->json(array_merge($this->summary($report), [
            'payload' => $report->payload ?? [],
        ]));
    }

    public function export(Brand $brand, Report $report, Request $request): JsonResponse|Response
    {
        if ((int) $report->brand_id !== (int) $brand->id) {
            return response()->json(['detail' => 'Report not found'], 404);
        }

        $format = strtolower(trim((string) $request->query('format', 'json')));
        if (! in_array($format, ['csv', 'json'], true)) {
            return response()->json([
                'detail' => "Invalid format '{$format}'; expected 'csv' or 'json'.",
            ], 400);
        }

        $filename = sprintf(
            'geovis-%s-%s-report-%s-%s',
            Str::slug($brand->name),
            $report->type,
            $report->period_start->format('Y-m-d'),
            $report->period_end->format('Y-m-d'),
        );

        $meta = array_merge($this->summary($report), [
            'brand' => $brand->name,
        ]);

        if ($format === 'json') {
            return response()->json(array_merge($meta, [
                'payload' => $report->payload ?? [],
            ]))->header(
                'Content-Disposition',
                "attachment; filename=\"{$filename}.json\"",
            );
        }

        return response($this->csvContent($report->payload ?? []), 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}.csv\"",
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Report $report): array
    {
        return [
            'id' => $report->id,
            'type' => $report->type,
            'period_start' => $report->period_start->toDateString(),
            'period_end' => $report->period_end->toDateString(),
            'generated_at' => $report->generated_at?->toDateTimeString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function csvContent(array $payload): string
    {
        $rows = [];
        foreach ($payload['assistants'] ?? [] as $assistant => $block) {
            foreach (self::RATE_METRICS as $key) {
                if (! isset($block['metrics'][$key])) {
                    continue;
                }
                $metric = $block['metrics'][$key];
                $rows[] = [
                    'section' => 'assistant_metric',
                    'assistant' => $assistant,
                    'metric' => $key,
                    'rate' => $metric['rate'] ?? '',
                    'count' => $metric['count'] ?? '',
                    'n' => $metric['n'] ?? '',
                ];
            }
            if (isset($block['metrics']['first_mention_position'])) {
                $position = $block['metrics']['first_mention_position'];
                $rows[] = [
                    'section' => 'assistant_metric',
                    'assistant' => $assistant,
                    'metric' => 'first_mention_position',
                    'rate' => $position['mean'] ?? '',
                    'count' => $position['n'] ?? '',
                    'n' => $position['n'] ?? '',
                ];
            }
            foreach ([
                ['visibility_score_v1', $block['metrics']['visibility_score']['score'] ?? null, $block['metrics']['visibility_score']['n'] ?? 0],
                ['mean_explicit_rank', $block['metrics']['recommendation_rank']['mean'] ?? null, $block['metrics']['recommendation_rank']['ranked_mentions'] ?? 0],
                ['first_place_rate', $block['metrics']['recommendation_rank']['first_place_rate'] ?? null, $block['metrics']['recommendation_rank']['n'] ?? 0],
            ] as [$metric, $value, $n]) {
                if (! isset($block['metrics']['visibility_score'])) {
                    continue; // Historical reports retain their original metric set.
                }
                $rows[] = ['section' => 'assistant_metric', 'assistant' => $assistant, 'metric' => $metric, 'rate' => $value, 'n' => $n];
            }
            foreach ($block['gaps']['recommended_never_cited'] ?? [] as $gap) {
                $rows[] = [
                    'section' => 'recommended_never_cited',
                    'assistant' => $assistant,
                    'name' => $gap['competitor'] ?? '',
                    'mentions' => $gap['mentions'] ?? '',
                    'answers_mentioned' => $gap['answers_mentioned'] ?? '',
                    'citations' => $gap['citations'] ?? '',
                ];
            }
            foreach ($block['top_sources']['domains'] ?? [] as $domain) {
                $rows[] = [
                    'section' => 'source',
                    'assistant' => $assistant,
                    'domain' => $domain['domain'] ?? '',
                    'type' => $domain['type'] ?? '',
                    'citations' => $domain['citations'] ?? '',
                    'answers_mentioned' => $domain['answers'] ?? '',
                    'share' => $domain['share'] ?? '',
                ];
            }
        }
        foreach ($payload['competitors'] ?? [] as $competitor) {
            $rows[] = [
                'section' => 'competitor',
                'name' => $competitor['name'] ?? '',
                'status' => $competitor['status'] ?? '',
                'mentions_30d' => $competitor['mentions_30d'] ?? '',
                'period_mentions' => $competitor['period_mentions'] ?? '',
                'period_answers' => $competitor['period_answers'] ?? '',
            ];
        }

        $out = fopen('php://temp', 'r+');
        fputcsv($out, self::CSV_COLUMNS);
        foreach ($rows as $row) {
            fputcsv($out, array_map(
                static fn (string $column): string => (string) ($row[$column] ?? ''),
                self::CSV_COLUMNS,
            ));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return $csv === false ? '' : $csv;
    }
}
