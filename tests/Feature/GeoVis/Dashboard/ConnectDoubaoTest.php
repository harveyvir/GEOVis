<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Connect Doubao flow on the accounts page: per-account session
 * status, the Connect Doubao / Open browser to continue buttons, and
 * the session JSON the polling script reads.
 *
 * The agent HTTP is faked; the session state is never rendered from
 * the database — the page starts at Unknown and the script fetches
 * it, so a slow Chrome attach can never block page load.
 */
class ConnectDoubaoTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private string $agentUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();
        $this->agentUrl = rtrim((string) config('collectors.agent.url'), '/');

        $this->actingAs(User::factory()->create());
    }

    private function fakeHealthOnline(): void
    {
        Http::fake([
            $this->agentUrl.'/health' => Http::response([
                'status' => 'ok',
                'version' => 'agent-v1',
                'accounts' => ['account-0', 'account-1', 'account-2'],
                'current_job' => null,
            ], 200),
        ]);
    }

    private function fakeHealthOffline(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
    }

    private function makeWebRun(Prompt $prompt, string $account, string $status, Carbon $at, ?string $error = null): ProbeRun
    {
        $run = ProbeRun::query()->create([
            'keyword' => mb_substr($prompt->canonical_text, 0, 255),
            'provider_type' => ProbeRun::PROVIDER_DOUBAO_WEB,
            'assistant' => 'doubao',
            'channel' => ProbeRun::CHANNEL_WEB,
            'account_cohort' => $account,
            'prompt_id' => $prompt->id,
            'status' => $status,
            'answer_text' => $status === ProbeRun::STATUS_COMPLETED ? 'An answer.' : null,
            'completion_state' => $status === ProbeRun::STATUS_COMPLETED ? 'extracted' : 'error',
            'error_message' => $error,
            'completed_at' => $at,
        ]);
        $run->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $run;
    }

    public function test_accounts_page_shows_connect_button_and_unknown_session(): void
    {
        $this->fakeHealthOnline();

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Connect Doubao');
        $response->assertSee('Unknown');
        $response->assertSee('data-session-cell="account-0"', false);
    }

    public function test_accounts_page_shows_open_browser_after_login_failure(): void
    {
        $this->fakeHealthOnline();
        $prompt = $this->brand->prompts()->firstOrFail();
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_FAILED, now()->subHour(),
            'Doubao is not authenticated in profile /tmp/p; log in with this same profile first');

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Open browser to continue');
    }

    public function test_open_browser_post_redirects_with_flash_when_browser_opens(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/open-browser' => Http::response([
                'account_id' => 'account-0', 'browser_running' => true, 'already_running' => false,
            ], 200),
        ]);

        $response = $this->post(route('dashboard.accounts.open-browser', ['account' => 'account-0']));

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_status');
        $response->assertSessionHas('agent_status', fn ($message) => str_contains((string) $message, 'browser for account-0 is open'));
    }

    public function test_open_browser_post_when_agent_offline_redirects_with_plain_error(): void
    {
        $this->fakeHealthOffline();

        $response = $this->post(route('dashboard.accounts.open-browser', ['account' => 'account-0']));

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_error');
        $response->assertSessionHas('agent_error', fn ($message) => str_contains((string) $message, 'not running right now'));
    }

    public function test_open_browser_post_maps_chrome_not_found_to_plain_language(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/open-browser' => Http::response([
                'error' => 'Chrome not found; set CHROME_PATH',
            ], 502),
        ]);

        $response = $this->post(route('dashboard.accounts.open-browser', ['account' => 'account-0']));

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_error');
        $response->assertSessionHas('agent_error', fn ($message) => str_contains((string) $message, 'Chrome could not be found'));
        $response->assertSessionHas('agent_error', fn ($message) => ! str_contains((string) $message, 'CHROME_PATH'));
    }

    public function test_open_browser_post_as_json_returns_agent_payload(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/open-browser' => Http::response([
                'account_id' => 'account-0', 'browser_running' => true, 'already_running' => true,
            ], 200),
        ]);

        $response = $this->postJson(route('dashboard.accounts.open-browser', ['account' => 'account-0']));

        $response->assertOk();
        $response->assertJsonPath('account_id', 'account-0');
        $response->assertJsonPath('already_running', true);
    }

    public function test_open_browser_post_unknown_account_is_404(): void
    {
        $response = $this->post(route('dashboard.accounts.open-browser', ['account' => 'account-9']));

        $response->assertNotFound();
    }

    public function test_session_json_returns_connected(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/session' => Http::response([
                'account_id' => 'account-0', 'connected' => true, 'reason' => null, 'browser_running' => true,
            ], 200),
        ]);

        $response = $this->getJson(route('dashboard.accounts.session', ['account' => 'account-0']));

        $response->assertOk();
        $response->assertJsonPath('known', true);
        $response->assertJsonPath('connected', true);
        $response->assertJsonPath('browser_running', true);
    }

    public function test_session_json_returns_unknown_when_check_cannot_tell(): void
    {
        Http::fake([
            $this->agentUrl.'/accounts/account-0/session' => Http::response([
                'account_id' => 'account-0', 'connected' => null, 'reason' => 'A collection is running right now.', 'browser_running' => true,
            ], 200),
        ]);

        $response = $this->getJson(route('dashboard.accounts.session', ['account' => 'account-0']));

        $response->assertOk();
        $response->assertJsonPath('known', false);
        $response->assertJsonPath('connected', false);
    }

    public function test_session_json_returns_unknown_when_agent_down(): void
    {
        $this->fakeHealthOffline();

        $response = $this->getJson(route('dashboard.accounts.session', ['account' => 'account-0']));

        $response->assertOk();
        $response->assertJsonPath('known', false);
        $response->assertJsonPath('connected', false);
    }

    public function test_session_json_unknown_account_is_404(): void
    {
        $response = $this->getJson(route('dashboard.accounts.session', ['account' => 'account-9']));

        $response->assertNotFound();
    }
}
