<?php

namespace App\Services\GeoVis\Probing;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * Minimal safe HTTP wrapper for GEOVis's outbound requests (provider
 * APIs today, brand-website fetches in P4). Three guards, all enforced
 * here so no caller can skip them:
 *
 * - Host allowlist: only HTTPS URLs whose host is (a subdomain of) a
 *   configured host may be requested. The default list is the three
 *   provider hosts; P4 adds the website-fetch hosts via
 *   `geovis.outbound.allowed_hosts`.
 * - Response-size limit: responses whose declared or actual body exceeds
 *   `geovis.outbound.max_response_bytes` (default 5 MB) are rejected.
 * - Redirect guard: a redirect to a non-allowlisted host aborts the
 *   request instead of following it.
 *
 * Callers never touch the HTTP client directly: HttpClientFactory builds
 * pre-configured requests through here, and SafeHttpRequest sends them
 * through here.
 */
final class SafeHttp
{
    /** @var list<string> */
    private const DEFAULT_HOSTS = ['api.openai.com', 'api.deepseek.com', 'ark.cn-beijing.volces.com'];

    /**
     * @return list<string>
     */
    public function allowedHosts(): array
    {
        $hosts = config('geovis.outbound.allowed_hosts', self::DEFAULT_HOSTS);
        if (is_string($hosts)) {
            $hosts = explode(',', $hosts);
        }
        if (! is_array($hosts)) {
            return self::DEFAULT_HOSTS;
        }

        $normalized = array_values(array_unique(array_filter(array_map(
            static fn (mixed $host): string => mb_strtolower(trim((string) $host)),
            $hosts,
        ))));

        return $normalized !== [] ? $normalized : self::DEFAULT_HOSTS;
    }

    public function isAllowedUrl(string $url): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || mb_strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = mb_strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        if ($host === '') {
            return false;
        }

        foreach ($this->allowedHosts() as $allowedHost) {
            if ($host === $allowedHost || str_ends_with($host, '.'.$allowedHost)) {
                return true;
            }
        }

        return false;
    }

    public function assertAllowedUrl(string $url): void
    {
        if ($this->isAllowedUrl($url)) {
            return;
        }

        $host = (string) (parse_url(trim($url), PHP_URL_HOST) ?: '');

        throw new InvalidArgumentException(sprintf(
            'Refusing outbound request to non-allowlisted host: %s',
            $host !== '' ? $host : '(unparseable URL)',
        ));
    }

    public function maxResponseBytes(): int
    {
        return max(1, (int) config('geovis.outbound.max_response_bytes', 5 * 1024 * 1024));
    }

    public function timeoutSeconds(?int $override = null): int
    {
        return max(5, $override ?? (int) config('geovis.outbound.timeout_seconds', 60));
    }

    public function connectTimeoutSeconds(): int
    {
        return max(1, (int) config('geovis.outbound.connect_timeout_seconds', 10));
    }

    /**
     * A JSON request pre-configured with the auth token, timeouts, retry
     * policy, and the redirect + declared-size guards. The request is
     * only ever sent through send(), which enforces the allowlist and
     * the actual body size.
     */
    public function pendingRequest(string $apiKey, ?int $timeoutSeconds, int $attempts, int $retrySleepMs): PendingRequest
    {
        $maxBytes = $this->maxResponseBytes();

        return Http::acceptJson()
            ->asJson()
            ->withToken($apiKey)
            ->timeout($this->timeoutSeconds($timeoutSeconds))
            ->connectTimeout($this->connectTimeoutSeconds())
            ->retry(max(1, $attempts), max(0, $retrySleepMs), throw: false)
            ->withOptions([
                'allow_redirects' => [
                    'max' => 5,
                    'strict' => true,
                    'on_redirect' => function ($request, $response, $uri): void {
                        if (! $this->isAllowedUrl((string) $uri)) {
                            throw new RuntimeException('Refusing redirect to a non-allowlisted host.');
                        }
                    },
                ],
                'on_headers' => function (ResponseInterface $response) use ($maxBytes): void {
                    $declared = $response->getHeaderLine('Content-Length');
                    if ($declared !== '' && (int) $declared > $maxBytes) {
                        throw new RuntimeException(sprintf(
                            'Response declares %d bytes, over the %d-byte limit.',
                            (int) $declared,
                            $maxBytes,
                        ));
                    }
                },
            ]);
    }

    /**
     * @param  array<string, mixed>  $data  Query params for GET, JSON body otherwise.
     */
    public function send(PendingRequest $request, string $method, string $url, array $data = []): Response
    {
        $this->assertAllowedUrl($url);

        $response = match (mb_strtoupper($method)) {
            'GET' => $request->get($url, $data),
            'POST' => $request->post($url, $data),
            'DELETE' => $request->delete($url, $data),
            default => $request->send($method, $url),
        };

        if (strlen($response->body()) > $this->maxResponseBytes()) {
            throw new RuntimeException(sprintf(
                'Response body exceeds the %d-byte limit.',
                $this->maxResponseBytes(),
            ));
        }

        return $response;
    }
}
