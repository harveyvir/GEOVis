<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Competitor;
use App\Models\CompetitorDetection;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\Report;
use App\Models\Topic;
use App\Models\User;
use App\Services\GeoVis\BrandUnderstanding\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Resume/delete for brand setups abandoned mid-wizard (no active bank
 * version): step 1 lists them with a Continue entry, the dashboard
 * overview banners the selected one, a fetch interrupted at step 1
 * can retry in place, and an incomplete brand can be deleted with
 * full cleanup. Activated brands are never listed or deletable here.
 */
class IncompleteBrandSetupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        // Same novahome harness as OnboardingTest (retry-fetch tests).
        $this->app->bind(HostResolver::class, function (): HostResolver {
            return new class extends HostResolver
            {
                /** @return list<string> */
                public function resolve(string $host): array
                {
                    return $host === 'novahome.example.com' ? ['93.184.216.34'] : [];
                }
            };
        });

        Http::fake([
            'https://novahome.example.com/' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/about' => Http::response($this->fixture('about'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/products*' => Http::response($this->fixture('products'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/website/novahome/{$name}.html"));
    }

    private function understanding(): array
    {
        return ['domains' => [], 'terms' => [], 'topic_seeds' => [], 'description' => null, 'pages_fetched' => []];
    }

    /** Stopped at step 2: understanding + topics, no bank yet. */
    private function step2Brand(string $name = 'Half Done'): Brand
    {
        $brand = Brand::query()->create([
            'name' => $name,
            'language' => 'en',
            'website_url' => 'https://half.example.com/',
            'brand_understanding_json' => $this->understanding(),
        ]);
        $brand->topics()->create(['name' => 'Smart Lighting', 'intent' => 'discovery']);

        return $brand;
    }

    /** Stopped at step 3: bank generated, never activated. */
    private function step3Brand(string $name = 'Bank Ready'): Brand
    {
        $brand = $this->step2Brand($name);
        $brand->prompts()->create([
            'uuid' => (string) Str::uuid(),
            'canonical_text' => 'What is the best smart lighting?',
            'bank_version' => 'v1',
            'tier' => 'core',
            'language' => 'en',
        ]);

        return $brand;
    }

    private function activatedBrand(string $name = 'Live Brand'): Brand
    {
        $brand = $this->step3Brand($name);
        $brand->forceFill(['active_bank_version' => 'v1'])->save();

        return $brand->fresh();
    }

    public function test_step1_lists_incomplete_setups_with_continue_and_delete(): void
    {
        $incomplete = $this->step2Brand();
        $activated = $this->activatedBrand();

        $response = $this->get(route('onboarding.create'));

        $response->assertOk();
        $response->assertSee('Incomplete brand setups');
        $response->assertSee('Half Done');
        $response->assertSee('https://half.example.com/');
        $response->assertSee('Step 2 of 3');
        $response->assertSee(route('onboarding.topics', ['brand' => $incomplete->id]), false);
        $response->assertSee(route('onboarding.destroy', ['brand' => $incomplete->id]), false);
        // The activated brand is not an incomplete setup.
        $response->assertDontSee('Live Brand');
        $response->assertDontSee(route('onboarding.destroy', ['brand' => $activated->id]), false);
        // The new-brand form is still there.
        $response->assertSee('Brand + website');
    }

    public function test_step1_continue_for_generated_bank_goes_to_bank_review(): void
    {
        $brand = $this->step3Brand();

        $response = $this->get(route('onboarding.create'));

        $response->assertOk();
        $response->assertSee('Step 3 of 3');
        $response->assertSee(route('onboarding.bank', ['brand' => $brand->id]), false);
    }

    public function test_step1_offers_retry_when_fetch_never_completed(): void
    {
        $brand = Brand::query()->create([
            'name' => 'Fetch Interrupted',
            'language' => 'en',
            'website_url' => 'https://novahome.example.com/',
        ]);

        $response = $this->get(route('onboarding.create'));

        $response->assertOk();
        $response->assertSee('Fetch Interrupted');
        $response->assertSee('Retry website fetch');
        $response->assertSee(route('onboarding.retry-fetch', ['brand' => $brand->id]), false);
    }

    public function test_dashboard_overview_banners_incomplete_selected_brand(): void
    {
        $brand = $this->step2Brand();

        $response = $this->get(route('dashboard', ['brand' => $brand->id]));

        $response->assertOk();
        $response->assertSee('Setup is incomplete for Half Done');
        $response->assertSee(route('onboarding.topics', ['brand' => $brand->id]), false);
        $response->assertSee(route('onboarding.destroy', ['brand' => $brand->id]), false);
    }

    public function test_dashboard_overview_has_no_setup_banner_for_activated_brand(): void
    {
        $brand = $this->activatedBrand();

        $response = $this->get(route('dashboard', ['brand' => $brand->id]));

        $response->assertOk();
        $response->assertDontSee('Setup is incomplete');
        $response->assertDontSee(route('onboarding.destroy', ['brand' => $brand->id]), false);
    }

    public function test_retry_fetch_resumes_existing_brand_to_step2(): void
    {
        $brand = Brand::query()->create([
            'name' => 'NovaHome',
            'language' => 'en',
            'website_url' => 'https://novahome.example.com/',
        ]);

        $response = $this->post(route('onboarding.retry-fetch', ['brand' => $brand->id]));

        $response->assertRedirect(route('onboarding.topics', ['brand' => $brand->id]));
        // Same brand, now understood with derived topics — no duplicate.
        $this->assertSame(1, Brand::query()->where('name', 'NovaHome')->count());
        $brand->refresh();
        $this->assertNotNull($brand->brand_understanding_json);
        $this->assertGreaterThan(0, $brand->topics()->count());
    }

    public function test_retry_fetch_failure_keeps_the_brand(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 404)]);

        $brand = Brand::query()->create([
            'name' => 'NovaHome',
            'language' => 'en',
            'website_url' => 'https://novahome.example.com/',
        ]);

        $response = $this->from(route('onboarding.create'))
            ->post(route('onboarding.retry-fetch', ['brand' => $brand->id]));

        $response->assertRedirect(route('onboarding.create'));
        $response->assertSessionHas('setup_error');
        $this->assertDatabaseHas('brands', ['id' => $brand->id, 'name' => 'NovaHome']);
        $this->assertNull($brand->fresh()->brand_understanding_json);
    }

    public function test_deleting_incomplete_brand_cleans_up_everything_it_created(): void
    {
        $brand = $this->step3Brand('Abandoned');
        $topic = $brand->topics()->firstOrFail();
        $prompt = $brand->prompts()->firstOrFail();
        $prompt->forceFill(['topic_id' => $topic->id])->save();
        $competitor = Competitor::query()->create(['name' => 'Rival', 'brand_id' => $brand->id]);
        $run = ProbeRun::query()->create([
            'uuid' => (string) Str::uuid(),
            'keyword' => 'smart lighting',
            'provider_type' => 'gpt',
            'status' => 'completed',
            'prompt_id' => $prompt->id,
        ]);
        $citation = Citation::query()->create(['probe_run_id' => $run->id, 'url' => 'https://example.com/a']);
        $mention = Mention::query()->create([
            'probe_run_id' => $run->id,
            'entity' => 'Rival',
            'competitor_id' => $competitor->id,
        ]);
        $detection = CompetitorDetection::query()->create(['probe_run_id' => $run->id, 'name' => 'Rival']);
        $report = Report::query()->create([
            'brand_id' => $brand->id,
            'type' => 'weekly',
            'period_start' => '2026-12-01',
            'period_end' => '2026-12-07',
            'payload' => [],
        ]);

        $other = $this->activatedBrand('Untouched');
        $otherPrompt = $other->prompts()->firstOrFail();

        $response = $this->from(route('onboarding.create'))
            ->delete(route('onboarding.destroy', ['brand' => $brand->id]));

        $response->assertRedirect(route('onboarding.create'));
        $response->assertSessionHas('status');
        $this->assertDatabaseMissing('brands', ['id' => $brand->id]);
        $this->assertDatabaseMissing('topics', ['id' => $topic->id]);
        $this->assertDatabaseMissing('prompts', ['id' => $prompt->id]);
        $this->assertDatabaseMissing('probe_runs', ['id' => $run->id]);
        $this->assertDatabaseMissing('citations', ['id' => $citation->id]);
        $this->assertDatabaseMissing('mentions', ['id' => $mention->id]);
        $this->assertDatabaseMissing('competitor_detections', ['id' => $detection->id]);
        $this->assertDatabaseMissing('competitors', ['id' => $competitor->id]);
        $this->assertDatabaseMissing('reports', ['id' => $report->id]);
        // No orphans left behind by nullOnDelete.
        $this->assertSame(0, Prompt::query()->whereNull('brand_id')->count());
        $this->assertSame(0, ProbeRun::query()->whereNull('prompt_id')->count());
        // The other brand is untouched.
        $this->assertDatabaseHas('brands', ['id' => $other->id]);
        $this->assertDatabaseHas('prompts', ['id' => $otherPrompt->id]);
    }

    public function test_deleting_selected_dashboard_brand_falls_back(): void
    {
        $incomplete = $this->step2Brand('Selected Incomplete');
        $other = $this->activatedBrand('Remaining');

        $response = $this->from(route('dashboard', ['brand' => $incomplete->id]))
            ->delete(route('onboarding.destroy', ['brand' => $incomplete->id]));

        // Not back to ?brand=<deleted> (which would 404) — plain
        // dashboard, which resolves to the remaining brand.
        $response->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertSee('Remaining');
        $this->assertDatabaseHas('brands', ['id' => $other->id]);
    }

    public function test_deleting_last_brand_lands_on_onboarding(): void
    {
        $brand = $this->step2Brand('Only Brand');

        $this->from(route('dashboard', ['brand' => $brand->id]))
            ->delete(route('onboarding.destroy', ['brand' => $brand->id]))
            ->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertRedirect(route('onboarding.create'));
    }

    public function test_deleting_activated_brand_is_refused(): void
    {
        $brand = $this->activatedBrand();
        $prompt = $brand->prompts()->firstOrFail();

        $response = $this->from(route('dashboard', ['brand' => $brand->id]))
            ->delete(route('onboarding.destroy', ['brand' => $brand->id]));

        $response->assertRedirect(route('dashboard', ['brand' => $brand->id]));
        $response->assertSessionHas('setup_error');
        $this->assertDatabaseHas('brands', ['id' => $brand->id, 'active_bank_version' => 'v1']);
        $this->assertDatabaseHas('prompts', ['id' => $prompt->id]);
        $this->assertSame(1, Topic::query()->where('brand_id', $brand->id)->count());
    }
}
