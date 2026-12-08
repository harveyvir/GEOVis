<?php

namespace Tests\Feature\GeoVis\BrandUnderstanding;

use App\Models\Brand;
use App\Models\Prompt;
use App\Models\Topic;
use App\Services\GeoVis\BrandUnderstanding\BrandUnderstandingResult;
use App\Services\GeoVis\BrandUnderstanding\TopicService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class TopicServiceTest extends TestCase
{
    use RefreshDatabase;

    private function brand(): Brand
    {
        return Brand::query()->create(['name' => 'NovaHome', 'language' => 'en']);
    }

    private function understanding(): BrandUnderstandingResult
    {
        return new BrandUnderstandingResult(
            ['novahome.example.com'],
            [['term' => 'NovaHome', 'sources' => ['brand-name']]],
            ['Smart Lighting', 'Home Security', 'Voice Control'],
            'A smart home brand.',
            ['https://novahome.example.com/'],
        );
    }

    public function test_derive_creates_topics_from_seeds_and_keywords(): void
    {
        $brand = $this->brand();

        $topics = (new TopicService)->deriveFromUnderstanding(
            $brand,
            $this->understanding(),
            ['robot vacuum', 'Smart Lighting'],
        );

        $this->assertSame(
            ['Smart Lighting', 'Home Security', 'Voice Control', 'robot vacuum'],
            $topics->pluck('name')->all(),
        );
        $this->assertSame('discovery', $topics->firstWhere('name', 'Smart Lighting')->intent);
    }

    public function test_derive_deduplicates_by_normalized_name(): void
    {
        $brand = $this->brand();
        $service = new TopicService;
        $service->deriveFromUnderstanding($brand, $this->understanding());

        // Second derivation adds nothing (case/whitespace-insensitive).
        $topics = $service->deriveFromUnderstanding(
            $brand,
            new BrandUnderstandingResult([], [], ['  smart LIGHTING  ', 'Home Security'], null, []),
        );

        $this->assertCount(3, $topics);
    }

    public function test_create_topic_returns_existing_on_duplicate(): void
    {
        $brand = $this->brand();
        $service = new TopicService;

        $first = $service->createTopic($brand, 'Smart Lighting');
        $second = $service->createTopic($brand, 'smart lighting', 'comparison');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $brand->topics()->count());
    }

    public function test_create_topic_rejects_unknown_intent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown topic intent');
        (new TopicService)->createTopic($this->brand(), 'Smart Lighting', 'awareness');
    }

    public function test_update_topic_renames_and_relabels(): void
    {
        $brand = $this->brand();
        $topic = (new TopicService)->createTopic($brand, 'Smart Lighting');

        $updated = (new TopicService)->updateTopic($topic, [
            'name' => 'Smart Lighting & Bulbs',
            'intent' => 'comparison',
        ]);

        $this->assertSame('Smart Lighting & Bulbs', $updated->name);
        $this->assertSame('comparison', $updated->intent);
    }

    public function test_update_topic_refuses_rename_onto_sibling(): void
    {
        $brand = $this->brand();
        $service = new TopicService;
        $service->createTopic($brand, 'Smart Lighting');
        $other = $service->createTopic($brand, 'Home Security');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('already exists for this brand');
        $service->updateTopic($other, ['name' => 'smart lighting']);
    }

    public function test_delete_topic_orphans_prompts_instead_of_deleting_them(): void
    {
        $brand = $this->brand();
        $topic = (new TopicService)->createTopic($brand, 'Smart Lighting');
        $prompt = Prompt::query()->create([
            'canonical_text' => 'What is the best smart lighting?',
            'bank_version' => 'v1',
            'brand_id' => $brand->id,
            'topic_id' => $topic->id,
        ]);

        (new TopicService)->deleteTopic($topic);

        $this->assertNull(Topic::query()->find($topic->id));
        $this->assertNull($prompt->fresh()->topic_id);
    }

    public function test_infer_intent_heuristics(): void
    {
        $service = new TopicService;
        $brand = $this->brand();
        $brand->aliases = ['NovaHome'];

        $this->assertSame('comparison', $service->inferIntent('NovaHome vs Acme', $brand));
        $this->assertSame('comparison', $service->inferIntent('best brand comparison', $brand));
        $this->assertSame('use-case', $service->inferIntent('how to install smart locks', $brand));
        $this->assertSame('branded', $service->inferIntent('NovaHome hub', $brand));
        $this->assertSame('discovery', $service->inferIntent('Smart Lighting', $brand));
    }
}
