<?php

namespace Tests\Feature\GeoVis\PromptBank;

use App\Models\Brand;
use App\Models\Competitor;
use App\Services\GeoVis\PromptBank\PromptBankService;
use App\Services\GeoVis\PromptBank\PromptCanonicalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Stage 4 + bank operations: generation counts, dedup, tiering,
 * branded classification, versioning, manual add, CSV/JSON import,
 * export shape.
 */
class PromptBankServiceTest extends TestCase
{
    use RefreshDatabase;

    private const TOPICS = ['Smart Lighting', 'Home Security', 'Voice Control', 'Energy Management', 'Smart Locks'];

    private function brandWithTopics(array $aliases = [], string $language = 'en'): Brand
    {
        // Default aliases are the terms onboarding extracts from the
        // NovaHome fixture (brand name + product-line terms from meta
        // keywords) — the branded/unbranded split depends on them, so
        // the service test uses the same set the E2E gate sees.
        $brand = Brand::query()->create([
            'name' => 'NovaHome',
            'website_url' => 'https://novahome.example.com',
            'language' => $language,
            'aliases' => $aliases !== [] ? $aliases : [
                'NovaHome', 'Smart Home', 'NovaHome Smart Home', 'home automation',
                'smart lighting', 'home security', 'NovaHome Products',
            ],
        ]);
        foreach (self::TOPICS as $topic) {
            $brand->topics()->create(['name' => $topic, 'intent' => 'discovery']);
        }

        return $brand->fresh();
    }

    private function service(): PromptBankService
    {
        return app(PromptBankService::class);
    }

    public function test_generate_bank_hits_the_starting_bank_target(): void
    {
        $brand = $this->brandWithTopics(['NovaHome']);

        $result = $this->service()->generateBank($brand);

        // A starter bank samples the larger pool across topics and languages.
        $this->assertSame('v1', $result['version']);
        $this->assertSame(18, $result['total']);
        $this->assertSame(18, $result['core']);
        $this->assertSame(0, $result['full']);
        $this->assertSame(0, $result['duplicates_dropped']);
        $this->assertSame(182, $result['truncated']);
        $this->assertSame(
            ['discovery' => 8, 'comparison' => 4, 'use-case' => 4, 'branded' => 2],
            $result['intents'],
        );
        $this->assertSame(2, $result['branded']);
        $this->assertSame(16, $result['unbranded']);
        $this->assertSame(18, $brand->prompts()->count());
    }

    public function test_generated_bank_has_zero_duplicates_by_canonical_hash(): void
    {
        $brand = $this->brandWithTopics();
        $this->service()->generateBank($brand);

        $hashes = $brand->prompts()->pluck('canonical_text')
            ->map(fn (string $text): string => PromptCanonicalizer::hash($text));

        $this->assertSame($hashes->count(), $hashes->unique()->count());
    }

    public function test_small_starter_covers_topics_languages_and_query_types_deterministically(): void
    {
        $brand = $this->brandWithTopics(['NovaHome']);
        foreach (range(6, 12) as $number) {
            $brand->topics()->create(['name' => 'Category '.$number, 'intent' => 'discovery']);
        }
        $this->service()->generateBank($brand);
        $first = $brand->prompts()->where('bank_version', 'v1')->orderBy('id')->get();
        $this->assertCount(18, $first);
        $this->assertCount(12, $first->pluck('topic_id')->unique());
        $this->assertSame(['en' => 9, 'zh-CN' => 9], $first->countBy('language')->all());
        $this->assertCount(4, $first->pluck('intent_class')->unique());
        $this->service()->generateBank($brand->fresh());
        $this->assertSame($first->pluck('canonical_text')->all(), $brand->prompts()->where('bank_version', 'v2')->orderBy('id')->pluck('canonical_text')->all());
    }

    public function test_imported_banks_can_still_expand_beyond_the_starter_size(): void
    {
        $brand = $this->brandWithTopics();
        $rows = array_map(fn (int $number): array => ['text' => 'Custom question '.$number], range(1, 30));
        $result = $this->service()->importRows($brand, $rows, ['activate' => false]);
        $this->assertSame(30, $result['total']);
    }

    public function test_generated_prompts_are_all_labeled_and_linked(): void
    {
        $brand = $this->brandWithTopics();
        $this->service()->generateBank($brand);

        $this->assertSame(0, $brand->prompts()->whereNull('intent_class')->count());
        $this->assertSame(0, $brand->prompts()->whereNull('topic_id')->count());
        $this->assertSame(
            ['en', 'zh-CN'],
            $brand->prompts()->distinct()->orderBy('language')->pluck('language')->all(),
        );
        // Branded prompts carry the brand in entities.
        $branded = $brand->prompts()
            ->where('is_branded', true)
            ->where('canonical_text', 'like', '%NovaHome%')
            ->first();
        $this->assertNotNull($branded);
        $this->assertContains('NovaHome', $branded->entities);
    }

