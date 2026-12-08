<?php

namespace App\Services\GeoVis\BrandUnderstanding;

/**
 * The result of fetching a brand website: the homepage plus up to N
 * same-domain subpages, and the URLs that were attempted but skipped
 * (non-200, non-HTML, too large, or refused by the SSRF guard).
 */
final readonly class FetchedWebsite
{
    /**
     * @param  list<FetchedPage>  $pages  Homepage first, then subpages.
     * @param  list<string>  $skipped  Attempted URLs that yielded no page, with reasons.
     */
    public function __construct(
        public string $baseUrl,
        public array $pages,
        public array $skipped = [],
    ) {}

    public function homepage(): ?FetchedPage
    {
        return $this->pages[0] ?? null;
    }

    /**
     * @return list<string> The final URLs of the fetched pages.
     */
    public function urls(): array
    {
        return array_map(static fn (FetchedPage $page): string => $page->url, $this->pages);
    }
}
