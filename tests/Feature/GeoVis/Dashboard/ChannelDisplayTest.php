<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The channel display: every run carries an API/Web badge (the channel
 * is what keeps Ark results distinct from doubao.com results), and the
 * answers list filters by channel.
 */
class ChannelDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private ProbeRun $webRun;

    private ProbeRun $apiRun;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());

        // The most recent completed run becomes the web run; an api run
        // on a different prompt is the contrast for the filter test.
        $brandId = $this->brand->id;
        $this->webRun = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brandId))
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->webRun->update(['channel' => ProbeRun::CHANNEL_WEB]);

        $this->apiRun = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brandId))
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->where('prompt_id', '!=', $this->webRun->prompt_id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    public function test_answers_list_shows_both_channel_badges(): void
    {
        $response = $this->get(route('dashboard.answers', ['brand' => $this->brand->id]));

        $response->assertOk();
        // Badge labels (also present in the filter dropdown — the class
        // assertions below are the badge-specific checks).
        $response->assertSee('>Web<', false);
        $response->assertSee('>API<', false);
        $response->assertSee('bg-emerald-100 text-emerald-800', false);
        $response->assertSee('bg-gray-100 text-gray-600', false);
        // The Channel filter itself.
        $response->assertSee('All channels');
    }

    public function test_answers_channel_filter_shows_only_web_runs(): void
    {
        $response = $this->get(route('dashboard.answers', [
            'brand' => $this->brand->id,
            'channel' => 'web',
        ]));

        $response->assertOk();
        $response->assertSee($this->webRun->prompt->canonical_text);
        $response->assertDontSee($this->apiRun->prompt->canonical_text);
    }

    public function test_answers_invalid_channel_returns_400(): void
    {
        $response = $this->get(route('dashboard.answers', [
            'brand' => $this->brand->id,
            'channel' => 'bogus',
        ]));

        $response->assertStatus(400);
    }

    public function test_answer_detail_shows_channel_badge(): void
    {
        $response = $this->get(route('dashboard.answers.show', [
            'brand' => $this->brand->id,
            'run' => $this->webRun->uuid,
        ]));

        $response->assertOk();
        $response->assertSee('>Web<', false);
        $response->assertSee('bg-emerald-100 text-emerald-800', false);
    }

    public function test_overview_recent_runs_show_channel_badge(): void
    {
        $response = $this->get(route('dashboard', ['brand' => $this->brand->id]));

        $response->assertOk();
        $response->assertSee('bg-emerald-100 text-emerald-800', false);
    }

    public function test_overview_shows_one_card_per_present_pair(): void
    {
        // Deterministic state: every run back to api, then exactly one
        // doubao run to web — pairs are gpt:api, doubao:api,
        // doubao:web (deepseek has no runs in the fixture, so no card).
        $brandId = $this->brand->id;
        ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brandId))
            ->update(['channel' => ProbeRun::CHANNEL_API]);
        ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brandId))
            ->where('assistant', 'doubao')
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail()
            ->update(['channel' => ProbeRun::CHANNEL_WEB]);

        $response = $this->get(route('dashboard', ['brand' => $this->brand->id]));

        $response->assertOk();
        $content = $response->getContent();
        $this->assertSame(3, substr_count($content, 'data-metric-card='));
        // Two Doubao cards, one per channel.
        $this->assertSame(2, substr_count($content, 'data-metric-card="doubao"'));
        $this->assertSame(1, substr_count($content, 'data-channel="web"'));
        // The web card's n: exactly 1 answer.
        $response->assertSee('data-metric="n_answers" data-format="int">1<', false);
        // Drill-down links carry the channel.
        $response->assertSee('channel=web', false);
        // The matrix splits too: its Doubao:web cell reports n=1.
        $response->assertSee('n=1 answers', false);
    }
}
