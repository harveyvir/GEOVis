<?php

namespace Tests\Feature\GeoVis\Competitors;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Prompt;
use App\Models\User;
use App\Services\GeoVis\Analysis\GapAnalysisService;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * The 4th gap ("recommended but never cited"): a TRACKED competitor is
 * flagged when it has ≥1 mention in the assistant's pooled sample AND
 * zero citations from its own domains. The hand-built fixture decides
 * the expectations: ClearWind is mentioned (2 mentions, 2 answers) but
 * never cited from clearwind.example.com, while AeroPure IS cited from
 * aeropure.example.com.
 *
 * Parity note: `gapAnalysis()` is untouched by this gap (the parity
 * test still compares it); this test only covers the separate
 * `recommendedNeverCited()` method and its API/dashboard merge.
 */
class RecommendedNeverCitedTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private function service(): GapAnalysisService
    {
        return app(GapAnalysisService::class);
    }

    private function trackedCompetitor(string $name, array $domains): Competitor
    {
        return Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => $name,
            'status' => 'tracked',
            'source' => 'manual',
            'domains' => $domains,
        ]);
    }

    public function test_flags_mentioned_but_never_cited_competitor(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $clearwind = $this->trackedCompetitor('ClearWind', ['clearwind.example.com']);
        $aeropure = $this->trackedCompetitor('AeroPure', ['aeropure.example.com']);

        $flagged = $this->service()->recommendedNeverCited('gpt', [$clearwind, $aeropure]);

        $this->assertCount(1, $flagged);
        $this->assertSame('ClearWind', $flagged[0]['competitor']);
        $this->assertSame(['clearwind.example.com'], $flagged[0]['domains']);
        $this->assertSame(2, $flagged[0]['mentions']);
        $this->assertSame(2, $flagged[0]['answers_mentioned']);
        $this->assertSame(0, $flagged[0]['citations']);
    }

    public function test_subdomain_citation_counts_as_cited(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        // AeroPure is cited from aeropure.example.com; a competitor
        // whose domain is the parent (example.com) is cited too.
        $parent = $this->trackedCompetitor('AeroPure', ['example.com']);

        $this->assertSame([], $this->service()->recommendedNeverCited('gpt', [$parent]));
    }

    public function test_competitor_without_domains_is_excluded(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $noDomains = $this->trackedCompetitor('ClearWind', []);

        $this->assertSame([], $this->service()->recommendedNeverCited('gpt', [$noDomains]));
    }

    public function test_competitor_without_mentions_is_excluded(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $unmentioned = $this->trackedCompetitor('NeverMentioned', ['nevermentioned.example.com']);

        $this->assertSame([], $this->service()->recommendedNeverCited('gpt', [$unmentioned]));
    }

    public function test_alias_mentions_count_toward_the_competitor(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $competitor = $this->trackedCompetitor('ClearWind LLC', ['clearwind.example.com']);
        $competitor->update(['aliases' => ['ClearWind']]);

        $flagged = $this->service()->recommendedNeverCited('gpt', [$competitor->fresh()]);

        $this->assertCount(1, $flagged);
        $this->assertSame('ClearWind LLC', $flagged[0]['competitor']);
        $this->assertSame(2, $flagged[0]['mentions']);
    }

    public function test_gaps_api_merges_the_fourth_gap_additively(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        Prompt::query()->update(['brand_id' => $this->brand->id]);
        $this->trackedCompetitor('ClearWind', ['clearwind.example.com']);
        $this->trackedCompetitor('AeroPure', ['aeropure.example.com']);

        $user = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $gaps = $this->withToken($token)->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]))->assertOk()->json();

        // The three ported gaps are untouched by the merge.
        $this->assertArrayHasKey('lost_answers', $gaps);
        $this->assertArrayHasKey('topic_gaps', $gaps);
        $this->assertArrayHasKey('source_gaps', $gaps);
        $this->assertArrayHasKey('recommended_never_cited', $gaps);
        $this->assertCount(1, $gaps['recommended_never_cited']);
        $this->assertSame('ClearWind', $gaps['recommended_never_cited'][0]['competitor']);
    }

    public function test_gaps_api_on_fixture_data_has_an_empty_fourth_gap(): void
    {
        // On the full fixture every competitor IS cited from its own
        // domains, so the 4th gap is empty — but the key is present.
        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $gaps = $this->getJson(route('api.v1.brands.gaps', [
            'brand' => $this->brand->id, 'assistant' => 'gpt',
        ]))->assertOk()->json();

        $this->assertSame([], $gaps['recommended_never_cited']);
    }

    public function test_dashboard_gaps_page_shows_the_fourth_gap(): void
    {
        MetricsFixture::seedHandBuilt();
        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        Prompt::query()->update(['brand_id' => $this->brand->id]);
        $this->trackedCompetitor('ClearWind', ['clearwind.example.com']);

        $this->actingAs(User::factory()->create());

        $this->get(route('dashboard.gaps', ['brand' => $this->brand->id, 'assistant' => 'gpt']))
            ->assertOk()
            ->assertSee('Recommended but never cited')
            ->assertSee('ClearWind')
            ->assertSee('clearwind.example.com');
    }
}
