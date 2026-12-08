<?php

namespace App\Services\GeoVis\Probing;

/**
 * Pure URL allowlist for provider endpoints. A URL is trusted only when
 * it is HTTPS, carries no embedded credentials, and its host is one of
 * the provider domains (or a subdomain of one).
 *
 * Hosts are matched by suffix, so `api.openai.com`,
 * `api.deepseek.com`, and `ark.cn-beijing.volces.com` all pass, while
 * lookalikes such as `api.openai.com.evil.com` do not.
 */
final class EndpointPolicy
{
    /** @var array<string, list<string>> binding type => trusted host suffixes */
    private const MODEL_HOSTS = [
        'ark' => ['volces.com'],
        'deepseek' => ['deepseek.com'],
        'openai' => ['openai.com'],
    ];

    public function acceptsModelApi(string $bindingType, string $url): bool
    {
        return $this->isTrustedHttpsUrl($url, self::MODEL_HOSTS[$bindingType] ?? []);
    }

    /**
     * GEOVis has no third-party search API — web search rides the
     * providers' own Responses endpoints — so the search allowlist is
     * the same provider-host set as the model APIs.
     */
    public function acceptsSearchApi(string $url): bool
    {
        return $this->isTrustedHttpsUrl($url, ['volces.com', 'deepseek.com', 'openai.com']);
    }

    public function sameOrigin(string $firstUrl, string $secondUrl): bool
    {
        $first = $this->originOf($firstUrl);
        $second = $this->originOf($secondUrl);

        return $first !== null && $first === $second;
    }

    /**
     * @param  list<string>  $trustedHosts
     */
    private function isTrustedHttpsUrl(string $url, array $trustedHosts): bool
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || mb_strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = $this->normalizedHost($parts);
        if ($host === null) {
            return false;
        }

        foreach ($trustedHosts as $trustedHost) {
            if ($host === $trustedHost || str_ends_with($host, '.'.$trustedHost)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $parts
     */
    private function normalizedHost(array $parts): ?string
    {
        $host = mb_strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        return $host !== '' ? $host : null;
    }

    private function originOf(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return null;
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        $host = $this->normalizedHost($parts);
        if ($scheme === '' || $host === null) {
            return null;
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme.'://'.$host.':'.$port;
    }
}
