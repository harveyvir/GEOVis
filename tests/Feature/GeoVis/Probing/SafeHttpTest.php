<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Services\GeoVis\Probing\SafeHttp;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class SafeHttpTest extends TestCase
{
    private SafeHttp $safeHttp;

    protected function setUp(): void
    {
        parent::setUp();

        $this->safeHttp = new SafeHttp;
    }

    public function test_default_allowlist_is_the_three_provider_hosts(): void
    {
        $this->assertSame(
            ['api.openai.com', 'api.deepseek.com', 'ark.cn-beijing.volces.com'],
            $this->safeHttp->allowedHosts(),
        );
    }

    public function test_is_allowed_url_accepts_provider_hosts_and_subdomains(): void
    {
        $this->assertTrue($this->safeHttp->isAllowedUrl('https://api.openai.com/v1/responses'));
        $this->assertTrue($this->safeHttp->isAllowedUrl('https://api.deepseek.com/responses'));
        $this->assertTrue($this->safeHttp->isAllowedUrl('https://ark.cn-beijing.volces.com/api/v3/responses'));
        $this->assertTrue($this->safeHttp->isAllowedUrl('https://sub.api.openai.com/x'));
    }

    public function test_is_allowed_url_rejects_other_hosts_plain_http_and_lookalikes(): void
    {
        $this->assertFalse($this->safeHttp->isAllowedUrl('https://evil.com/x'));
        $this->assertFalse($this->safeHttp->isAllowedUrl('http://api.openai.com/v1'));
        $this->assertFalse($this->safeHttp->isAllowedUrl('https://api.openai.com.evil.com/v1'));
        $this->assertFalse($this->safeHttp->isAllowedUrl('https://user:pass@api.openai.com/v1'));
    }

    public function test_send_rejects_a_non_allowlisted_url_before_any_request(): void
    {
        Http::fake();

        $this->expectException(InvalidArgumentException::class);

        try {
            $this->safeHttp->send(Http::acceptJson(), 'POST', 'https://evil.example.com/x', []);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_send_rejects_an_oversized_response(): void
    {
        config()->set('geovis.outbound.max_response_bytes', 10);
        Http::fake(['*' => Http::response(str_repeat('x', 11), 200)]);

        $this->expectException(RuntimeException::class);

        $this->safeHttp->send(Http::acceptJson(), 'POST', 'https://api.openai.com/v1/responses', []);
    }

    public function test_send_returns_the_response_within_the_limit(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $response = $this->safeHttp->send(Http::acceptJson(), 'POST', 'https://api.openai.com/v1/responses', ['model' => 'gpt-5']);

        $this->assertTrue($response->successful());
        $this->assertTrue($response->json('ok'));
    }
}
