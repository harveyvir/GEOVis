<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\PromptStatsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MetricsFixture;
use Tests\TestCase;

/**
 * `PromptStatsService` on the hand-built fixture: the counting rules
 * (`runs` = all runs any status; mentions/owned = distinct completed
 * runs) and the brand scoping (a prompt of another brand never leaks
 * into this brand's stats).
 *
 * Hand-built fixture (see `MetricsFixture`): p1 has GPT runs g1–g3 +
 * failed g6 and Doubao d1–d2; p2 has GPT g4–g5. Brand mentions: g1, g2,
 * d1. Owned citations: g1, g2, d1.
 */
class PromptStatsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_per_prompt_stats_follow_the_counting_rules(): void
    {
        $brand = Brand::query()->create(['name' => MetricsFixture::BRAND, 'language' => 'en']);
        $seeded = MetricsFixture::seedHandBuilt();
        Prompt::query()->whereIn('id', [$seeded['prompt1']->id, $seeded['prompt2']->id])
            ->update(['brand_id' => $brand->id]);

        $result = app(PromptStatsService::class)->prompts($brand);

        $this->assertSame(MetricsFixture::BRAND, $result['brand']);
        $this->assertCount(2, $result['prompts']);

        $p1 = $result['prompts'][0];
        $this->assertSame($seeded['prompt1']->uuid, $p1['id']);
        // runs: ALL runs, any status — the failed g6 counts here.
        $this->assertSame(['gpt' => 4, 'doubao' => 2, 'deepseek' => 0], $p1['runs']);
        // brand mentions: DISTINCT completed runs only (g1, g2 / d1).
        $this->assertSame(['gpt' => 2, 'doubao' => 1, 'deepseek' => 0], $p1['brand_mentions']);
        // owned citations: DISTINCT completed runs only (g1, g2 / d1).
        $this->assertSame(['gpt' => 2, 'doubao' => 1, 'deepseek' => 0], $p1['owned_citations']);

        $p2 = $result['prompts'][1];
        $this->assertSame(['gpt' => 2, 'doubao' => 0, 'deepseek' => 0], $p2['runs']);
        $this->assertSame(['gpt' => 0, 'doubao' => 0, 'deepseek' => 0], $p2['brand_mentions']);
        $this->assertSame(['gpt' => 0, 'doubao' => 0, 'deepseek' => 0], $p2['owned_citations']);
    }

    public function test_stats_are_scoped_to_the_brand(): void
    {
        $brand = Brand::query()->create(['name' => MetricsFixture::BRAND, 'language' => 'en']);
        $other = Brand::query()->create(['name' => 'Other Brand', 'language' => 'en']);
        $seeded = MetricsFixture::seedHandBuilt();
        Prompt::query()->where('id', $seeded['prompt1']->id)->update(['brand_id' => $brand->id]);
        Prompt::query()->where('id', $seeded['prompt2']->id)->update(['brand_id' => $other->id]);

        $result = app(PromptStatsService::class)->prompts($brand);
        $this->assertCount(1, $result['prompts']);
        $this->assertSame($seeded['prompt1']->uuid, $result['prompts'][0]['id']);

        $otherResult = app(PromptStatsService::class)->prompts($other);
        $this->assertCount(1, $otherResult['prompts']);
        $this->assertSame('Other Brand', $otherResult['brand']);
    }

    public function test_empty_bank_returns_no_prompts(): void
    {
        $brand = Brand::query()->create(['name' => 'Empty Brand', 'language' => 'en']);

        $result = app(PromptStatsService::class)->prompts($brand);

        $this->assertSame([], $result['prompts']);
        $this->assertSame('Empty Brand', $result['brand']);
    }
}