    public function test_chinese_brand_generates_chinese_prompts_first_and_still_includes_english(): void
    {
        $brand = $this->brandWithTopics(language: 'zh-CN');

        $this->service()->generateBank($brand);

        $first = $brand->prompts()->orderBy('id')->firstOrFail();
        $this->assertSame('zh-CN', $first->language);
        $this->assertSame(
            ['en', 'zh-CN'],
            $brand->prompts()->distinct()->orderBy('language')->pluck('language')->all(),
        );
    }

    public function test_chinese_brand_is_included_when_config_is_english_only(): void
    {
        config(['geovis.prompt_bank.languages' => ['en']]);
        $brand = $this->brandWithTopics(language: 'zh-CN');

        $this->service()->generateBank($brand);

        $first = $brand->prompts()->orderBy('id')->firstOrFail();
        $this->assertSame('zh-CN', $first->language);
        $this->assertSame(
            ['en', 'zh-CN'],
            $brand->prompts()->distinct()->orderBy('language')->pluck('language')->all(),
        );
    }

    public function test_core_tier_covers_every_topic(): void
    {
        $brand = $this->brandWithTopics();
        $this->service()->generateBank($brand);

        $coreTopics = $brand->prompts()->where('tier', 'core')->distinct()->pluck('topic_id');
        $this->assertCount(5, $coreTopics, 'round-robin core selection must cover every topic');
    }

    public function test_core_tier_prioritizes_organic_brand_recommendations(): void
    {
        config(['geovis.prompt_bank.core_size' => 8]);
        $brand = $this->brandWithTopics(['NovaHome']);
        $this->service()->generateBank($brand);
        $core = $brand->prompts()->where('tier', 'core')->get();
        $this->assertCount(8, $core);
        $this->assertTrue($core->every(fn ($prompt): bool => ! $prompt->is_branded));
        $this->assertTrue($core->every(fn ($prompt): bool => ! str_contains($prompt->canonical_text, 'NovaHome')));
        $this->assertTrue($core->every(fn ($prompt): bool => $prompt->intent_class !== 'branded'));
        $this->assertCount(5, $core->pluck('topic_id')->unique());
    }

    public function test_tracked_competitors_expand_comparison_prompts(): void
    {
        $brand = $this->brandWithTopics();
        Competitor::query()->create([
            'name' => 'Acme',
            'brand_id' => $brand->id,
            'status' => 'tracked',
            'is_active' => true,
        ]);

        $result = $this->service()->generateBank($brand);

        // Competitor alternatives are sampled without increasing starter size.
        $this->assertSame(18, $result['total']);
        $this->assertSame(4, $result['intents']['comparison']);
        $this->assertTrue(
            $brand->prompts()->where('canonical_text', 'like', '%Acme%')->exists(),
            'competitor name must appear in generated prompts',
        );
    }

    public function test_suggested_competitors_are_not_injected(): void
    {
        $brand = $this->brandWithTopics();
        Competitor::query()->create([
            'name' => 'Acme',
            'brand_id' => $brand->id,
            'status' => 'suggested',
            'is_active' => true,
        ]);

        $result = $this->service()->generateBank($brand);

        $this->assertSame(18, $result['total']);
        $this->assertFalse($brand->prompts()->where('canonical_text', 'like', '%Acme%')->exists());
    }

    public function test_regeneration_creates_a_new_version_and_leaves_the_old_one(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();

        $service->generateBank($brand);
        $second = $service->generateBank($brand->fresh());

        $this->assertSame('v2', $second['version']);
        $this->assertSame(18, $brand->prompts()->where('bank_version', 'v1')->count());
        $this->assertSame(18, $brand->prompts()->where('bank_version', 'v2')->count());
        $this->assertNull($brand->fresh()->active_bank_version, 'generation alone must not activate');
    }

