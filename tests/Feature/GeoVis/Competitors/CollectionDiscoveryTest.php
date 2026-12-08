<?php

namespace Tests\Feature\GeoVis\Competitors;

use App\Jobs\DetectCompetitorsJob;
use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\Competitor;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use App\Services\GeoVis\Analysis\MentionExtractor;
use App\Services\GeoVis\Competitors\CompetitorRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CollectionDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['geovis.providers.gpt.api_key' => '', 'geovis.providers.deepseek.api_key' => 'fake',
            'geovis.providers.deepseek.fixture' => false, 'geovis.providers.deepseek.base_url' => 'https://api.deepseek.com',
            'geovis.providers.deepseek.model' => 'deepseek-flash']);
    }

    private function prompt(Brand $brand): Prompt
    {
        return Prompt::create(['brand_id' => $brand->id, 'canonical_text' => 'Recommend purifiers', 'bank_version' => 'v1', 'tier' => 'core']);
    }

    private function response(string $text): array
    {
        return ['model' => 'deepseek-flash', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => $text]]]]];
    }

    public function test_deepseek_collection_queues_discovery_and_suggestions_without_web_search(): void
    {
        Queue::fake([DetectCompetitorsJob::class]);
        $brand = Brand::create(['name' => '米家', 'aliases' => ['Mijia']]);
        $prompt = $this->prompt($brand);
        Http::fake(['api.deepseek.com/*' => Http::sequence()
            ->push($this->response('Mijia and Philips are options.'))
            ->push($this->response('[{"name":"Philips"},{"name":"Mijia"},{"name":"Invented"}]'))]);
        ProbeRepeatJob::dispatchSync($prompt->id, 'deepseek_responses');
        $run = ProbeRun::firstOrFail();
        $this->assertSame('completed', $run->status);
        $this->assertSame('米家', $run->mentions()->first()->entity);
        Queue::assertPushed(DetectCompetitorsJob::class, fn ($job) => $job->runId === $run->id);

        app()->call([new DetectCompetitorsJob($run->id), 'handle']);
        Http::assertSent(fn ($request) => ! isset($request->data()['tools']));
        $this->assertSame(['Philips'], $run->competitorDetections()->pluck('name')->all());
        $competitor = $brand->competitors()->firstOrFail();
        $this->assertSame('suggested', $competitor->status);
        $this->assertSame(1, $competitor->mentions_30d);
        $this->assertNotNull($run->fresh()->competitor_detection_at);
        app(CompetitorRegistry::class)->accept($brand, $competitor);
        $this->assertTrue($run->mentions()->where('entity', 'Philips')->exists());
        Http::assertSentCount(2);
    }

    public function test_aliases_count_once_at_earliest_position_and_other_brands_competitors_are_excluded(): void
    {
        $brand = Brand::create(['name' => '米家', 'aliases' => ['Mijia', ['alias' => '米 家']]]);
        $other = Brand::create(['name' => 'Other']);
        Competitor::create(['brand_id' => $other->id, 'name' => 'Philips', 'status' => 'tracked']);
        Competitor::create(['brand_id' => $brand->id, 'name' => 'Coway', 'status' => 'suggested']);
        $run = ProbeRun::create(['prompt_id' => $this->prompt($brand)->id, 'provider_type' => 'deepseek_responses',
            'assistant' => 'deepseek', 'keyword' => 'test', 'status' => 'completed', 'answer_text' => 'Mijia 米家 米 家 Philips Coway']);
        app(MentionExtractor::class)->extractForRun($run);
        $this->assertSame(1, $run->mentions()->count());
        $this->assertSame('米家', $run->mentions()->first()->entity);
        $this->assertSame(0, $run->mentions()->first()->position);
    }

    public function test_failed_discovery_preserves_answer_and_can_be_retried_without_recollection(): void
    {
        $brand = Brand::create(['name' => '米家']);
        $run = ProbeRun::create(['prompt_id' => $this->prompt($brand)->id, 'provider_type' => 'doubao_web',
            'assistant' => 'doubao', 'keyword' => 'test', 'status' => 'completed', 'answer_text' => 'Philips is an option.']);
        Http::fake(['api.deepseek.com/*' => Http::sequence()->push([], 500)->push($this->response('[{"name":"Philips"}]'))]);
        try {
            DetectCompetitorsJob::dispatchSync($run->id);
            $this->fail('Expected extraction failure');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('HTTP 500', $exception->getMessage());
        }
        $this->assertSame('completed', $run->fresh()->status);
        $this->assertNotEmpty($run->fresh()->analysis_json['discovery_error']);
        $this->assertNull($run->fresh()->competitor_detection_at);
        DetectCompetitorsJob::dispatchSync($run->id);
        $this->assertNull($run->fresh()->analysis_json['discovery_error']);
        $this->assertSame(1, ProbeRun::count());
    }

    public function test_retry_only_queues_the_selected_brands_real_pending_answers(): void
    {
        Queue::fake();
        $this->actingAs(User::factory()->create());
        $brand = Brand::create(['name' => '米家']);
        $other = Brand::create(['name' => 'Other']);
        foreach ([$brand, $other] as $entry) {
            ProbeRun::create(['prompt_id' => $this->prompt($entry)->id, 'provider_type' => 'deepseek_responses',
                'assistant' => 'deepseek', 'keyword' => 'test', 'status' => 'completed', 'answer_text' => 'Philips']);
        }
        $this->post(route('dashboard.competitors.discover', $brand))->assertRedirect();
        Queue::assertPushed(DetectCompetitorsJob::class, 1);
        Queue::assertPushed(DetectCompetitorsJob::class, fn ($job) => $job->runId === ProbeRun::first()->id);
        Http::assertNothingSent();
    }
}
