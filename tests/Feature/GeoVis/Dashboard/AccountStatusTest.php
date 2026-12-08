<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\PlatformPost;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The account-status page: read-only collection health, derived only
 * from rows the collectors already wrote. Statuses come from the last
 * run's outcome, never from age.
 */
class AccountStatusTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());
    }

    public function test_accounts_page_renders_three_sections(): void
    {
        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Accounts');
        $response->assertSee('Doubao web accounts');
        $response->assertSee('Douyin session');
        $response->assertSee('API channels');
    }

    public function test_doubao_rows_show_status_from_last_run(): void
    {
        $prompt = $this->brand->prompts()->firstOrFail();

        // account-0: older failed run, then two healthy runs — the last
        // run wins, and the 8-day-old run falls outside the 7-day counts.
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_FAILED, 'partial', now()->subDays(2),
            "Doubao web observation ended with status 'failed' (answer_state: 'not_ready').");
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_COMPLETED, 'captured', now()->subHours(5));
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_COMPLETED, 'captured', now()->subHour());
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_COMPLETED, 'captured', now()->subDays(8));

        // account-1: last run failed — needs attention, with the stored
        // error as the reason.
        $this->makeWebRun($prompt, 'account-1', ProbeRun::STATUS_COMPLETED, 'partial', now()->subDays(3));
        $this->makeWebRun($prompt, 'account-1', ProbeRun::STATUS_FAILED, 'unavailable', now()->subMinutes(30),
            "Doubao web observation ended with status 'failed' (answer_state: 'not_ready').");

        // account-9: not a configured account, but seen in imported runs.
        $this->makeWebRun($prompt, 'account-9', ProbeRun::STATUS_COMPLETED, 'captured_empty', now()->subHours(2));

        // account-2 is configured (3 CDP ports) but never ran.

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('account-0');
        $response->assertSee('account-1');
        $response->assertSee('account-2');
        $response->assertSee('account-9');
        $response->assertSee('Healthy');
        $response->assertSee('Needs attention');
        $response->assertSee('Never run');
        $response->assertSee('captured');
        $response->assertSee('Lumina Air');
        $response->assertSee("Doubao web observation ended with status 'failed' (answer_state: 'not_ready').");
        // 7-day window: account-0 has 2 completed + 1 failed in-window.
        $response->assertSee('2 completed &middot; 1 failed', false);
        $response->assertSee('1 completed &middot; 1 failed', false);
    }

    public function test_completed_run_with_unavailable_panel_is_degraded_and_offers_run_again(): void
    {
        $prompt = $this->brand->prompts()->firstOrFail();

        // Completed but the reference panel was unavailable: data
        // quality is degraded, the account/session did not fail.
        $this->makeWebRun($prompt, 'account-0', ProbeRun::STATUS_COMPLETED, 'unavailable', now()->subHour());
        // A failed run remains an account/session problem.
        $this->makeWebRun($prompt, 'account-1', ProbeRun::STATUS_FAILED, 'unavailable', now()->subMinutes(30),
            "Doubao web observation ended with status 'failed' (answer_state: 'not_ready').");

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Degraded');
        $response->assertSee('Last run completed but the reference panel was unavailable.');
        $response->assertSee('Needs attention');
        $response->assertSee('Run again');
        // Per-account form: fixed account, last run's brand, limit 3.
        $response->assertSee('name="account_id" value="account-0"', false);
        $response->assertSee('name="brand_id" value="'.$this->brand->id.'"', false);
        $response->assertSee('name="limit" value="3"', false);
    }

    public function test_douyin_row_needs_attention_on_challenge(): void
    {
        $this->makePost('1111111111111111111', 'partial', now()->subDays(2));
        $this->makePost('2222222222222222222', 'challenge', now()->subHour());

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Douyin');
        $response->assertSee('Needs attention');
        $response->assertSee('verification challenge');
        $response->assertSee('challenge: 1, partial: 1');
    }

    public function test_douyin_row_healthy_when_latest_snapshot_is_partial(): void
    {
        $this->makePost('1111111111111111111', 'challenge', now()->subDays(2));
        $this->makePost('2222222222222222222', 'partial', now()->subHour());

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Healthy');
        $response->assertDontSee('Needs attention');
    }

    public function test_douyin_row_never_run_without_posts(): void
    {
        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Never run');
        $response->assertSee('No snapshots imported yet.');
    }

    public function test_douyin_latest_state_uses_recapture_time_and_excludes_other_platforms(): void
    {
        $recovered = $this->makePost('1111111111111111111', 'partial', now()->subDays(14));
        $recovered->update(['captured_at' => now()]);
        $this->makePost('2222222222222222222', 'failed', now()->subHour());
        $other = $this->makePost('3333333333333333333', 'challenge', now());
        $other->update(['platform' => 'weibo']);
        $this->get(route('dashboard.accounts'))->assertOk()->assertViewHas('douyin', function (array $row): bool {
            return $row['last_state'] === 'partial' && $row['status'] === 'healthy'
                && $row['state_counts_7d'] === ['failed' => 1, 'partial' => 1];
        });
    }

    public function test_douyin_failed_capture_reports_attention_and_its_error(): void
    {
        $post = $this->makePost('1111111111111111111', 'failed', now());
        $post->update(['metadata_json' => ['meta_data' => ['error' => 'ERR_CONNECTION_RESET']]]);
        $this->get(route('dashboard.accounts'))->assertOk()
            ->assertSee('Most recent snapshot failed: ERR_CONNECTION_RESET')
            ->assertViewHas('douyin', fn (array $row): bool => $row['status'] === 'needs_attention');
    }

    public function test_api_rows_show_last_probe_status(): void
    {
        $lastGpt = ProbeRun::query()
            ->where('channel', ProbeRun::CHANNEL_API)
            ->where('assistant', 'gpt')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail();
        $lastGpt->forceFill([
            'status' => ProbeRun::STATUS_FAILED,
            'error_message' => 'OpenAI API error: 429 rate limited',
        ])->save();

        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('GPT');
        $response->assertSee('Doubao');
        $response->assertSee('DeepSeek');
        $response->assertSee('Needs attention');
        $response->assertSee('OpenAI API error: 429 rate limited');
        // The fixture seeds no DeepSeek runs at all.
        $response->assertSee('Never run');
    }

    private function makeWebRun(Prompt $prompt, string $account, string $status, ?string $captureState, Carbon $at, ?string $error = null): ProbeRun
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
            'completion_state' => $status === ProbeRun::STATUS_COMPLETED ? 'extracted' : 'failed',
            'error_message' => $error,
            'analysis_json' => ['reference_summary' => ['capture_state' => $captureState]],
            'completed_at' => $at,
        ]);
        // created_at is not fillable; set it explicitly so the 7-day
        // window and last-run ordering see the intended times.
        $run->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $run;
    }

    private function makePost(string $videoId, ?string $state, Carbon $at): PlatformPost
    {
        $post = PlatformPost::query()->create([
            'platform' => 'douyin',
            'video_id' => $videoId,
            'url' => "https://www.douyin.com/video/{$videoId}/",
            'state' => $state,
        ]);
        $post->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $post;
    }
}
