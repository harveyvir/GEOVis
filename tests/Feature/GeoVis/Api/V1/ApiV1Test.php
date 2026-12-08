<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * REST API v1: auth, the per-assistant 400 guard, and the ported
 * analysis JSON contracts on fixture data ("Lumina Air", 12 prompts /
 * 72 runs / 381 citations / 154 mentions, 4 tracked competitors).
 *
 * Ported expectations come from GEOFlow's `ApiTest` (same fixture, same
 * engine) — the numbers that must agree are the metric counts, not the
 * paths: GEOVis scopes every endpoint under `/api/v1/brands/{brand}`.
 */
class ApiV1Test extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    // -- Auth ---------------------------------------------------------------

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->getJson(route('api.v1.brands.index'))->assertStatus(401);
        $this->getJson(route('api.v1.brands.metrics', ['brand' => $this->brand->id, 'assistant' => 'gpt']))
            ->assertStatus(401);
        $this->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), ['assistant' => 'gpt'])
            ->assertStatus(401);
    }

    public function test_sanctum_acting_as_authenticates(): void
    {
        // The dashboard's session path: same-origin browser calls auth
        // via the Sanctum guard (stateful middleware), not a Bearer token.
        Sanctum::actingAs($this->user);

        $this->getJson(route('api.v1.brands.index'))->assertOk();
    }

    // -- Brands ---------------------------------------------------------------

    public function test_brands_index_and_show(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.index'));

        $response->assertOk();
        $data = $response->json();
        $this->assertSame(1, $data['total']);
        $this->assertSame('Lumina Air', $data['brands'][0]['name']);
        $this->assertSame(12, $data['brands'][0]['prompts_count']);
        $this->assertSame(4, $data['brands'][0]['competitors_count']);
        $this->assertArrayHasKey('active_bank_version', $data['brands'][0]);
        $this->assertArrayHasKey('domains', $data['brands'][0]);
        $this->assertArrayHasKey('aliases', $data['brands'][0]);

        $show = $this->api()->getJson(route('api.v1.brands.show', ['brand' => $this->brand->id]));
        $show->assertOk();
        $this->assertSame('Lumina Air', $show->json('name'));
        $this->assertSame(12, $show->json('prompts_count'));
    }

    public function test_brand_show_404_for_unknown_brand(): void
    {
        $this->api()->getJson(route('api.v1.brands.show', ['brand' => 999999]))
            ->assertStatus(404);
    }

    public function test_project_param_is_validated_and_ignored(): void
    {
        // A well-formed project scope is accepted (and ignored — v0.1
        // has no Project model); a malformed one is a 400.
        $this->api()->getJson(route('api.v1.brands.index', ['project' => 'my-project']))
            ->assertOk();
        $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'project' => 'my-project',
        ]))->assertOk();

        $this->api()->getJson('/api/v1/brands?project[]=x')->assertStatus(400);
        $this->api()->getJson('/api/v1/brands?project='.str_repeat('x', 256))->assertStatus(400);
    }

    // -- Metrics --------------------------------------------------------------

    public function test_metrics_requires_assistant(): void
    {
        $this->api()->getJson(route('api.v1.brands.metrics', ['brand' => $this->brand->id]))
            ->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.metrics', ['brand' => $this->brand->id, 'assistant' => 'bogus']))
            ->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.gaps', ['brand' => $this->brand->id]))
            ->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.sources', ['brand' => $this->brand->id]))
            ->assertStatus(400);
        $this->api()->getJson(route('api.v1.brands.export', ['brand' => $this->brand->id]))
            ->assertStatus(400);
    }

    public function test_metrics_invalid_base_returns_400(): void
    {
        $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'base' => 'bogus',
        ]))->assertStatus(400);
    }

    public function test_metrics_gpt(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]));

        $response->assertOk();
        $m = $response->json();
        $this->assertSame('gpt', $m['assistant']);
        $this->assertSame('Lumina Air', $m['brand']);
        $this->assertSame('all_runs', $m['base']);
        $this->assertSame('all', $m['market']);
        $this->assertSame(36, $m['n_answers']); // 12 prompts x 3 repeats
        $this->assertSame(12, $m['n_prompts']);
        $this->assertSame(36, $m['n_runs']);
        $this->assertSame(['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'], $m['competitors']);
        foreach (['mention_rate', 'citation_share', 'share_of_model', 'first_mention_position', 'source_mix', 'citation_rate', 'ai_da', 'query_fanout', 'citation_persistence'] as $key) {
            $this->assertArrayHasKey('n', $m[$key], $key);
        }
        // GPT carries no fanout block.
        $this->assertSame(0, $m['query_fanout']['n']);
        // Brand is present in a realistic share of GPT answers (~60% target).
        $this->assertGreaterThan(0.3, $m['mention_rate']['rate']);
        $this->assertLessThan(0.9, $m['mention_rate']['rate']);
    }

    public function test_metrics_doubao(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'doubao',
        ]));

        $response->assertOk();
        $m = $response->json();
        $this->assertSame('doubao', $m['assistant']);
        $this->assertSame(36, $m['n_answers']);
        // ~half the Doubao runs carry fanout data.
        $this->assertGreaterThan(0, $m['query_fanout']['n']);
        $this->assertLessThanOrEqual(36, $m['query_fanout']['n']);
        $this->assertGreaterThan(0, $m['query_fanout']['mean_keywords']);
        // Doubao source mix includes the ecosystem platforms.
        $platforms = $m['source_mix']['by_platform'];
        $this->assertNotEmpty(array_intersect(array_keys($platforms), ['toutiao', 'douyin', 'baike']));
        $this->assertGreaterThan(0, $m['source_mix']['by_class']['ecosystem']['count'] ?? 0);
    }

    public function test_metrics_deepseek_empty_sample(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'deepseek',
        ]));

        $response->assertOk();
        $m = $response->json();
        $this->assertSame('deepseek', $m['assistant']);
        $this->assertSame(0, $m['n_answers']);
        $this->assertSame(0, $m['mention_rate']['n']);
    }

    public function test_metrics_per_day_base(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'base' => 'per_day',
        ]));

        $response->assertOk();
        $m = $response->json();
        $this->assertSame('per_day', $m['base']);
        $this->assertSame(2, $m['n_days']);
        $this->assertCount(2, $m['mention_rate']['daily']);
        $this->assertSame(36, $m['mention_rate']['n']);
    }

    public function test_metrics_flagged_off_metrics_are_absent_not_zero(): void
    {
        config(['geovis.analysis.fanout' => false, 'geovis.analysis.persistence' => false]);

        $m = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]))->json();

        $this->assertArrayNotHasKey('query_fanout', $m);
        $this->assertArrayNotHasKey('citation_persistence', $m);
        $this->assertArrayHasKey('mention_rate', $m);
    }

    public function test_metrics_market_filter(): void
    {
        // Two prompts become the US market: 2 prompts x 3 GPT runs.
        Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->limit(2)
            ->update(['country' => 'US']);

        $us = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'market' => 'us',
        ]))->json();
        $this->assertSame('US', $us['market']);
        $this->assertSame(6, $us['n_answers']);
        $this->assertSame(2, $us['n_prompts']);

        // A valid market with no prompts is an empty sample, never the
        // unfiltered sample.
        $empty = $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'market' => 'XX',
        ]))->json();
        $this->assertSame(0, $empty['n_answers']);

        $this->api()->getJson(route('api.v1.brands.metrics', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'market' => 'bogus',
        ]))->assertStatus(400);
    }

    // -- Gaps / sources ---------------------------------------------------------

    public function test_gaps(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]));

        $response->assertOk();
        $g = $response->json();
        $this->assertSame('gpt', $g['assistant']);
        $this->assertIsArray($g['lost_answers']);
        $this->assertIsArray($g['topic_gaps']);
        $this->assertIsArray($g['source_gaps']);
        $this->assertArrayHasKey('n_lost_answers', $g);
    }

    public function test_gaps_disabled_returns_404_with_detail(): void
    {
        config(['geovis.analysis.gaps' => false]);

        $response = $this->api()->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]));

        $response->assertStatus(404);
        $this->assertStringContainsString('GEOVIS_GAPS_ENABLED=false', $response->json('detail'));
    }

    public function test_gaps_rejects_market_filter(): void
    {
        $this->api()->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'gpt', 'market' => 'US',
        ]))->assertStatus(400);
    }

    public function test_sources(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.sources', [
            'brand' => $this->brand->id, 'assistant' => 'doubao',
        ]));

        $response->assertOk();
        $s = $response->json();
        $this->assertSame('doubao', $s['assistant']);
        $this->assertSame('all', $s['market']);
        $this->assertGreaterThan(0, $s['source_mix']['n']);
        $this->assertNotEmpty($s['ai_da']['domains']);
        // The GEOVis extension: the cited-sources board.
        $this->assertNotEmpty($s['domain_board']['domains']);
        $row = $s['domain_board']['domains'][0];
        foreach (['domain', 'citations', 'answers', 'share', 'type', 'source_class', 'brands_funnelled'] as $key) {
            $this->assertArrayHasKey($key, $row, $key);
        }
    }

    // -- Prompts / runs / answers ----------------------------------------------

    public function test_prompts(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.prompts', ['brand' => $this->brand->id]));

        $response->assertOk();
        $data = $response->json();
        $this->assertSame('Lumina Air', $data['brand']);
        $this->assertCount(12, $data['prompts']);
        foreach ($data['prompts'] as $p) {
            $this->assertEquals(['gpt' => 3, 'doubao' => 3, 'deepseek' => 0], $p['runs']);
            $this->assertContains($p['intent_class'], [
                'informational', 'comparison', 'recommendation',
                'transactional', 'troubleshooting',
            ]);
            $this->assertArrayHasKey('topic', $p);
            $this->assertArrayHasKey('country', $p);
            $this->assertArrayHasKey('is_branded', $p);
        }
    }

    public function test_prompts_are_scoped_to_the_brand(): void
    {
        $other = Brand::query()->create(['name' => 'Other Brand', 'language' => 'en']);
        Prompt::query()->create([
            'canonical_text' => 'A prompt for another brand',
            'intent_class' => 'informational',
            'bank_version' => 'v1',
            'tier' => 'core',
            'language' => 'en',
            'brand_id' => $other->id,
        ]);

        $data = $this->api()->getJson(route('api.v1.brands.prompts', ['brand' => $this->brand->id]))->json();
        $this->assertCount(12, $data['prompts']);

        $otherData = $this->api()->getJson(route('api.v1.brands.prompts', ['brand' => $other->id]))->json();
        $this->assertCount(1, $otherData['prompts']);
        $this->assertSame('Other Brand', $otherData['brand']);
    }

    public function test_runs_pagination(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id]));
        $response->assertOk();
        $data = $response->json();
        $this->assertSame(72, $data['total']);
        $this->assertSame(50, $data['limit']);
        $this->assertCount(50, $data['runs']);

        $r = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'limit' => 5, 'offset' => 70]));
        $this->assertCount(2, $r->json('runs'));

        $r = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'assistant' => 'gpt']));
        $this->assertSame(36, $r->json('total'));

        $promptUuid = Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->firstOrFail()->uuid;
        $r = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'prompt_id' => $promptUuid]));
        $this->assertSame(6, $r->json('total'));

        $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'assistant' => 'bogus']))
            ->assertStatus(400);
    }

    public function test_runs_with_malformed_prompt_id_matches_nothing(): void
    {
        // A malformed prompt id must not reach a `uuid = ...` comparison:
        // Postgres rejects it outright (500), while SQLite silently
        // matches nothing — the controller guards the shape first.
        $response = $this->api()->getJson(route('api.v1.brands.runs', [
            'brand' => $this->brand->id, 'prompt_id' => 'not-a-uuid',
        ]));

        $response->assertOk();
        $this->assertSame(0, $response->json('total'));
        $this->assertSame([], $response->json('runs'));
    }

    public function test_answer_detail(): void
    {
        $runs = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'limit' => 1]))
            ->json('runs');
        $answerId = $runs[0]['answer_id'];
        $this->assertNotEmpty($answerId);
        ProbeRun::query()->where('uuid', $answerId)->update(['answer_text' => "#1 AeroPure\n#2 Lumina Air"]);

        $response = $this->api()->getJson(route('api.v1.brands.answers.show', [
            'brand' => $this->brand->id, 'run' => $answerId,
        ]));
        $response->assertOk();
        $a = $response->json();
        $this->assertNotEmpty($a['full_text']);
        $this->assertNotEmpty($a['citations']); // every demo answer has citations
        $this->assertArrayHasKey('mentions', $a);
        $this->assertSame('under_development', $a['sentiment_status']);
        $this->assertSame(2, $a['recommendation_rank']['rank']);
        $this->assertSame('#2 Lumina Air', $a['recommendation_rank']['evidence']);
        foreach ($a['mentions'] as $mention) {
            $this->assertNull($mention['sentiment']);
        }
        $this->assertContains($a['probe_run']['assistant'], ['gpt', 'doubao', 'deepseek']);
        $this->assertSame($answerId, $a['id']);
        $this->assertSame($answerId, $a['probe_run']['answer_id']);

        $this->api()->getJson(route('api.v1.brands.answers.show', ['brand' => $this->brand->id, 'run' => 'no-such-id']))
            ->assertStatus(404);
        $this->api()->getJson(route('api.v1.brands.answers.show', [
            'brand' => $this->brand->id, 'run' => '11111111-1111-4111-8111-111111111111',
        ]))->assertStatus(404);
    }

    public function test_answer_of_another_brand_is_404(): void
    {
        $other = Brand::query()->create(['name' => 'Other Brand', 'language' => 'en']);
        $runs = $this->api()->getJson(route('api.v1.brands.runs', ['brand' => $this->brand->id, 'limit' => 1]))
            ->json('runs');

        $this->api()->getJson(route('api.v1.brands.answers.show', [
            'brand' => $other->id, 'run' => $runs[0]['answer_id'],
        ]))->assertStatus(404);
    }

    // -- Topics / competitors ---------------------------------------------------

    public function test_topics(): void
    {
        // The fixture brand has no topics yet.
        $empty = $this->api()->getJson(route('api.v1.brands.topics', ['brand' => $this->brand->id]))->json();
        $this->assertSame(0, $empty['total']);
        $this->assertSame([], $empty['topics']);

        $topic = Topic::query()->create(['brand_id' => $this->brand->id, 'name' => 'Air Purifiers', 'intent' => 'discovery']);
        Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->limit(3)
            ->update(['topic_id' => $topic->id]);

        $data = $this->api()->getJson(route('api.v1.brands.topics', ['brand' => $this->brand->id]))->json();
        $this->assertSame(1, $data['total']);
        $this->assertSame('Air Purifiers', $data['topics'][0]['name']);
        $this->assertSame('discovery', $data['topics'][0]['intent']);
        $this->assertSame(3, $data['topics'][0]['prompts_count']);
    }

    public function test_competitors(): void
    {
        $data = $this->api()->getJson(route('api.v1.brands.competitors', ['brand' => $this->brand->id]))->json();
        $this->assertSame(4, $data['total']);
        $this->assertSame(
            ['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'],
            array_column($data['competitors'], 'name'),
        );
        $this->assertSame('tracked', $data['competitors'][0]['status']);

        // Suggested ones list with their status; P6 fills the mechanism.
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Suggested Co',
            'status' => 'suggested',
            'source' => 'auto',
            'mentions_30d' => 7,
            'is_active' => false,
        ]);

        $suggested = $this->api()->getJson(route('api.v1.brands.competitors', [
            'brand' => $this->brand->id, 'status' => 'suggested',
        ]))->json();
        $this->assertSame(1, $suggested['total']);
        $this->assertSame('Suggested Co', $suggested['competitors'][0]['name']);
        $this->assertSame(7, $suggested['competitors'][0]['mentions_30d']);

        $tracked = $this->api()->getJson(route('api.v1.brands.competitors', [
            'brand' => $this->brand->id, 'status' => 'tracked',
        ]))->json();
        $this->assertSame(4, $tracked['total']);

        $this->api()->getJson(route('api.v1.brands.competitors', [
            'brand' => $this->brand->id, 'status' => 'bogus',
        ]))->assertStatus(400);
    }
}