    public function test_generate_bank_requires_topics(): void
    {
        $brand = Brand::query()->create(['name' => 'NoTopics']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('has no topics');
        $this->service()->generateBank($brand);
    }

    public function test_add_manual_lands_in_the_active_version(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();
        $service->generateBank($brand);
        $service->activate($brand->fresh(), 'v1');

        $prompt = $service->addManual($brand->fresh(), 'What is the best robot vacuum for pet hair?', [
            'intent' => 'discovery',
            'language' => 'en',
        ]);

        $this->assertSame('v1', $prompt->bank_version);
        $this->assertSame('discovery', $prompt->intent_class);
        $this->assertFalse($prompt->is_branded);
    }

    public function test_add_manual_rejects_duplicates(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();
        $service->generateBank($brand);
        $service->activate($brand->fresh(), 'v1');
        $existing = $brand->prompts()->first()->canonical_text;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists in bank version v1');
        $service->addManual($brand->fresh(), '  '.mb_strtoupper($existing).'  ');
    }

    public function test_add_manual_rejects_oversize_text(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();
        $service->generateBank($brand);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the 2000-character limit');
        $service->addManual($brand->fresh(), str_repeat('x', 2001));
    }

    public function test_import_creates_a_new_version_deduped_and_activates(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();
        $service->generateBank($brand);
        $service->activate($brand->fresh(), 'v1');

        $result = $service->importRows($brand->fresh(), [
            'brand_terms' => ['NovaHome', 'Nova Home'],
            'prompts' => [
                ['text' => 'Is NovaHome worth it for a small apartment?', 'topic' => 'Smart Lighting', 'intent' => 'branded', 'tier' => 'core', 'language' => 'en'],
                ['text' => 'Is NovaHome worth it for a small apartment?', 'topic' => 'Smart Lighting', 'intent' => 'branded', 'tier' => 'core', 'language' => 'en'],
                ['text' => '', 'topic' => 'Smart Lighting'],
                ['text' => 'What is the best smart lock?', 'topic' => 'Brand New Topic', 'intent' => 'discovery', 'language' => 'en'],
            ],
        ]);

        $this->assertSame('v2', $result['version']);
        $this->assertSame(2, $result['total']);
        $this->assertSame(1, $result['duplicates_dropped']);
        $this->assertCount(1, $result['skipped']);
        $this->assertTrue($result['terms_applied']);
        $this->assertSame('v2', $brand->fresh()->active_bank_version);
        $this->assertSame(18, $brand->prompts()->where('bank_version', 'v1')->count());
        $this->assertContains('Nova Home', $brand->fresh()->aliases);
        $this->assertTrue($brand->topics()->where('name', 'Brand New Topic')->exists());
    }

    public function test_import_csv_file(): void
    {
        $brand = $this->brandWithTopics();
        $path = sys_get_temp_dir().'/geovis-bank-'.uniqid().'.csv';
        file_put_contents($path, "text,topic,intent,tier,language\n\"What is the best smart lock?\",Smart Locks,discovery,core,en\n");

        try {
            $result = $this->service()->importFile($brand, $path);
        } finally {
            @unlink($path);
        }

        $this->assertSame('v1', $result['version']);
        $this->assertSame(1, $result['total']);
        $this->assertSame('v1', $brand->fresh()->active_bank_version);
    }

    public function test_import_rejects_xlsx(): void
    {
        $brand = $this->brandWithTopics();
        $path = sys_get_temp_dir().'/geovis-bank-'.uniqid().'.xlsx';
        file_put_contents($path, 'fake');

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('XLSX is out of scope');
            $this->service()->importFile($brand, $path);
        } finally {
            @unlink($path);
        }
    }

    public function test_export_round_trips_through_import(): void
    {
        $brand = $this->brandWithTopics();
        $service = $this->service();
        $service->generateBank($brand);
        $service->activate($brand->fresh(), 'v1');

        $exported = $service->exportBank($brand->fresh());
        $this->assertSame('v1', $exported['bank_version']);
        $this->assertCount(18, $exported['prompts']);
        $this->assertSame('NovaHome', $exported['brand']);
        $this->assertContains('NovaHome', $exported['brand_terms']);
        $this->assertCount(5, $exported['topics']);

        $result = $service->importRows($brand->fresh(), $exported);
        $this->assertSame('v2', $result['version']);
        $this->assertSame(18, $result['total']);
        $this->assertSame(0, $result['duplicates_dropped']);
    }

    public function test_activate_rejects_unknown_version(): void
    {
        $brand = $this->brandWithTopics();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist for brand');
        $this->service()->activate($brand, 'v9');
    }

    public function test_version_numbers_order_numerically(): void
    {
        $brand = $this->brandWithTopics();
        foreach (['v1', 'v2', 'v10'] as $version) {
            $brand->prompts()->create([
                'canonical_text' => "Prompt {$version}",
                'bank_version' => $version,
            ]);
        }

        $this->assertSame('v10', $this->service()->latestVersion($brand));
        $this->assertSame('v11', $this->service()->nextVersion($brand));
    }
}
