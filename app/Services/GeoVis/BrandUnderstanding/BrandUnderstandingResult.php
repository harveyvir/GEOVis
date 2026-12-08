<?php

namespace App\Services\GeoVis\BrandUnderstanding;

/**
 * The raw rule-based extraction from a fetched website, before the
 * user reviews it. Persisted verbatim on
 * `Brand::$brand_understanding_json`; the curated columns (`domains`,
 * `aliases`, `description`) are derived from it and are what the rest
 * of the product reads.
 */
final readonly class BrandUnderstandingResult
{
    /**
     * @param  list<string>  $domains  Hosts from the URL + canonical links.
     * @param  list<array{term: string, sources: list<string>}>  $terms  Brand terms with the sources they came from (title, h1, meta-keywords, nav).
     * @param  list<string>  $topicSeeds  Product lines / topic candidates from headings + nav + link text.
     * @param  list<string>  $pagesFetched  Final URLs of the fetched pages.
     */
    public function __construct(
        public array $domains,
        public array $terms,
        public array $topicSeeds,
        public ?string $description,
        public array $pagesFetched,
    ) {}

    /**
     * @return list<string> Just the term strings, in extraction order.
     */
    public function termStrings(): array
    {
        return array_map(static fn (array $term): string => $term['term'], $this->terms);
    }

    /**
     * @return array{domains: list<string>, terms: list<array{term: string, sources: list<string>}>, topic_seeds: list<string>, description: string|null, pages_fetched: list<string>}
     */
    public function toArray(): array
    {
        return [
            'domains' => $this->domains,
            'terms' => $this->terms,
            'topic_seeds' => $this->topicSeeds,
            'description' => $this->description,
            'pages_fetched' => $this->pagesFetched,
        ];
    }

    /**
     * @param  array{domains?: list<string>, terms?: list<array{term: string, sources: list<string>}>, topic_seeds?: list<string>, description?: string|null, pages_fetched?: list<string>}  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['domains'] ?? [],
            $data['terms'] ?? [],
            $data['topic_seeds'] ?? [],
            $data['description'] ?? null,
            $data['pages_fetched'] ?? [],
        );
    }
}
