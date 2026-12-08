<?php

namespace Tests\Feature\GeoVis\BrandUnderstanding;

use App\Models\Brand;
use App\Services\GeoVis\BrandUnderstanding\BrandUnderstandingService;
use App\Services\GeoVis\BrandUnderstanding\FetchedWebsite;
use App\Services\GeoVis\BrandUnderstanding\FixtureWebsiteLoader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Brand understanding over the committed NovaHome fixture: terms,
 * topic seeds, domains, description, and persistence on the Brand —
 * plus the user review/correction step (updateTerms).
 */
class BrandUnderstandingServiceTest extends TestCase
{
    use RefreshDatabase;

    private function brand(): Brand
    {
        return Brand::query()->create([
            'name' => 'NovaHome',
            'website_url' => 'https://novahome.example.com',
            'language' => 'en',
        ]);
    }

    private function fixtureWebsite(): FetchedWebsite
    {
        return (new FixtureWebsiteLoader)->load(
            base_path('tests/Fixtures/website/novahome'),
            'https://novahome.example.com',
        );
    }

    public function test_understand_extracts_terms_seeds_domains_and_description(): void
    {
        $brand = $this->brand();

        $result = (new BrandUnderstandingService)->understand($brand, $this->fixtureWebsite());

        $this->assertGreaterThanOrEqual(3, count($result->terms));
        $this->assertContains('NovaHome', $result->termStrings());
        $this->assertContains('Smart Home', $result->termStrings());
        $this->assertGreaterThanOrEqual(2, count($result->topicSeeds));
        $this->assertContains('Smart Lighting', $result->topicSeeds);
        $this->assertContains('Home Security', $result->topicSeeds);
        $this->assertContains('Voice Control', $result->topicSeeds);
        $this->assertSame(['novahome.example.com'], $result->domains);
        $this->assertNotNull($result->description);
        $this->assertStringContainsString('NovaHome makes smart home simple', $result->description);
        $this->assertCount(3, $result->pagesFetched);
    }

    public function test_understand_persists_results_on_the_brand(): void
    {
        $brand = $this->brand();

        (new BrandUnderstandingService)->understand($brand, $this->fixtureWebsite());
        $brand->refresh();

        $this->assertSame(['novahome.example.com'], $brand->domains);
        $this->assertContains('NovaHome', $brand->aliases);
        $this->assertNotNull($brand->description);
        $this->assertIsArray($brand->brand_understanding_json);
        $this->assertSame(['novahome.example.com'], $brand->brand_understanding_json['domains']);
        $this->assertNotEmpty($brand->brand_understanding_json['terms']);
        $this->assertNotEmpty($brand->brand_understanding_json['topic_seeds']);
        $this->assertCount(3, $brand->brand_understanding_json['pages_fetched']);
        // Every term records where it came from.
        foreach ($brand->brand_understanding_json['terms'] as $term) {
            $this->assertArrayHasKey('term', $term);
            $this->assertNotEmpty($term['sources']);
        }
    }

    public function test_terms_are_deduplicated_and_stopword_filtered(): void
    {
        $brand = $this->brand();

        $result = (new BrandUnderstandingService)->understand($brand, $this->fixtureWebsite());

        $lower = array_map(mb_strtolower(...), $result->termStrings());
        $this->assertSame($lower, array_unique($lower), 'terms must be deduplicated');
        $this->assertNotContains('products', $lower);
        $this->assertNotContains('about', $lower);
        $this->assertNotContains('pricing', $lower);
    }

    public function test_update_terms_replaces_the_curated_alias_set(): void
    {
        $brand = $this->brand();
        (new BrandUnderstandingService)->understand($brand, $this->fixtureWebsite());
        $rawBefore = $brand->fresh()->brand_understanding_json;

        $updated = (new BrandUnderstandingService)->updateTerms($brand, [
            'NovaHome', 'Nova Home', 'novahome', '  ', 'NovaHome Hub',
        ]);

        $this->assertSame(['NovaHome', 'Nova Home', 'NovaHome Hub'], $updated->aliases);
        // The raw extraction record is untouched by the review.
        $this->assertSame($rawBefore, $updated->fresh()->brand_understanding_json);
    }

    public function test_update_terms_caps_at_max_terms(): void
    {
        config(['geovis.brand_understanding.max_terms' => 3]);
        $brand = $this->brand();

        $updated = (new BrandUnderstandingService)->updateTerms($brand, ['A1', 'B2', 'C3', 'D4', 'E5']);

        $this->assertSame(['A1', 'B2', 'C3'], $updated->aliases);
    }

    public function test_fixture_loader_requires_index_html(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('has no index.html');
        (new FixtureWebsiteLoader)->load(base_path('tests/Fixtures/website'), 'https://example.com');
    }
}
