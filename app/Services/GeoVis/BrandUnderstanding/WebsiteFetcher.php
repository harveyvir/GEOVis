<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Fetches a brand website: the homepage plus up to N same-domain
 * about/product pages discovered from homepage links (cap: 5 pages
 * by default, `geovis.brand_understanding.max_pages`).
 *
 * SSRF hardening (user-supplied URLs — see UrlGuard for the rules):
 * every URL — the starting URL, every discovered subpage, and every
 * redirect target — passes UrlGuard before it is requested. Redirects
 * are capped (default 3), each request times out (default 10s), and
 * each body is capped (default 2 MB, checked on the declared
 * Content-Length and again on the actual body, since Http::fake and
 * chunked responses bypass the header check).
 *
 * This fetcher deliberately does NOT use SafeHttp: SafeHttp's host
 * allowlist is for the three provider APIs, and a brand website can
 * be any public host. The two paths have different trust models —
 * allowlist for known APIs, public-IP-only resolution for arbitrary
 * websites — so they stay separate.
 *
 * A failed homepage aborts the fetch (nothing to understand without
 * it); a failed subpage is recorded in FetchedWebsite::$skipped and
 * the fetch continues with the remaining pages.
 */
class WebsiteFetcher
{
    /**
     * Subpage paths worth following first: about / product / feature
     * pages carry the brand terms and topic seeds; legal, auth, and
     * asset pages do not.
     *
     * @var list<string>
     */
    private const PREFERRED_PATH_HINTS = [
        'about', 'product', 'feature', 'solution', 'service',
        'pricing', 'company', 'technology', 'platform', 'category',
    ];

    /** @var list<string> */
    private const SKIPPED_PATH_HINTS = [
        'login', 'signin', 'signup', 'register', 'cart', 'checkout',
        'privacy', 'terms', 'legal', 'cookie', 'sitemap', 'feed',
        'wp-admin', 'wp-content', 'assets', 'static',
    ];

    // No `= new UrlGuard` default: Laravel's container uses a
    // constructor default instead of resolving the binding, which
    // would silently ignore a stubbed resolver in tests.
    public function __construct(private readonly UrlGuard $guard) {}

    /**
     * @throws WebsiteFetchException when the homepage cannot be fetched.
     */
    public function fetch(string $url): FetchedWebsite
    {
        $url = trim($url);
        try {
            $this->guard->assertSafeUrl($url);
        } catch (InvalidArgumentException $e) {
            throw new WebsiteFetchException($e->getMessage(), 0, $e);
        }

        $homepage = $this->fetchPage($url);
        if ($homepage === null) {
            throw new WebsiteFetchException(sprintf(
                'Could not fetch the brand website homepage: %s',
                $url,
            ));
        }

        $pages = [$homepage];
        $skipped = [];
        $maxPages = $this->maxPages();

        foreach ($this->discoverSubpages($homepage) as $subpageUrl) {
            if (count($pages) >= $maxPages) {
                break;
            }
            try {
                $page = $this->fetchPage($subpageUrl);
                if ($page === null) {
                    $skipped[] = sprintf('%s (no usable page)', $subpageUrl);

                    continue;
                }
                $pages[] = $page;
            } catch (WebsiteFetchException $e) {
                $skipped[] = sprintf('%s (%s)', $subpageUrl, $e->getMessage());
            }
        }

        return new FetchedWebsite($url, $pages, $skipped);
    }

    /**
     * Fetch one page. Returns null when the response is not a usable
     * HTML page (non-200, non-HTML content type); throws on guard
     * refusals, oversized bodies, and transport failures.
     *
     * @throws WebsiteFetchException
     */
    private function fetchPage(string $url): ?FetchedPage
    {
        try {
            $this->guard->assertSafeUrl($url);
            $response = $this->request($url);
        } catch (InvalidArgumentException $e) {
            throw new WebsiteFetchException($e->getMessage(), 0, $e);
        } catch (ConnectionException $e) {
            // Laravel converts Guzzle connect/redirect failures
            // (incl. the redirect-limit breach) into ConnectionException.
            throw new WebsiteFetchException(sprintf(
                'Request to %s failed: %s',
                $url,
                $e->getMessage(),
            ), 0, $e);
        } catch (TransferException $e) {
            throw new WebsiteFetchException(sprintf(
                'Request to %s failed: %s',
                $url,
                $e->getMessage(),
            ), 0, $e);
        }

        if ($response->status() !== 200) {
            return null;
        }

        $contentType = mb_strtolower($response->header('Content-Type'));
        if ($contentType !== '' && ! str_contains($contentType, 'html')) {
            return null;
        }

        $body = $response->body();
        if (strlen($body) > $this->maxBodyBytes()) {
            throw new WebsiteFetchException(sprintf(
                'Response from %s exceeds the %d-byte body limit.',
                $url,
                $this->maxBodyBytes(),
            ));
        }

        $effectiveUri = $response->effectiveUri();

        return new FetchedPage(
            $effectiveUri !== null ? (string) $effectiveUri : $url,
            $response->status(),
            $body,
        );
    }

    private function request(string $url): Response
    {
        return Http::withUserAgent('GEOVis/0.1 (+https://github.com/mhd0528/GEOVis)')
            ->timeout($this->timeoutSeconds())
            ->connectTimeout(min(5, $this->timeoutSeconds()))
            ->withOptions($this->httpOptions())
            ->get($url);
    }

