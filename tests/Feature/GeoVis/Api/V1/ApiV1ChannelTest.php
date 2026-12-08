<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The `?channel=` filter on the v1 analysis endpoints: metrics, gaps,
 * sources, and runs scope to one collection channel; absent means pooled
 * (backwards compatible); invalid means 400.
 *
 * Fixture data ("Lumina Air", 36 doubao runs) with exactly one doubao
 * run flipped to `web`: web n=1, api n=35, pooled n=36.
 */
class ApiV1ChannelTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private string $token;

    private ProbeRun $webRun;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->token = User::factory()->create()->createToken('test')->plainTextToken;

        $brandId = $this->brand->id;
        $this->webRun = ProbeRun::query()
            ->whereHas('prompt', static fn ($q) => $q->where('brand_id', $brandId))
            ->where('assistant', 'doubao')
            ->where('status', ProbeRun::STATUS_COMPLETED)
            ->whereNotNull('answer_text')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->firstOrFail();
        $this->webRun->update(['channel' => ProbeRun::CHANNEL_WEB]);
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    public function test_metrics_filters_by_channel(): void
    {
        $web = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'web',
        ]));
        $web->assertOk();
        $web->assertJsonPath('channel', 'web');
        $web->assertJsonPath('n_answers', 1);

        $api = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'api',
        ]));
        $api->assertOk();
        $api->assertJsonPath('channel', 'api');
        $api->assertJsonPath('n_answers', 35);
    }

    public function test_metrics_without_channel_is_pooled(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'doubao',
        ]));

        $response->assertOk();
        $response->assertJsonPath('channel', null);
        $response->assertJsonPath('n_answers', 36);
    }

    public function test_metrics_invalid_channel_returns_400(): void
    {
        $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_gaps_filters_by_channel(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'web',
        ]));

        $response->assertOk();
        $response->assertJsonPath('channel', 'web');

        $this->api()->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_sources_filters_by_channel(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.sources', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'web',
        ]));

        $response->assertOk();
        $response->assertJsonPath('channel', 'web');

        $this->api()->getJson(route('api.v1.brands.sources', [
            'brand' => $this->brand->id, 'assistant' => 'doubao', 'channel' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_runs_filter_by_channel_and_carry_it(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.runs', [
            'brand' => $this->brand->id, 'channel' => 'web',
        ]));

        $response->assertOk();
        $response->assertJsonPath('total', 1);
        $response->assertJsonPath('runs.0.channel', 'web');
        $response->assertJsonPath('runs.0.uuid', $this->webRun->uuid);

        $this->api()->getJson(route('api.v1.brands.runs', [
            'brand' => $this->brand->id, 'channel' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_answer_detail_embeds_run_channel(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.answers.show', [
            'brand' => $this->brand->id, 'run' => $this->webRun->uuid,
        ]));

        $response->assertOk();
        $response->assertJsonPath('probe_run.channel', 'web');
    }
}
