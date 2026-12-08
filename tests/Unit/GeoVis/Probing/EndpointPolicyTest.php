<?php

namespace Tests\Unit\GeoVis\Probing;

use App\Services\GeoVis\Probing\EndpointPolicy;
use PHPUnit\Framework\TestCase;

class EndpointPolicyTest extends TestCase
{
    private EndpointPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->policy = new EndpointPolicy;
    }

    public function test_accepts_model_api_for_the_three_provider_hosts(): void
    {
        $this->assertTrue($this->policy->acceptsModelApi('openai', 'https://api.openai.com/v1'));
        $this->assertTrue($this->policy->acceptsModelApi('deepseek', 'https://api.deepseek.com'));
        $this->assertTrue($this->policy->acceptsModelApi('ark', 'https://ark.cn-beijing.volces.com/api/v3'));
    }

    public function test_accepts_model_api_for_subdomains_of_provider_hosts(): void
    {
        $this->assertTrue($this->policy->acceptsModelApi('openai', 'https://foo.openai.com/v1'));
        $this->assertTrue($this->policy->acceptsModelApi('ark', 'https://volces.com/api'));
    }

    public function test_rejects_wrong_provider_binding(): void
    {
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'https://api.deepseek.com'));
        $this->assertFalse($this->policy->acceptsModelApi('deepseek', 'https://api.openai.com/v1'));
        $this->assertFalse($this->policy->acceptsModelApi('ark', 'https://api.openai.com/v1'));
    }

    public function test_rejects_lookalike_hosts(): void
    {
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'https://api.openai.com.evil.com/v1'));
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'https://notopenai.com/v1'));
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'https://evil.com'));
    }

    public function test_rejects_plain_http_and_embedded_credentials(): void
    {
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'http://api.openai.com/v1'));
        $this->assertFalse($this->policy->acceptsModelApi('openai', 'https://user:pass@api.openai.com/v1'));
    }

    public function test_rejects_unknown_binding_types(): void
    {
        $this->assertFalse($this->policy->acceptsModelApi('gemini', 'https://generativelanguage.googleapis.com/v1'));
    }

    public function test_accepts_search_api_on_provider_hosts_only(): void
    {
        $this->assertTrue($this->policy->acceptsSearchApi('https://api.openai.com/v1/responses'));
        $this->assertTrue($this->policy->acceptsSearchApi('https://api.deepseek.com/responses'));
        // The third-party search API (feedcoopapi) was dropped with the
        // search-custom client: it is not an allowlisted host.
        $this->assertFalse($this->policy->acceptsSearchApi('https://open.feedcoopapi.com/search_api/web_search'));
        $this->assertFalse($this->policy->acceptsSearchApi('https://evil.com/search'));
    }

    public function test_same_origin_compares_scheme_host_and_port(): void
    {
        $this->assertTrue($this->policy->sameOrigin('https://api.openai.com/v1', 'https://api.openai.com/v1/responses'));
        $this->assertTrue($this->policy->sameOrigin('https://api.openai.com:443/a', 'https://api.openai.com/b'));
        $this->assertFalse($this->policy->sameOrigin('https://api.openai.com/a', 'https://api.deepseek.com/a'));
        $this->assertFalse($this->policy->sameOrigin('https://api.openai.com/a', 'http://api.openai.com/a'));
        $this->assertFalse($this->policy->sameOrigin('https://api.openai.com:8443/a', 'https://api.openai.com/a'));
        $this->assertFalse($this->policy->sameOrigin('not a url', 'https://api.openai.com/a'));
    }
}
