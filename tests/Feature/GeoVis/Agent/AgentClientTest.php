<?php

namespace Tests\Feature\GeoVis\Agent;

use App\Models\Setting;
use App\Services\GeoVis\AgentClient;
use App\Services\GeoVis\AgentUnreachableException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `AgentClient`: URL default (host.docker.internal, not the
 * container's loopback) and token precedence — env, then the
 * `agent.token` setting, then the token the agent generated into
 * its own config file (bind-mounted at collectors/agent.json).
 */
class AgentClientTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    private string $agentUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/geovis-agent-client-test-'.Str::random(8);
        File::makeDirectory($this->tmp, 0755, true);
        config()->set('collectors.agent.token', null);
        config()->set('collectors.agent.token_file', $this->tmp.'/agent.json');
        $this->agentUrl = rtrim((string) config('collectors.agent.url'), '/');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    public function test_default_url_points_at_host_not_container_loopback(): void
    {
        $this->assertSame('http://host.docker.internal:18900', config('collectors.agent.url'));
        $this->assertSame('http://host.docker.internal:18900', (new AgentClient)->url());
    }

    public function test_token_reads_agent_config_file(): void
    {
        File::put($this->tmp.'/agent.json', json_encode(['token' => 'file-token']));

        $this->assertSame('file-token', (new AgentClient)->token());
    }

    public function test_env_token_wins_over_agent_config_file(): void
    {
        File::put($this->tmp.'/agent.json', json_encode(['token' => 'file-token']));
        config()->set('collectors.agent.token', 'env-token');

        $this->assertSame('env-token', (new AgentClient)->token());
    }

    public function test_setting_token_wins_over_agent_config_file(): void
    {
        File::put($this->tmp.'/agent.json', json_encode(['token' => 'file-token']));
        Setting::set('agent.token', 'setting-token');

        $this->assertSame('setting-token', (new AgentClient)->token());
    }

    public function test_missing_or_broken_agent_config_file_means_no_token(): void
    {
        $this->assertNull((new AgentClient)->token());

        File::put($this->tmp.'/agent.json', 'not json at all');

        $this->assertNull((new AgentClient)->token());
    }

    public function test_open_browser_posts_to_agent(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/open-browser' => Http::response([
                'account_id' => 'account-0', 'browser_running' => true, 'already_running' => false,
            ], 200),
        ]);

        $result = (new AgentClient)->openBrowser('account-0');

        $this->assertSame('account-0', $result['account_id']);
        $this->assertTrue($result['browser_running']);
        $this->assertFalse($result['already_running']);
    }

    public function test_open_browser_unreachable_throws(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->expectException(AgentUnreachableException::class);

        (new AgentClient)->openBrowser('account-0');
    }

    public function test_session_returns_agent_payload(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/session' => Http::response([
                'account_id' => 'account-0', 'connected' => true, 'reason' => null, 'browser_running' => true,
            ], 200),
        ]);

        $result = (new AgentClient)->session('account-0');

        $this->assertSame('account-0', $result['account_id']);
        $this->assertTrue($result['connected']);
        $this->assertTrue($result['browser_running']);
    }

    public function test_session_returns_null_when_agent_down_or_check_fails(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $this->assertNull((new AgentClient)->session('account-0'));

        Http::fake([
            $this->agentUrl.'/accounts/account-0/session' => Http::response(['error' => 'The session check failed'], 502),
        ]);
        $this->assertNull((new AgentClient)->session('account-0'));
    }
}
