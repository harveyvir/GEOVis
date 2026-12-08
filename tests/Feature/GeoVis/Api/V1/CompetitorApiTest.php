<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\CompetitorDetection;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The competitor registry API: suggestion flow end to end (suggest →
 * accept → remove → re-track on the same row), manual add with
 * re-track semantics, and the alias no-steal rule. The gate under
 * test throughout: nothing enters `tracked` without an explicit user
 * accept or manual-add call.
 */
class CompetitorApiTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    private function seedDetections(string $name, int $count): void
    {
        $prompt = Prompt::query()->create([
            'uuid' => (string) Str::uuid(),
            'canonical_text' => 'What is the best air purifier?',
            'bank_version' => 'test-1',
            'tier' => 'core',
            'language' => 'en',
            'brand_id' => $this->brand->id,
        ]);
        for ($i = 0; $i < $count; $i++) {
            $run = ProbeRun::query()->create([
                'uuid' => (string) Str::uuid(),
                'keyword' => 'air purifier',
                'provider_type' => ProbeRun::PROVIDER_GPT_RESPONSES,
                'assistant' => 'gpt',
                'prompt_id' => $prompt->id,
                'status' => ProbeRun::STATUS_COMPLETED,
                'answer_text' => "Answer mentioning {$name}.",
                'completion_state' => 'complete',
            ]);
            CompetitorDetection::query()->create([
                'probe_run_id' => (int) $run->id,
                'name' => $name,
                'raw_response' => '[{"name": "'.$name.'"}]',
                'model_id' => 'gpt-5',
            ]);
        }
    }

    public function test_suggestion_flow_end_to_end(): void
    {
        $this->seedDetections('Alpha', 5);
        $this->seedDetections('Beta', 2);

        // Suggestion alone creates suggested rows — never tracked ones.
        $this->artisan('geovis:suggest-competitors', ['--brand' => (string) $this->brand->id])->assertExitCode(0);
        $this->assertSame(0, Competitor::query()->where('status', 'tracked')->count());

        $list = $this->api()->getJson(route('api.v1.brands.competitors', [
            'brand' => $this->brand->id, 'status' => 'suggested',
        ]))->json();
        $this->assertSame(['Alpha', 'Beta'], array_column($list['competitors'], 'name'));
        $this->assertSame([5, 2], array_column($list['competitors'], 'mentions_30d'));

        $alphaId = $list['competitors'][0]['id'];

        // Accept: same row flips to tracked, history preserved.
        $accept = $this->api()->postJson(route('api.v1.brands.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $alphaId,
        ]))->assertOk()->json();
        $this->assertSame('tracked', $accept['competitor']['status']);
        $this->assertTrue($accept['re_tracked']);
        $this->assertSame($alphaId, $accept['competitor']['id']);
        $this->assertSame(5, $accept['competitor']['mentions_30d']);
        $this->assertSame(1, Competitor::query()->where('name', 'Alpha')->count());

        // Remove, then accept again: re-tracked on the same row.
        $this->api()->postJson(route('api.v1.brands.competitors.remove', [
            'brand' => $this->brand->id, 'competitor' => $alphaId,
        ]))->assertOk()->json();
        $this->assertSame('removed', Competitor::query()->find($alphaId)->status);

        $reaccept = $this->api()->postJson(route('api.v1.brands.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $alphaId,
        ]))->assertOk()->json();
        $this->assertSame('tracked', $reaccept['competitor']['status']);
        $this->assertTrue($reaccept['re_tracked']);
        $this->assertSame($alphaId, $reaccept['competitor']['id']);
        $this->assertSame(1, Competitor::query()->where('name', 'Alpha')->count());
    }

    public function test_accepting_an_already_tracked_competitor_is_a_noop(): void
    {
        $competitor = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'AeroPure',
            'status' => 'tracked',
            'source' => 'manual',
        ]);

        $response = $this->api()->postJson(route('api.v1.brands.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $competitor->id,
        ]))->assertOk()->json();

        $this->assertSame('tracked', $response['competitor']['status']);
        $this->assertFalse($response['re_tracked']);
    }

    public function test_manual_add_creates_a_tracked_row(): void
    {
        $response = $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), [
            'name' => 'NewCo',
            'domains' => ['newco.example.com'],
            'aliases' => ['NC'],
        ])->assertCreated()->json();

        $this->assertSame('tracked', $response['competitor']['status']);
        $this->assertSame('manual', $response['competitor']['source']);
        $this->assertTrue($response['created']);
        $this->assertFalse($response['re_tracked']);
        $this->assertSame(['newco.example.com'], $response['competitor']['domains']);
        $this->assertSame(['NC'], $response['competitor']['aliases']);
    }

    public function test_manual_add_retracks_a_suggested_row_instead_of_duplicating(): void
    {
        $suggested = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Alpha',
            'status' => 'suggested',
            'source' => 'auto',
            'mentions_30d' => 5,
            'aliases' => ['A1'],
        ]);

        $response = $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), [
            'name' => 'alpha',
            'domains' => ['alpha.example.com'],
            'aliases' => ['A2'],
        ])->assertOk()->json();

        $this->assertSame((int) $suggested->id, $response['competitor']['id']);
        $this->assertSame('tracked', $response['competitor']['status']);
        $this->assertTrue($response['re_tracked']);
        $this->assertFalse($response['created']);
        $this->assertSame(5, $response['competitor']['mentions_30d']);
        $this->assertSame(['alpha.example.com'], $response['competitor']['domains']);
        $this->assertSame(['A1', 'A2'], $response['competitor']['aliases']);
        $this->assertSame(1, Competitor::query()->where('name', 'Alpha')->count());
    }

    public function test_manual_add_retracks_a_removed_row(): void
    {
        $removed = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Zonko',
            'status' => 'removed',
            'source' => 'manual',
        ]);

        $response = $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), ['name' => 'Zonko'])->assertOk()->json();

        $this->assertSame((int) $removed->id, $response['competitor']['id']);
        $this->assertSame('tracked', $response['competitor']['status']);
        $this->assertTrue($response['re_tracked']);
    }

    public function test_alias_no_steal_rule_refuses_a_claimed_spelling(): void
    {
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'AeroPure',
            'status' => 'tracked',
            'source' => 'manual',
            'aliases' => ['AP'],
        ]);

        // An alias of another entity cannot be claimed as a new name.
        $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), ['name' => 'AP'])->assertStatus(422)->assertJsonPath('detail', "The spelling 'AP' already belongs to 'AeroPure' and cannot be attached to another competitor.");

        // ...nor as another entity's alias.
        $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), ['name' => 'NewCo', 'aliases' => ['ap']])->assertStatus(422);

        $this->assertSame(1, Competitor::query()->count());
    }

    public function test_manual_add_requires_a_name(): void
    {
        $this->api()->postJson(route('api.v1.brands.competitors.store', [
            'brand' => $this->brand->id,
        ]), [])->assertStatus(422);
    }

    public function test_accept_and_remove_404_for_another_brands_competitor(): void
    {
        $other = Brand::query()->create(['name' => 'Other Brand']);
        $competitor = Competitor::query()->create([
            'brand_id' => $other->id,
            'name' => 'Elsewhere',
            'status' => 'suggested',
            'source' => 'auto',
        ]);

        $this->api()->postJson(route('api.v1.brands.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $competitor->id,
        ]))->assertStatus(404);

        $this->api()->postJson(route('api.v1.brands.competitors.remove', [
            'brand' => $this->brand->id, 'competitor' => $competitor->id,
        ]))->assertStatus(404);
    }

    public function test_competitor_writes_require_auth(): void
    {
        $competitor = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Alpha',
            'status' => 'suggested',
            'source' => 'auto',
        ]);

        $this->postJson(route('api.v1.brands.competitors.store', ['brand' => $this->brand->id]), ['name' => 'X'])
            ->assertStatus(401);
        $this->postJson(route('api.v1.brands.competitors.accept', ['brand' => $this->brand->id, 'competitor' => $competitor->id]))
            ->assertStatus(401);
        $this->postJson(route('api.v1.brands.competitors.remove', ['brand' => $this->brand->id, 'competitor' => $competitor->id]))
            ->assertStatus(401);
    }
}
