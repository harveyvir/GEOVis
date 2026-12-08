<?php

namespace Tests\Feature\GeoVis\Onboarding;

use App\Models\Brand;
use App\Models\Prompt;
use App\Services\GeoVis\BrandUnderstanding\HostResolver;
use App\Services\GeoVis\PromptBank\PromptCanonicalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The P4 E2E gate, as a test: onboard a fixture brand with no keys and
 * no network (fixture flag AND the Http::fake path) → understanding
 * extracts terms + topic seeds + domains → generation produces 18
 * prompts, 0 duplicates, all intent-labeled, a
 * non-degenerate branded/unbranded split, bank v1, activation works.
 */
class OnboardCommandTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/website/novahome/{$name}.html"));
    }

    private function fakeWebsite(): void
    {
        Http::fake([
            // The onboard command passes the website as given (no
            // trailing slash); fake both spellings of the homepage.
            'https://novahome.example.com' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/about' => Http::response($this->fixture('about'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/products*' => Http::response($this->fixture('products'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);
    }

    /**
     * The E2E gate assertions, shared by the fixture-flag and
     * Http::fake paths.
     */
    private function assertGate(Brand $brand): void
    {
        $brand->refresh();

        // Understanding: ≥3 terms, ≥2 topic seeds, domains.
        $understanding = $brand->brand_understanding_json;
        $this->assertIsArray($understanding);
        $this->assertGreaterThanOrEqual(3, count($understanding['terms']));
        $this->assertGreaterThanOrEqual(2, count($understanding['topic_seeds']));
        $this->assertSame(['novahome.example.com'], $brand->domains);
        $this->assertNotNull($brand->description);

        // Topics derived.
        $this->assertSame(5, $brand->topics()->count());

        // Bank: 18 starter prompts, 0 duplicates, all core and labeled,
        // non-degenerate branded split, version v1, activated.
        $prompts = $brand->prompts();
        $this->assertSame(18, $prompts->count());
        $this->assertSame(18, $prompts->clone()->where('tier', 'core')->count());
        $this->assertSame(0, $prompts->clone()->whereNull('intent_class')->count());
        $this->assertSame(0, $prompts->clone()->whereNull('topic_id')->count());
        $this->assertSame(['v1'], $prompts->clone()->distinct()->pluck('bank_version')->all());

        $hashes = $prompts->clone()->pluck('canonical_text')
            ->map(fn (string $text): string => PromptCanonicalizer::hash($text));
        $this->assertSame($hashes->count(), $hashes->unique()->count(), '0 duplicates by canonical hash');

        $branded = $prompts->clone()->where('is_branded', true)->count();
        $unbranded = $prompts->clone()->where('is_branded', false)->count();
        $this->assertGreaterThan(0, $branded, 'branded class must be present');
        $this->assertGreaterThan(0, $unbranded, 'unbranded class must be present');

        $this->assertSame('v1', $brand->active_bank_version);
    }

    public function test_onboard_with_fixture_flag_passes_the_e2e_gate(): void
    {
        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
            '--fixture' => 'novahome',
            '--auto-approve' => true,
        ])->assertSuccessful();

        $this->assertGate(Brand::query()->where('name', 'NovaHome')->firstOrFail());
    }

    public function test_onboard_with_http_fake_passes_the_e2e_gate(): void
    {
        // The Http::fake path exercises the real WebsiteFetcher — but
        // its SSRF guard does real DNS, so point the guard at a stub
        // resolver through the container binding.
        $this->fakeWebsite();
        $this->app->bind(HostResolver::class, function (): HostResolver {
            return new class extends HostResolver
            {
                /** @return list<string> */
                public function resolve(string $host): array
                {
                    return ['93.184.216.34'];
                }
            };
        });

        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
            '--auto-approve' => true,
        ])->assertSuccessful();

        $this->assertGate(Brand::query()->where('name', 'NovaHome')->firstOrFail());
    }

    public function test_onboard_without_auto_approve_writes_a_review_file(): void
    {
        $reviewFile = storage_path('app/geovis/review/novahome-v1.json');
        if (is_file($reviewFile)) {
            unlink($reviewFile);
        }

        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
            '--fixture' => 'novahome',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('Review file:');

        $brand = Brand::query()->where('name', 'NovaHome')->firstOrFail();
        $this->assertNull($brand->active_bank_version, 'unreviewed bank must not activate');
        $this->assertSame(18, $brand->prompts()->count());

        $this->assertFileExists($reviewFile);
        $review = json_decode((string) file_get_contents($reviewFile), true);
        $this->assertSame('v1', $review['bank_version']);
        $this->assertCount(18, $review['prompts']);
        $this->assertContains('NovaHome', $review['brand_terms']);

        unlink($reviewFile);
    }

    public function test_onboard_accepts_seed_keywords_as_extra_topics(): void
    {
        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
            '--keywords' => 'robot vacuum, air purifier',
            '--fixture' => 'novahome',
            '--auto-approve' => true,
        ])->assertSuccessful();

        $brand = Brand::query()->where('name', 'NovaHome')->firstOrFail();
        $this->assertSame(7, $brand->topics()->count());
        $this->assertTrue($brand->topics()->where('name', 'robot vacuum')->exists());
    }

    public function test_onboard_rejects_a_duplicate_brand_name(): void
    {
        Brand::query()->create(['name' => 'NovaHome']);

        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
            '--fixture' => 'novahome',
        ])->assertFailed();

        $this->assertSame(1, Brand::query()->where('name', 'NovaHome')->count());
    }

    public function test_onboard_fails_cleanly_when_the_website_cannot_be_fetched(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $this->app->bind(HostResolver::class, function (): HostResolver {
            return new class extends HostResolver
            {
                /** @return list<string> */
                public function resolve(string $host): array
                {
                    return ['93.184.216.34'];
                }
            };
        });

        $this->artisan('geovis:onboard', [
            '--name' => 'NovaHome',
            '--website' => 'https://novahome.example.com',
        ])->assertFailed();

        // The half-created brand is rolled back.
        $this->assertSame(0, Brand::query()->count());
        $this->assertSame(0, Prompt::query()->count());
    }

    public function test_onboard_rejects_a_private_ip_website(): void
    {
        $this->artisan('geovis:onboard', [
            '--name' => 'Internal',
            '--website' => 'http://127.0.0.1:8080/',
        ])->assertFailed();

        $this->assertSame(0, Brand::query()->count());
    }
}
