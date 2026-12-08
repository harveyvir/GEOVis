<?php

namespace Tests\Feature\GeoVis\BrandUnderstanding;

use App\Services\GeoVis\BrandUnderstanding\HostResolver;
use App\Services\GeoVis\BrandUnderstanding\UrlGuard;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetcher;
use App\Services\GeoVis\BrandUnderstanding\WebsiteFetchException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * WebsiteFetcher: homepage + same-domain subpage discovery (Http::fake),
 * the SSRF refusals, the body-size cap, and the redirect limit (real
 * Guzzle driven with the fetcher's own options — Http::fake never
 * exercises redirects).
 */
class WebsiteFetcherTest extends TestCase
{
    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/website/novahome/{$name}.html"));
    }

    private function fetcherWithDns(array $dnsMap): WebsiteFetcher
    {
        $resolver = new class($dnsMap) extends HostResolver
        {
            /** @param array<string, list<string>> $map */
            public function __construct(private readonly array $map) {}

            /** @return list<string> */
            public function resolve(string $host): array
            {
                return $this->map[$host] ?? [];
            }
        };

        return new WebsiteFetcher(new UrlGuard($resolver));
    }

    private function publicFetcher(): WebsiteFetcher
    {
        return $this->fetcherWithDns([
            'novahome.example.com' => ['93.184.216.34'],
            'example.com' => ['93.184.216.34'],
        ]);
    }

    public function test_fetches_homepage_and_discovers_subpages_up_to_the_cap(): void
    {
        Http::fake([
            'https://novahome.example.com/' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/about' => Http::response($this->fixture('about'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/products*' => Http::response($this->fixture('products'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);

        $website = $this->publicFetcher()->fetch('https://novahome.example.com/');

        // Homepage + 4 subpages (cap 5): about, products, lighting,
        // security — preferred paths first, in document order.
        $this->assertCount(5, $website->pages);
        $this->assertSame('https://novahome.example.com/', $website->pages[0]->url);
        $this->assertSame(
            [
                'https://novahome.example.com/',
                'https://novahome.example.com/about',
                'https://novahome.example.com/products',
                'https://novahome.example.com/products/lighting',
                'https://novahome.example.com/products/security',
            ],
            $website->urls(),
        );
        $this->assertSame([], $website->skipped);
    }

    public function test_skips_failed_subpages_and_continues(): void
    {
        Http::fake([
            'https://novahome.example.com/' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);

        $website = $this->publicFetcher()->fetch('https://novahome.example.com/');

        $this->assertCount(1, $website->pages);
        $this->assertNotEmpty($website->skipped);
    }

    public function test_homepage_failure_aborts_the_fetch(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $this->expectException(WebsiteFetchException::class);
        $this->expectExceptionMessage('Could not fetch the brand website homepage');
        $this->publicFetcher()->fetch('https://novahome.example.com/');
    }

    public function test_private_ip_host_is_rejected_without_a_request(): void
    {
        Http::fake();
        $fetcher = $this->fetcherWithDns(['internal.example.com' => ['127.0.0.1']]);

        $this->expectException(WebsiteFetchException::class);
        $this->expectExceptionMessage('non-public address');
        try {
            $fetcher->fetch('https://internal.example.com/');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_non_http_scheme_is_rejected(): void
    {
        Http::fake();

        $this->expectException(WebsiteFetchException::class);
        $this->expectExceptionMessage('only http/https are allowed');
        $this->publicFetcher()->fetch('ftp://novahome.example.com/file');
    }

    public function test_oversized_body_is_rejected(): void
    {
        config(['geovis.brand_understanding.max_body_bytes' => 100]);
        Http::fake(['*' => Http::response(str_repeat('x', 200), 200, ['Content-Type' => 'text/html'])]);

        $this->expectException(WebsiteFetchException::class);
        $this->expectExceptionMessage('exceeds the 100-byte body limit');
        $this->publicFetcher()->fetch('https://novahome.example.com/');
    }

    public function test_declared_oversized_body_is_rejected_by_the_header_guard(): void
    {
        config(['geovis.brand_understanding.max_body_bytes' => 100]);
        $options = $this->publicFetcher()->httpOptions();

        $this->expectException(WebsiteFetchException::class);
        $this->expectExceptionMessage('declares 200 bytes, over the 100-byte limit');
        $options['on_headers'](new GuzzleResponse(200, ['Content-Length' => '200']));
    }

    public function test_redirect_limit_is_enforced_by_real_guzzle(): void
    {
        config(['geovis.brand_understanding.max_redirects' => 3]);
        $fetcher = $this->publicFetcher();

        // Five chained redirects; the fetcher's own options cap the
        // follow at 3, so Guzzle must throw before the 200.
        $mock = new MockHandler([
            new GuzzleResponse(302, ['Location' => 'https://example.com/2']),
            new GuzzleResponse(302, ['Location' => 'https://example.com/3']),
            new GuzzleResponse(302, ['Location' => 'https://example.com/4']),
            new GuzzleResponse(302, ['Location' => 'https://example.com/5']),
            new GuzzleResponse(302, ['Location' => 'https://example.com/6']),
            new GuzzleResponse(200, [], 'final'),
        ]);
        $client = new Client(array_merge(
            ['handler' => HandlerStack::create($mock)],
            $fetcher->httpOptions(),
        ));

        $this->expectException(TooManyRedirectsException::class);
        $client->get('https://example.com/1');
    }

    public function test_redirect_to_private_ip_is_refused_by_the_redirect_guard(): void
    {
        $options = $this->publicFetcher()->httpOptions();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-public address');
        $options['allow_redirects']['on_redirect'](null, null, 'http://127.0.0.1/admin');
    }

    public function test_redirect_guard_allows_public_targets(): void
    {
        $options = $this->publicFetcher()->httpOptions();

        // Must not throw.
        $options['allow_redirects']['on_redirect'](null, null, 'https://example.com/next');
        $this->assertTrue(true);
    }

    public function test_resolve_url(): void
    {
        $fetcher = $this->publicFetcher();

        $this->assertSame(
            'https://novahome.example.com/about',
            $fetcher->resolveUrl('https://novahome.example.com/', '/about'),
        );
        $this->assertSame(
            'https://novahome.example.com/products/lighting',
            $fetcher->resolveUrl('https://novahome.example.com/products/', 'lighting'),
        );
        // RFC 3986: a base path without a trailing slash is a file, so
        // a relative link resolves against its parent directory.
        $this->assertSame(
            'https://novahome.example.com/lighting',
            $fetcher->resolveUrl('https://novahome.example.com/products', 'lighting'),
        );
        $this->assertSame(
            'https://cdn.example.com/x.png',
            $fetcher->resolveUrl('https://novahome.example.com/', '//cdn.example.com/x.png'),
        );
        $this->assertSame(
            'https://novahome.example.com/about',
            $fetcher->resolveUrl('https://novahome.example.com/', 'https://novahome.example.com/about'),
        );
        $this->assertNull($fetcher->resolveUrl('https://novahome.example.com/', 'mailto:hi@example.com'));
        $this->assertNull($fetcher->resolveUrl('https://novahome.example.com/', 'javascript:void(0)'));
        $this->assertNull($fetcher->resolveUrl('https://novahome.example.com/', ''));
    }
}
