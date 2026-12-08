<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Brand;
use App\Models\Competitor;

/**
 * The brand context the metrics engine measures against, shared by the
 * REST API and the dashboard so the two consumers can never disagree:
 * the tracked competitor set and the brand's domains.
 */
trait ResolvesBrandMetrics
{
    /**
     * The brand's tracked, active competitors, by id — the competitor set
     * the metrics engine measures against. `suggested` competitors are
     * NOT measured until the user accepts them (P6 owns acceptance).
     *
     * @return list<string>
     */
    protected function brandCompetitors(Brand $brand): array
    {
        return $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('name')
            ->map(static fn ($name): string => trim((string) $name))
            ->filter(static fn (string $name): bool => $name !== '')
            ->values()
            ->all();
    }

    /**
     * The same tracked set as `brandCompetitors()`, as models — for the
     * 4th gap, which needs each competitor's domains as well as its name.
     *
     * @return list<Competitor>
     */
    protected function brandCompetitorRecords(Brand $brand): array
    {
        return $brand->competitors()
            ->where('status', 'tracked')
            ->where('is_active', true)
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Explicit domains take precedence; otherwise use the submitted website host.
     *
     * @return list<string>|null
     */
    protected function brandDomains(Brand $brand): ?array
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
        if (is_string($host) && $host !== '') {
            return [preg_replace('/^www\./', '', mb_strtolower($host))];
        }

        return null;
    }

    /**
     * The display label for an assistant. The API-vs-web distinction is
     * carried by the run's channel badge, not by this label.
     */
    protected function assistantLabel(string $assistant): string
    {
        return (string) (config("geovis.assistants.{$assistant}.label") ?? ucfirst($assistant));
    }

    /**
     * The brand's markets: the distinct non-null prompt countries, plus
     * the `all` pseudo-market (every prompt, including country-less
     * ones — a null country means "assistant default", not a market).
     *
     * @return list<string>
     */
    protected function brandMarkets(Brand $brand): array
    {
        return $brand->prompts()
            ->whereNotNull('country')
            ->distinct()
            ->orderBy('country')
            ->pluck('country')
            ->map(static fn ($country): string => strtoupper(trim((string) $country)))
            ->filter(static fn (string $country): bool => $country !== '')
            ->values()
            ->all();
    }
}
