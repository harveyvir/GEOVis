<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Jobs\AgentCollectionJob;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The accounts page's web-collection agent section: status, Run now,
 * and the overview's latest-failure banner.
 *
 * The agent HTTP is faked; offline means a refused connection. The
 * panel never shows a command for an offline agent — that is asserted
 * explicitly, because the target users are not expected to run any.
 */
class AgentPanelTest extends TestCase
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

    private function fakeHealthOnline(?array $currentJob = null): void
    {
        Http::fake([
            $this->agentUrl.'/health' => Http::response([
                'status' => 'ok',
                'version' => 'agent-v1',
                'accounts' => ['account-0', 'account-1', 'account-2'],
                'current_job' => $currentJob,
            ], 200),
        ]);
    }

    private function fakeHealthOffline(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
    }

    public function test_accounts_page_shows_agent_online_with_run_now(): void
    {
        $this->fakeHealthOnline();

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Web collection agent');
        $response->assertSee('Online');
        $response->assertSee('agent-v1');
        $response->assertSee('Run now');
        $response->assertSee('account-0');
    }

    public function test_accounts_page_shows_agent_offline_with_plain_reason_and_no_command(): void
    {
        $this->fakeHealthOffline();

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Offline');
        $response->assertSee('starts automatically when you sign in');
        $response->assertSee('collectors/AGENT.md');
        $response->assertDontSee('restart your computer');
        $response->assertDontSee('launchctl');
        $response->assertDontSee('conda run');
        $response->assertDontSee('python3 collectors');
        $response->assertDontSee('geovis_agent.py');
    }

    public function test_accounts_page_shows_running_job_and_disables_run_now(): void
    {
        $this->fakeHealthOnline([
            'job_id' => 'job-1',
            'account_id' => 'account-0',
            'stage' => 'collect',
            'prompts_done' => 1,
            'prompts_total' => 3,
            'started_at' => now()->toIso8601String(),
        ]);

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Collection running');
        $response->assertSee('1 of 3 prompts');
        $response->assertSee('already running');
        $response->assertSee('disabled', false);
    }

    public function test_run_now_dispatches_job_when_agent_online(): void
    {
        Queue::fake();
        $this->fakeHealthOnline();

        $response = $this->post(route('dashboard.accounts.agent.run'), [
            'brand_id' => $this->brand->id,
            'account_id' => 'account-0',
            'limit' => 3,
        ]);

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_status');
        Queue::assertPushed(AgentCollectionJob::class, fn ($job) => $job->brandId === $this->brand->id
            && $job->accountId === 'account-0'
            && $job->limit === 3);
    }

    public function test_run_now_when_agent_offline_dispatches_nothing(): void
    {
        Queue::fake();
        $this->fakeHealthOffline();

        $response = $this->post(route('dashboard.accounts.agent.run'), [
            'brand_id' => $this->brand->id,
            'account_id' => 'account-0',
            'limit' => 3,
        ]);

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_error');
        Queue::assertNotPushed(AgentCollectionJob::class);
    }

    public function test_run_now_when_agent_busy_dispatches_nothing(): void
    {
        Queue::fake();
        $this->fakeHealthOnline([
            'job_id' => 'job-1',
            'account_id' => 'account-1',
            'stage' => 'extract',
            'prompts_done' => 3,
            'prompts_total' => 3,
            'started_at' => now()->toIso8601String(),
        ]);

        $response = $this->post(route('dashboard.accounts.agent.run'), [
            'brand_id' => $this->brand->id,
            'account_id' => 'account-0',
            'limit' => 3,
        ]);

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('agent_error');
        Queue::assertNotPushed(AgentCollectionJob::class);
    }

    public function test_run_now_validates_account_and_limit(): void
    {
        $this->fakeHealthOnline();

        $response = $this->post(route('dashboard.accounts.agent.run'), [
            'brand_id' => $this->brand->id,
            'account_id' => 'account-9',
            'limit' => 3,
        ]);
        $response->assertSessionHasErrors('account_id');

        $response = $this->post(route('dashboard.accounts.agent.run'), [
            'brand_id' => $this->brand->id,
            'account_id' => 'account-0',
            'limit' => 99,
        ]);
        $response->assertSessionHasErrors('limit');
    }

    public function test_overview_banner_shows_latest_web_failure(): void
    {
        $prompt = $this->brand->prompts()->firstOrFail();
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_FAILED, now()->subHour(),
            'Doubao is not authenticated in profile /tmp/p; log in with this same profile first');

        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('Latest Doubao web collection failed');
        $response->assertSee('log in with this same profile first');
        $response->assertSee('See Accounts');
    }

    public function test_overview_banner_hidden_once_a_later_run_succeeds(): void
    {
        $prompt = $this->brand->prompts()->firstOrFail();
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_FAILED, now()->subHour(),
            'Doubao is not authenticated in profile /tmp/p; log in with this same profile first');
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_COMPLETED, now());

        $response = $this->get(route('dashboard'));

        $response->assertOk();
        $response->assertDontSee('Latest Doubao web collection failed');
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
}
