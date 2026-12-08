<?php

namespace App\Services\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Prompt;

/**
 * Resolves the brand context the analysis API measures: the brand name,
 * its domains, its competitors, and the prompt-bank version.
 *
 * Brand resolution (first hit wins):
 * 1. The Brand linked to the newest prompt-bank row — the bank is
 *    created for one brand, so the newest prompt's brand is the current
 *    brand.
 * 2. The first enabled Brand, by id.
 * 3. The configured site name (so the API still answers on a fresh install
 *    with no brand configured yet).
 *
 * Competitors are the active Competitor rows, by id.
 *
 * Brand domains come from the resolved brand's `domains` column (unlike
 * GEOFlow v0.1, where BrandProfile had no domains column and this always
 * returned null); the metrics engine falls back to its brand-slug match
 * when no domains are configured.
 */
final class BrandContext
{
    public function brand(): string
    {
        $brand = $this->resolveBrand();

        if ($brand !== null && trim((string) $brand->name) !== '') {
            return trim((string) $brand->name);
        }

        return (string) config('geovis.site_name', 'GEOVis');
    }

    /**
     * @return list<string>
     */
    public function competitors(): array
    {
        return Competitor::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->pluck('name')
            ->map(static fn ($name): string => trim((string) $name))
            ->filter(static fn (string $name): bool => $name !== '')
            ->values()
            ->all();
    }

    /**
     * The resolved brand's domains, or null when none are configured.
     *
     * @return list<string>|null
     */
    public function brandDomains(): ?array
    {
        $brand = $this->resolveBrand();
        if ($brand === null) {
            return null;
        }

        $domains = collect($brand->domains ?? [])
            ->map(static fn (mixed $domain): string => trim((string) $domain))
            ->filter(static fn (string $domain): bool => $domain !== '')
            ->unique()
            ->values()
            ->all();

        return $domains !== [] ? $domains : null;
    }

    public function bankVersion(): string
    {
        $version = Prompt::query()
            ->orderByDesc('id')
            ->value('bank_version');

        return is_string($version) && trim($version) !== '' ? trim($version) : 'unknown';
    }

    /**
     * @return array{brand: string, competitors: list<string>, bank_version: string}
     */
    public function toArray(): array
    {
        return [
            'brand' => $this->brand(),
            'competitors' => $this->competitors(),
            'bank_version' => $this->bankVersion(),
        ];
    }

    private function resolveBrand(): ?Brand
    {
        $promptBrand = Prompt::query()
            ->whereNotNull('brand_id')
            ->orderByDesc('id')
            ->with('brand')
            ->first()
            ?->brand;

        if ($promptBrand instanceof Brand) {
            return $promptBrand;
        }

        return Brand::query()
            ->where('enabled', true)
            ->orderBy('id')
            ->first();
    }
}
