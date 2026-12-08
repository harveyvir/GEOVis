<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use InvalidArgumentException;

/**
 * The single home of the website fetcher's SSRF guards. Brand websites
 * are user-supplied URLs on arbitrary public hosts, so SafeHttp's
 * provider allowlist cannot cover them — this guard is the fetcher's
 * own path, kept in one testable class:
 *
 * - Only http/https, no userinfo, no port tricks (explicit ports are
 *   allowed — they are not an SSRF vector once the IP is public).
 * - The host must resolve, and EVERY resolved address must be public:
 *   literal IPs are checked directly, hostnames are resolved through
 *   the injected HostResolver and every A/AAAA record is checked. A
 *   hostname that resolves to a mix of public + private addresses is
 *   rejected outright (fail closed — the fetcher cannot control which
 *   address the HTTP client picks).
 * - Unresolvable hosts are rejected (fail closed).
 *
 * Redirect targets go through the same guard (WebsiteFetcher wires it
 * into Guzzle's on_redirect), so a public URL cannot bounce the fetch
 * onto an internal address.
 */
class UrlGuard
{
    /**
     * IPv4 ranges that are never a public website: private, loopback,
     * link-local, CGNAT, documentation, multicast, reserved.
     *
     * @var list<string>
     */
    private const IPV4_BLOCKED_CIDRS = [
        '0.0.0.0/8', // "this network"
        '10.0.0.0/8',
        '100.64.0.0/10', // CGNAT
        '127.0.0.0/8', // loopback
        '169.254.0.0/16', // link-local (cloud metadata lives here)
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24', // TEST-NET-1 (documentation)
        '192.168.0.0/16',
        '198.18.0.0/15', // benchmarking
        '198.51.100.0/24', // TEST-NET-2
        '203.0.113.0/24', // TEST-NET-3
        '224.0.0.0/4', // multicast
        '240.0.0.0/4', // reserved + broadcast
    ];

    /**
     * IPv6 ranges that are never a public website.
     *
     * @var list<string>
     */
    private const IPV6_BLOCKED_CIDRS = [
        '::1/128', // loopback
        '::/128', // unspecified
        '64:ff9b:1::/48', // local-use
        '100::/64', // discard-only
        '2001::/32', // Teredo
        '2001:db8::/32', // documentation
        '2002::/16', // 6to4
        'fc00::/7', // unique-local
        'fe80::/10', // link-local
        'ff00::/8', // multicast
    ];

    // No `= new HostResolver` default: Laravel's container uses a
    // constructor default instead of resolving the binding, which
    // would silently ignore a stubbed resolver in tests.
    public function __construct(private readonly HostResolver $resolver) {}

    /**
     * @throws InvalidArgumentException when the URL must not be fetched.
     */
    public function assertSafeUrl(string $url): void
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('Refusing to fetch an unparseable URL.');
        }

        $scheme = mb_strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new InvalidArgumentException(sprintf(
                'Refusing to fetch URL with scheme "%s": only http/https are allowed.',
                $scheme !== '' ? $scheme : '(none)',
            ));
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Refusing to fetch a URL with embedded credentials.');
        }

        $host = mb_strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));
        // parse_url() keeps the brackets on IPv6 literal hosts.
        $host = trim($host, '[]');
        if ($host === '') {
            throw new InvalidArgumentException('Refusing to fetch a URL without a host.');
        }

        $addresses = $this->addressesForHost($host);
        if ($addresses === []) {
            throw new InvalidArgumentException(sprintf(
                'Refusing to fetch "%s": the host does not resolve.',
                $host,
            ));
        }

        foreach ($addresses as $address) {
            if (! $this->isPublicIp($address)) {
                throw new InvalidArgumentException(sprintf(
                    'Refusing to fetch "%s": it resolves to non-public address %s.',
                    $host,
                    $address,
                ));
            }
        }
    }

    public function isSafeUrl(string $url): bool
    {
        try {
            $this->assertSafeUrl($url);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    private function addressesForHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        return $this->resolver->resolve($host);
    }

    public function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return ! $this->inAnyCidr($ip, self::IPV4_BLOCKED_CIDRS);
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return ! $this->inAnyCidr($ip, self::IPV6_BLOCKED_CIDRS);
        }

        return false;
    }

    /**
     * @param  list<string>  $cidrs
     */
    private function inAnyCidr(string $ip, array $cidrs): bool
    {
        $binary = inet_pton($ip);
        if ($binary === false) {
            return true;
        }

        foreach ($cidrs as $cidr) {
            [$network, $prefix] = explode('/', $cidr, 2);
            $networkBinary = inet_pton($network);
            if ($networkBinary === false || strlen($networkBinary) !== strlen($binary)) {
                continue;
            }

            $prefix = (int) $prefix;
            $fullBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;

            if (substr($binary, 0, $fullBytes) !== substr($networkBinary, 0, $fullBytes)) {
                continue;
            }
            if ($remainingBits === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($binary[$fullBytes]) & $mask) === (ord($networkBinary[$fullBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