    /**
     * The Guzzle options every fetch sends: the redirect cap + the
     * redirect-target guard + the declared-size guard. Public so tests
     * can drive real Guzzle with the fetcher's own options (Http::fake
     * never exercises redirects) and invoke the guard closures
     * directly.
     *
     * @return array<string, mixed>
     */
    public function httpOptions(): array
    {
        $maxBytes = $this->maxBodyBytes();
        $guard = $this->guard;

        return [
            'allow_redirects' => [
                'max' => $this->maxRedirects(),
                'strict' => true,
                'on_redirect' => static function ($request, $response, $uri) use ($guard): void {
                    // A public URL must not bounce the fetch onto an
                    // internal address: every redirect target passes
                    // the same guard as the starting URL.
                    $guard->assertSafeUrl((string) $uri);
                },
            ],
            'on_headers' => static function ($response) use ($maxBytes): void {
                $declared = $response->getHeaderLine('Content-Length');
                if ($declared !== '' && (int) $declared > $maxBytes) {
                    throw new WebsiteFetchException(sprintf(
                        'Response declares %d bytes, over the %d-byte limit.',
                        (int) $declared,
                        $maxBytes,
                    ));
                }
            },
        ];
    }

    /**
     * Same-domain links from the homepage, preferred paths first, in
     * document order within each group. The homepage itself, fragments,
     * non-http(s) links, and off-domain links are excluded.
     *
     * @return list<string>
     */
    public function discoverSubpages(FetchedPage $homepage): array
    {
        $baseHost = mb_strtolower((string) (parse_url($homepage->url, PHP_URL_HOST) ?? ''));
        if ($baseHost === '') {
            return [];
        }

        $document = HtmlParser::document($homepage->html);
        $preferred = [];
        $other = [];

        foreach ($document->getElementsByTagName('a') as $anchor) {
            $href = trim((string) $anchor->getAttribute('href'));
            if ($href === '' || str_starts_with($href, '#')) {
                continue;
            }

            $absolute = $this->resolveUrl($homepage->url, $href);
            if ($absolute === null) {
                continue;
            }

            $host = mb_strtolower((string) (parse_url($absolute, PHP_URL_HOST) ?? ''));
            if ($host !== $baseHost && ! str_ends_with($host, '.'.$baseHost)) {
                continue;
            }

            // Strip the fragment: #section links are the same page.
            $absolute = (string) strtok($absolute, '#');
            if ($absolute === $homepage->url || isset($preferred[$absolute]) || isset($other[$absolute])) {
                continue;
            }

            $path = mb_strtolower((string) (parse_url($absolute, PHP_URL_PATH) ?? ''));
            if ($this->pathMatches($path, self::SKIPPED_PATH_HINTS)) {
                continue;
            }

            if ($this->pathMatches($path, self::PREFERRED_PATH_HINTS)) {
                $preferred[$absolute] = true;
            } else {
                $other[$absolute] = true;
            }
        }

        return array_merge(array_keys($preferred), array_keys($other));
    }

    /**
     * Resolve a possibly-relative href against a base URL. Returns null
     * for non-http(s) targets (mailto:, tel:, javascript:, data:).
     */
    public function resolveUrl(string $base, string $href): ?string
    {
        $href = trim($href);
        if ($href === '') {
            return null;
        }

        $scheme = mb_strtolower((string) (parse_url($href, PHP_URL_SCHEME) ?? ''));
        if ($scheme !== '' && $scheme !== 'http' && $scheme !== 'https') {
            return null;
        }

        if ($scheme === 'http' || $scheme === 'https') {
            return $href;
        }

        $baseParts = parse_url($base);
        if (! is_array($baseParts) || ! isset($baseParts['scheme'], $baseParts['host'])) {
            return null;
        }

        $prefix = $baseParts['scheme'].'://'.$baseParts['host'];
        if (isset($baseParts['port'])) {
            $prefix .= ':'.$baseParts['port'];
        }

        if (str_starts_with($href, '//')) {
            return $baseParts['scheme'].':'.$href;
        }

        if (str_starts_with($href, '/')) {
            return $prefix.$href;
        }

        // Relative to the base path's directory.
        $basePath = (string) ($baseParts['path'] ?? '/');
        $directory = str_ends_with($basePath, '/')
            ? $basePath
            : substr($basePath, 0, strrpos($basePath, '/') + 1);

        return $prefix.$this->normalizePath($directory.$href);
    }

    private function normalizePath(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);

                continue;
            }
            $segments[] = $segment;
        }

        return '/'.implode('/', $segments);
    }

    /**
     * @param  list<string>  $hints
     */
    private function pathMatches(string $path, array $hints): bool
    {
        foreach ($hints as $hint) {
            if (str_contains($path, $hint)) {
                return true;
            }
        }

        return false;
    }

    private function maxPages(): int
    {
        return max(1, (int) config('geovis.brand_understanding.max_pages', 5));
    }

    private function timeoutSeconds(): int
    {
        return max(1, (int) config('geovis.brand_understanding.timeout_seconds', 10));
    }

    private function maxRedirects(): int
    {
        return max(0, (int) config('geovis.brand_understanding.max_redirects', 3));
    }

    private function maxBodyBytes(): int
    {
        return max(1, (int) config('geovis.brand_understanding.max_body_bytes', 2 * 1024 * 1024));
    }
}
