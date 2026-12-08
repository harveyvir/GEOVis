<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use App\Models\Brand;
use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Rule-based brand understanding (v0.1 — no LLM, no network beyond the
 * fetch itself). Extracts from the fetched HTML:
 *
 * - domains: the website host + any canonical-link hosts;
 * - terms/aliases: title segments, h1s, meta keywords, nav text —
 *   deduplicated, capped, stopword-filtered, each with its sources;
 * - topic seeds (product lines): h2/h3 headings + nav + link text;
 * - description: meta description, else the first paragraph.
 *
 * The raw extraction is stored on the Brand
 * (`brand_understanding_json`); the curated columns (`domains`,
 * `aliases`, `description`) are derived from it. The user
 * review/correction step (GEOly's "matching brand terms") is a data
 * operation: `updateTerms()` replaces the curated alias set, and the
 * onboard review JSON round-trips the terms through import.
 */
class BrandUnderstandingService
{
    /**
     * Navigation / boilerplate words that are never brand terms or
     * topic seeds, in both languages.
     *
     * @var list<string>
     */
    private const STOPWORDS = [
        'home', 'about', 'about us', 'products', 'product', 'services',
        'service', 'contact', 'contact us', 'blog', 'news', 'pricing',
        'login', 'log in', 'sign in', 'sign up', 'register', 'search',
        'menu', 'shop', 'store', 'support', 'help', 'faq', 'careers',
        'learn more', 'read more', 'get started', 'try now', 'buy now',
        '首页', '关于我们', '关于', '产品', '服务', '联系我们', '联系', '博客',
        '新闻', '价格', '登录', '注册', '搜索', '商店', '支持', '帮助',
        '了解更多', '立即体验', '开始使用',
    ];

    /**
     * Extract from a fetched website and persist the results on the
     * brand. The brand name itself is always term #1 (the site may
     * never spell it the way the user entered it).
     */
    public function understand(Brand $brand, FetchedWebsite $website): BrandUnderstandingResult
    {
        $homepage = $website->homepage();
        $documents = [];
        foreach ($website->pages as $page) {
            $documents[] = HtmlParser::document($page->html);
        }

        $domains = $this->extractDomains($brand, $website, $documents);
        $terms = $this->extractTerms($brand, $documents);
        $topicSeeds = $this->extractTopicSeeds($documents);
        $description = $this->extractDescription($documents);

        $result = new BrandUnderstandingResult(
            $domains,
            $terms,
            $topicSeeds,
            $description,
            $website->urls(),
        );

        $brand->domains = $domains;
        $brand->aliases = $result->termStrings();
        if ($description !== null && trim((string) $brand->description) === '') {
            $brand->description = $description;
        }
        $brand->brand_understanding_json = $result->toArray();
        $brand->save();

        return $result;
    }

    /**
     * The user review/correction step: replace the curated brand-term
     * set (GEOly's "matching brand terms"). Terms are trimmed,
     * deduplicated (case-insensitive), and capped; the raw extraction
     * record is left untouched so the review stays auditable.
     *
     * @param  list<string>  $terms
     */
    public function updateTerms(Brand $brand, array $terms): Brand
    {
        $cleaned = [];
        foreach ($terms as $term) {
            $term = trim((string) $term);
            if ($term === '' || mb_strlen($term) > 120) {
                continue;
            }
            $key = mb_strtolower($term);
            if (! isset($cleaned[$key])) {
                $cleaned[$key] = $term;
            }
        }

        $brand->aliases = array_values(array_slice($cleaned, 0, $this->maxTerms()));
        $brand->save();

        return $brand;
    }

    /**
     * @param  list<DOMDocument>  $documents
     * @return list<string>
     */
    private function extractDomains(Brand $brand, FetchedWebsite $website, array $documents): array
    {
        $domains = [];
        $add = static function (?string $host) use (&$domains): void {
            $host = $host !== null ? mb_strtolower(trim($host)) : '';
            if ($host !== '' && ! in_array($host, $domains, true)) {
                $domains[] = $host;
            }
        };

        $add(parse_url($website->baseUrl, PHP_URL_HOST));
        if ($brand->website_url !== null) {
            $add(parse_url($brand->website_url, PHP_URL_HOST));
        }

        foreach ($documents as $document) {
            $xpath = new DOMXPath($document);
            $canonicals = $xpath->query("//link[translate(@rel, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')='canonical']/@href");
            if ($canonicals === false) {
                continue;
            }
            foreach ($canonicals as $href) {
                $add(parse_url((string) $href->nodeValue, PHP_URL_HOST));
            }
        }

        return $domains;
    }

    /**
     * @param  list<DOMDocument>  $documents
     * @return list<array{term: string, sources: list<string>}>
     */
    private function extractTerms(Brand $brand, array $documents): array
    {
        /** @var array<string, array{term: string, sources: list<string>}> $terms */
        $terms = [];
        $add = static function (string $term, string $source) use (&$terms): void {
            $term = self::cleanTerm($term);
            if ($term === null) {
                return;
            }
            $key = mb_strtolower($term);
            if (! isset($terms[$key])) {
                $terms[$key] = ['term' => $term, 'sources' => []];
            }
            if (! in_array($source, $terms[$key]['sources'], true)) {
                $terms[$key]['sources'][] = $source;
            }
        };

        // The brand name as entered is always term #1.
        $add($brand->name, 'brand-name');

        foreach ($documents as $index => $document) {
            $xpath = new DOMXPath($document);
            $isHomepage = $index === 0;

            // Title segments ("NovaHome — Smart Home, Simplified").
            $titles = $xpath->query('//title');
            if ($titles !== false) {
                foreach ($titles as $title) {
                    foreach (preg_split('/[-|·：:—–]/u', (string) $title->textContent) ?: [] as $segment) {
                        $add($segment, 'title');
                    }
                }
            }

            // H1s — usually the brand or its flagship line.
            $h1s = $xpath->query('//h1');
            if ($h1s !== false) {
                foreach ($h1s as $h1) {
                    $add((string) $h1->textContent, 'h1');
                }
            }

            // Meta keywords + description phrases (comma-separated).
            $metas = $xpath->query("//meta[translate(@name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')='keywords']/@content");
            if ($metas !== false) {
                foreach ($metas as $content) {
                    foreach (explode(',', (string) $content->nodeValue) as $keyword) {
                        $add($keyword, 'meta-keywords');
                    }
                }
            }

            // Nav text, homepage only (subpage navs repeat the same links).
            if ($isHomepage) {
                $navLinks = $xpath->query('//nav//a');
                if ($navLinks !== false) {
                    foreach ($navLinks as $link) {
                        $add((string) $link->textContent, 'nav');
                    }
                }
            }
        }

        return array_values(array_slice($terms, 0, $this->maxTerms()));
    }

    /**
     * @param  list<DOMDocument>  $documents
     * @return list<string>
     */
    private function extractTopicSeeds(array $documents): array
    {
        $seeds = [];
        $add = static function (string $seed) use (&$seeds): void {
            $seed = self::cleanTerm($seed, 60);
            if ($seed === null) {
                return;
            }
            $key = mb_strtolower($seed);
            if (! isset($seeds[$key])) {
                $seeds[$key] = $seed;
            }
        };

        foreach ($documents as $document) {
            $xpath = new DOMXPath($document);

            // h2/h3 headings are the product-line signal on most sites.
            $headings = $xpath->query('//h2 | //h3');
            if ($headings !== false) {
                foreach ($headings as $heading) {
                    $add((string) $heading->textContent);
                }
            }

            // Link text on the homepage (product cards, feature lists).
            $links = $xpath->query('//a');
            if ($links !== false) {
                foreach ($links as $link) {
                    if ($link instanceof DOMElement && $link->getAttribute('href') !== '') {
                        $add((string) $link->textContent);
                    }
                }
            }
        }

        return array_values(array_slice($seeds, 0, $this->maxTopicSeeds()));
    }

    /**
     * @param  list<DOMDocument>  $documents
     */
    private function extractDescription(array $documents): ?string
    {
        foreach ($documents as $document) {
            $xpath = new DOMXPath($document);
            $metas = $xpath->query("//meta[translate(@name, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz')='description']/@content");
            if ($metas !== false && $metas->length > 0) {
                $description = trim((string) $metas->item(0)->nodeValue);
                if ($description !== '') {
                    return mb_substr($description, 0, 500);
                }
            }
        }

        foreach ($documents as $document) {
            $xpath = new DOMXPath($document);
            $paragraphs = $xpath->query('//p');
            if ($paragraphs === false) {
                continue;
            }
            foreach ($paragraphs as $paragraph) {
                $text = trim(preg_replace('/\s+/u', ' ', (string) $paragraph->textContent) ?? '');
                if (mb_strlen($text) >= 20) {
                    return mb_substr($text, 0, 500);
                }
            }
        }

        return null;
    }

    /**
     * Normalize a candidate term: collapse whitespace, drop it when it
     * is a stopword, too short/long, or mostly punctuation. Returns
     * null for rejected candidates.
     */
    private static function cleanTerm(string $term, int $maxLength = 80): ?string
    {
        $term = trim(preg_replace('/\s+/u', ' ', $term) ?? '');
        if ($term === '' || mb_strlen($term) < 2 || mb_strlen($term) > $maxLength) {
            return null;
        }
        // Drop strings that are mostly punctuation / numbers.
        $letters = preg_replace('/[^\p{L}]/u', '', $term) ?? '';
        if (mb_strlen($letters) < 2) {
            return null;
        }
        if (in_array(mb_strtolower($term), self::STOPWORDS, true)) {
            return null;
        }

        return $term;
    }

    private function maxTerms(): int
    {
        return max(1, (int) config('geovis.brand_understanding.max_terms', 20));
    }

    private function maxTopicSeeds(): int
    {
        return max(1, (int) config('geovis.brand_understanding.max_topic_seeds', 12));
    }
}
