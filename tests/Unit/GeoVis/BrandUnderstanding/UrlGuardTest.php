<?php

namespace Tests\Unit\GeoVis\BrandUnderstanding;

use App\Services\GeoVis\BrandUnderstanding\HostResolver;
use App\Services\GeoVis\BrandUnderstanding\UrlGuard;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SSRF guard: scheme, userinfo, resolvability, and every resolved
 * address must be public. DNS is stubbed — the guard never touches a
 * real resolver in tests.
 */
class UrlGuardTest extends TestCase
{
    private function guardWith(array $dnsMap): UrlGuard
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

        return new UrlGuard($resolver);
    }

    public function test_allows_public_ip_literals(): void
    {
        $guard = $this->guardWith([]);

        $this->assertTrue($guard->isSafeUrl('https://93.184.216.34/'));
        $this->assertTrue($guard->isSafeUrl('http://8.8.8.8/about'));
        $this->assertTrue($guard->isSafeUrl('https://[2606:4700:4700::1111]/'));
    }

    public function test_allows_hostname_resolving_to_public_ip(): void
    {
        $guard = $this->guardWith(['novahome.example.com' => ['93.184.216.34']]);

        $this->assertTrue($guard->isSafeUrl('https://novahome.example.com/'));
    }

    #[DataProvider('privateIpProvider')]
    public function test_rejects_private_ip_literals(string $ip): void
    {
        $guard = $this->guardWith([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-public address');
        $guard->assertSafeUrl("http://{$ip}/");
    }

    /**
     * @return list<array{string}>
     */
    public static function privateIpProvider(): array
    {
        return [
            ['127.0.0.1'], // loopback
            ['10.0.0.5'],
            ['172.16.0.1'],
            ['172.31.255.255'],
            ['192.168.1.1'],
            ['169.254.169.254'], // cloud metadata
            ['0.0.0.0'],
            ['100.64.0.1'], // CGNAT
            ['192.0.2.1'], // documentation
            ['[::1]'],
            ['[fe80::1]'], // link-local
            ['[fc00::1]'], // unique-local
            ['[2001:db8::1]'], // documentation
        ];
    }

    public function test_rejects_hostname_resolving_to_private_ip(): void
    {
        $guard = $this->guardWith(['evil.example.com' => ['10.1.2.3']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-public address');
        $guard->assertSafeUrl('https://evil.example.com/');
    }

    public function test_rejects_hostname_with_mixed_public_and_private_addresses(): void
    {
        // Fail closed: the HTTP client may pick either address.
        $guard = $this->guardWith(['mixed.example.com' => ['93.184.216.34', '192.168.0.1']]);

        $this->expectException(InvalidArgumentException::class);
        $guard->assertSafeUrl('https://mixed.example.com/');
    }

    public function test_rejects_unresolvable_hostname(): void
    {
        $guard = $this->guardWith([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not resolve');
        $guard->assertSafeUrl('https://nonexistent.invalid/');
    }

    #[DataProvider('badSchemeProvider')]
    public function test_rejects_non_http_schemes(string $url): void
    {
        $guard = $this->guardWith([]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only http/https are allowed');
        $guard->assertSafeUrl($url);
    }

    /**
     * @return list<array{string}>
     */
    public static function badSchemeProvider(): array
    {
        return [
            ['ftp://93.184.216.34/file'],
            ['file:///etc/passwd'],
            ['gopher://93.184.216.34/'],
            ['javascript:alert(1)'],
            ['novahome.example.com/'],
            ['//novahome.example.com/'],
        ];
    }

    public function test_rejects_embedded_credentials(): void
    {
        $guard = $this->guardWith(['novahome.example.com' => ['93.184.216.34']]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('embedded credentials');
        $guard->assertSafeUrl('https://user:pass@novahome.example.com/');
    }

    public function test_rejects_url_without_host(): void
    {
        $guard = $this->guardWith([]);

        $this->expectException(InvalidArgumentException::class);
        $guard->assertSafeUrl('https:///no-host');
    }

    public function test_is_public_ip(): void
    {
        $guard = $this->guardWith([]);

        $this->assertTrue($guard->isPublicIp('93.184.216.34'));
        $this->assertTrue($guard->isPublicIp('2606:4700:4700::1111'));
        $this->assertFalse($guard->isPublicIp('127.0.0.1'));
        $this->assertFalse($guard->isPublicIp('10.1.2.3'));
        $this->assertFalse($guard->isPublicIp('::1'));
        $this->assertFalse($guard->isPublicIp('not-an-ip'));
    }
}
