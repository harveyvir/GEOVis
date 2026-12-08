<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\ProbeRun;

/** GEOVis visibility v1; no sentiment or source-page enrichment inputs. */
final class VisibilityMetrics
{
    public const VERSION = 'geovis-visibility-v1';

    public const WEIGHTS = ['mention_rate' => 0.5, 'prominence' => 0.25, 'citation_rate' => 0.25];

    /** @param list<string>|null $brandDomains */
    public function compute(Sample $sample, string $brand, ?array $brandDomains): array
    {
        $n = $excluded = $ranked = $rankedMentions = $first = 0;
        $mentions = $citations = 0;
        $prominence = 0.0;
        $ranks = [];
        $extractor = new RecommendationRankExtractor;
        $domains = array_values(array_filter(array_map(
            static fn (string $domain): string => preg_replace('/^www\./', '', mb_strtolower(trim($domain))),
            $brandDomains ?? [],
        )));

        $runs = $sample->answeredRuns();
        $brandId = Brand::query()->where('name', $brand)->value('id');
        if ($brandId !== null) {
            $runs->whereHas('prompt', static fn ($query) => $query->where('brand_id', $brandId));
        }

        foreach ($runs->with(['mentions', 'citations', 'prompt'])->get() as $run) {
            $text = (string) $run->answer_text;
            if (trim($text) === '' || data_get($run->raw_response_json, 'fixture') === true || data_get($run->analysis_json, 'fixture') === true) {
                $excluded++;

                continue;
            }

            $rank = $extractor->extract($text, $brand, (string) $run->prompt?->canonical_text);
            if ($rank['has_ranking'] && ! $rank['ambiguous']) {
                $ranked++;
            }
            if ($rank['rank'] !== null) {
                $ranks[] = $rank['rank'];
                $rankedMentions++;
                $first += $rank['rank'] === 1 ? 1 : 0;
            }

            // API responses expose their citations directly. Web captures must confirm completeness.
            if (($run->channel === ProbeRun::CHANNEL_WEB && data_get($run->analysis_json, 'reference_summary.source_metric_eligible') !== true)
                || data_get($run->analysis_json, 'reference_summary.source_metric_eligible') === false) {
                $excluded++;

                continue;
            }
            $n++;
            $brandMentions = $run->mentions->filter(static fn ($mention): bool => mb_strtolower((string) $mention->entity) === mb_strtolower($brand));
            if ($brandMentions->isNotEmpty()) {
                $mentions++;
                $position = $brandMentions->whereNotNull('position')->min('position');
                if ($position !== null) {
                    $prominence += max(0.0, min(1.0, 1 - $position / mb_strlen($text)));
                }
            }
            if ($run->citations->contains(static function ($citation) use ($domains): bool {
                $host = preg_replace('/^www\./', '', mb_strtolower(trim((string) $citation->domain)));
                foreach ($domains as $domain) {
                    if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                        return true;
                    }
                }

                return false;
            })) {
                $citations++;
            }
        }

        $components = [
            'mention_rate' => $n > 0 ? $mentions / $n : null,
            'prominence' => $n > 0 ? $prominence / $n : null,
            'citation_rate' => $n > 0 && $domains !== [] ? $citations / $n : null,
        ];
        $score = null;
        if ($n > 0 && $domains !== []) {
            $score = 100 * array_sum(array_map(static fn ($key): float => self::WEIGHTS[$key] * $components[$key], array_keys(self::WEIGHTS)));
        }

        return [
            'visibility_score' => [
                'version' => self::VERSION, 'base' => MetricsService::BASE_ALL_RUNS,
                'score' => $score, 'n' => $n, 'excluded' => $excluded,
                'status' => $n === 0 ? 'insufficient_evidence' : ($domains === [] ? 'missing_brand_domains' : 'available'),
                'weights' => self::WEIGHTS, 'components' => $components,
            ],
            'recommendation_rank' => [
                'method' => 'explicit_order_v1', 'base' => MetricsService::BASE_ALL_RUNS,
                'mean' => $ranks === [] ? null : array_sum($ranks) / count($ranks),
                'n' => $ranked, 'ranked_mentions' => $rankedMentions,
                'first_place_count' => $first, 'first_place_rate' => $ranked > 0 ? $first / $ranked : null,
            ],
            'sentiment' => ['status' => 'under_development', 'score' => null],
        ];
    }
}
