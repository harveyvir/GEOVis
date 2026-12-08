<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\Prompt;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Token issuance (`POST /api/v1/tokens`) and the probe trigger
 * (`POST /api/v1/brands/{brand}/probe`).
 */
class ApiV1ProbeAndTokensTest extends TestCase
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

        $this->user = User::factory()->create(['password' => 'secret-password']);
        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    // -- Tokens ---------------------------------------------------------------

    public function test_tokens_login_issues_a_working_token(): void
    {
        $response = $this->postJson(route('api.v1.tokens.store'), [
            'email' => $this->user->email,
            'password' => 'secret-password',
            'name' => 'cli',
        ]);

        $response->assertStatus(201);
        $this->assertSame('Bearer', $response->json('token_type'));
        $this->assertNotEmpty($response->json('token'));
        $this->assertSame($this->user->email, $response->json('user.email'));

        // The issued token authenticates.
        $this->withToken($response->json('token'))
            ->getJson(route('api.v1.brands.index'))
            ->assertOk();
    }

    public function test_tokens_login_rejects_bad_credentials(): void
    {
        $this->postJson(route('api.v1.tokens.store'), [
            'email' => $this->user->email,
            'password' => 'wrong-password',
        ])->assertStatus(401);

        $this->postJson(route('api.v1.tokens.store'), [
            'email' => 'nobody@example.com',
            'password' => 'secret-password',
        ])->assertStatus(401);
    }

    public function test_tokens_login_validates_input(): void
    {
        $this->postJson(route('api.v1.tokens.store'), ['email' => 'not-an-email'])
            ->assertStatus(422);
    }

    public function test_tokens_destroy_revokes_the_current_token(): void
    {
        $tokenId = $this->user->tokens()->firstOrFail()->id;

        $this->api()->deleteJson(route('api.v1.tokens.destroy'))
            ->assertOk()
            ->assertJson(['revoked' => true]);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
    }

    public function test_a_revoked_token_does_not_authenticate(): void
    {
        // A deleted token is a 401. (Asserted in its own test because
        // the Sanctum guard caches the resolved user for the life of
        // the app instance — a second request in the revoke test above
        // would reuse the cached user, not re-resolve the token.)
        $token = $this->user->createToken('doomed');
        $token->accessToken->delete();

        $this->withToken($token->plainTextToken)
            ->getJson(route('api.v1.brands.index'))
            ->assertStatus(401);
    }

    // -- Probe trigger ----------------------------------------------------------

    public function test_probe_dispatches_the_active_bank_core_tier(): void
    {
        Queue::fake();

        // Fixture bank: 12 core prompts, bank demo-1, no active version
        // set — the trigger falls back to the latest version.
        $response = $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt',
        ]);

        $response->assertStatus(202);
        $this->assertSame(36, $response->json('dispatched')); // 12 prompts x 3 repeats
        $this->assertSame('gpt', $response->json('assistant'));
        $this->assertSame('gpt_responses', $response->json('provider_type'));
        $this->assertSame('core', $response->json('tier'));
        $this->assertSame('demo-1', $response->json('bank_version'));
        $this->assertCount(12, $response->json('prompts'));

        Queue::assertPushed(ProbeRepeatJob::class, 36);
    }

    public function test_probe_doubao_is_wired_unlike_geoflow(): void
    {
        Queue::fake();

        $response = $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'doubao',
            'repeats' => 1,
        ]);

        $response->assertStatus(202);
        $this->assertSame('doubao_ark_responses', $response->json('provider_type'));
        $this->assertSame(12, $response->json('dispatched'));
    }

    public function test_probe_with_explicit_prompt_ids(): void
    {
        Queue::fake();

        $uuids = Prompt::query()->where('brand_id', $this->brand->id)->orderBy('id')->limit(2)
            ->pluck('uuid')->all();

        $response = $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'deepseek',
            'prompt_ids' => $uuids,
            'repeats' => 1,
        ]);

        $response->assertStatus(202);
        $this->assertSame(2, $response->json('dispatched'));
        $this->assertSame('deepseek_responses', $response->json('provider_type'));
        Queue::assertPushed(ProbeRepeatJob::class, 2);
    }

    public function test_probe_requires_assistant(): void
    {
        $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [])
            ->assertStatus(400);
        $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), ['assistant' => 'bogus'])
            ->assertStatus(400);
    }

    public function test_probe_validates_prompt_ids_tier_and_repeats(): void
    {
        Queue::fake();

        // Unknown prompt id: refused, nothing dispatched.
        $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt',
            'prompt_ids' => ['11111111-1111-4111-8111-111111111111'],
        ])->assertStatus(400);
        Queue::assertNotPushed(ProbeRepeatJob::class);

        // A prompt of another brand is unknown here too.
        $other = Brand::query()->create(['name' => 'Other Brand', 'language' => 'en']);
        $foreign = Prompt::query()->create([
            'canonical_text' => 'Foreign prompt',
            'intent_class' => 'informational',
            'bank_version' => 'v1',
            'tier' => 'core',
            'language' => 'en',
            'brand_id' => $other->id,
        ]);
        $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt',
            'prompt_ids' => [$foreign->uuid],
        ])->assertStatus(400);

        $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt', 'tier' => 'bogus',
        ])->assertStatus(400);

        // Repeats clamp to 10, they don't error.
        $response = $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $this->brand->id]), [
            'assistant' => 'gpt', 'repeats' => 99,
        ]);
        $response->assertStatus(202);
        $this->assertSame(10, $response->json('repeats'));
        $this->assertSame(120, $response->json('dispatched'));
    }

    public function test_probe_refuses_a_brand_without_a_bank(): void
    {
        $empty = Brand::query()->create(['name' => 'No Bank Brand', 'language' => 'en']);

        $response = $this->api()->postJson(route('api.v1.brands.probe', ['brand' => $empty->id]), [
            'assistant' => 'gpt',
        ]);

        $response->assertStatus(400);
        $this->assertStringContainsString('no prompt bank', $response->json('detail'));
    }
}
