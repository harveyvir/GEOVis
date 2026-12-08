<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MentionExtractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MentionExtractorTest extends TestCase
{
    use RefreshDatabase;

    private MentionExtractor $extractor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extractor = new MentionExtractor;
    }

    public function test_brand_match_via_prompt_brand(): void
    {
        $run = $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air');

        $written = $this->extractor->extractForRun($run);

        $this->assertSame(1, $written);
        $mentions = $run->mentions()->get();
        $this->assertCount(1, $mentions);
        $this->assertSame('Lumina Air', $mentions[0]->entity);
        $this->assertSame('brand', $mentions[0]->entity_type);
        $this->assertSame(0, $mentions[0]->position);
        $this->assertFalse($mentions[0]->linked);
        $this->assertSame('neutral', $mentions[0]->sentiment);
        $this->assertNull($mentions[0]->competitor_id);
    }

    public function test_competitor_match_via_match_terms_and_alias(): void
    {
        $brand = Brand::query()->create(['name' => 'Lumina Air']);
        $competitor = Competitor::query()->create([
            'name' => 'RivalPure',
            'aliases' => ['Rival Pure', ['alias' => 'RP Air']],
            'is_active' => true,
            'brand_id' => $brand->id,
        ]);
        $run = $this->createRun('Compared with Rival Pure, the RP Air line is cheaper.', brandName: 'Lumina Air');

        $written = $this->extractor->extractForRun($run);

        $this->assertSame(2, $written);
        $mentions = $run->mentions()->orderBy('position')->get();
        $this->assertCount(2, $mentions);
        $this->assertSame('Rival Pure', $mentions[0]->entity);
        $this->assertSame('competitor', $mentions[0]->entity_type);
        $this->assertSame($competitor->id, $mentions[0]->competitor_id);
        $this->assertSame('RP Air', $mentions[1]->entity);
        $this->assertSame($competitor->id, $mentions[1]->competitor_id);
    }

    public function test_inactive_competitors_are_skipped(): void
    {
        $brand = Brand::query()->create(['name' => 'Lumina Air']);
        Competitor::query()->create([
            'name' => 'RivalPure',
            'is_active' => false,
            'brand_id' => $brand->id,
        ]);
        $run = $this->createRun('RivalPure is mentioned here.', brandName: 'Lumina Air');

        $written = $this->extractor->extractForRun($run);

        $this->assertSame(0, $written);
        $this->assertCount(0, $run->mentions()->get());
    }

    public function test_first_occurrence_position_is_a_character_offset(): void
    {
        // Twelve CJK characters precede the brand: a byte offset would be 36,
        // the character offset (matching the Python prototype) is 12.
        $run = $this->createRun('这款空气净化器值得推荐，Lumina Air 表现不错。', brandName: 'Lumina Air');

        $this->extractor->extractForRun($run);

        $mentions = $run->mentions()->get();
        $this->assertCount(1, $mentions);
        $this->assertSame(12, $mentions[0]->position);
    }

    public function test_extraction_is_idempotent(): void
    {
        $run = $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air');

        $this->assertSame(1, $this->extractor->extractForRun($run));
        $this->assertSame(1, $this->extractor->extractForRun($run));
        $this->assertSame(1, $this->extractor->extractForRun($run->fresh()));

        $this->assertCount(1, Mention::query()->get());
    }

    public function test_no_match_produces_no_rows(): void
    {
        $run = $this->createRun('No brand or competitor is named in this answer.', brandName: 'Lumina Air');

        $written = $this->extractor->extractForRun($run);

        $this->assertSame(0, $written);
        $this->assertCount(0, Mention::query()->get());
    }

    public function test_case_insensitive_match(): void
    {
        $run = $this->createRun('lumina air is a strong option.', brandName: 'Lumina Air');

        $this->extractor->extractForRun($run);

        $mentions = $run->mentions()->get();
        $this->assertCount(1, $mentions);
        $this->assertSame('Lumina Air', $mentions[0]->entity);
        $this->assertSame(0, $mentions[0]->position);
    }

    public function test_empty_answer_produces_no_rows(): void
    {
        $run = $this->createRun('', brandName: 'Lumina Air');

        $this->assertSame(0, $this->extractor->extractForRun($run));
        $this->assertCount(0, Mention::query()->get());
    }

    public function test_brand_falls_back_to_site_config_without_prompt(): void
    {
        config()->set('geovis.site_name', 'GEOVis');
        config()->set('geovis.site_full_name', 'GEOVis');
        $run = $this->createRun('GEOVis is a strong option.');

        $written = $this->extractor->extractForRun($run);

        $this->assertSame(1, $written);
        $mentions = $run->mentions()->get();
        $this->assertCount(1, $mentions);
        $this->assertSame('GEOVis', $mentions[0]->entity);
        $this->assertSame('brand', $mentions[0]->entity_type);
    }

    public function test_extract_mentions_command_runs_over_completed_runs(): void
    {
        $completed = $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air');
        $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air', status: ProbeRun::STATUS_FAILED);

        $this->artisan('geovis:extract-mentions')
            ->expectsOutput('Mention extraction complete: runs=1, mentions=1')
            ->assertExitCode(0);

        $this->assertCount(1, Mention::query()->get());
        $this->assertSame($completed->id, Mention::query()->first()->probe_run_id);
    }

    public function test_extract_mentions_command_filters_by_run_id(): void
    {
        $first = $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air');
        $this->createRun('Lumina Air is a strong option.', brandName: 'Lumina Air');

        $this->artisan('geovis:extract-mentions', ['--run-id' => $first->id])
            ->expectsOutput('Mention extraction complete: runs=1, mentions=1')
            ->assertExitCode(0);

        $this->assertCount(1, Mention::query()->get());
    }

    private function createRun(string $answerText, ?string $brandName = null, string $status = ProbeRun::STATUS_COMPLETED): ProbeRun
    {
        $promptId = null;
        if ($brandName !== null) {
            $brand = Brand::query()->firstOrCreate(['name' => $brandName]);
            $promptId = Prompt::query()->create([
                'canonical_text' => 'What is the best air purifier?',
                'bank_version' => 'demo-1',
                'brand_id' => $brand->id,
            ])->id;
        }

        return ProbeRun::query()->create([
            'keyword' => 'air purifier',
            'provider_type' => ProbeRun::PROVIDER_GPT_RESPONSES,
            'prompt_id' => $promptId,
            'assistant' => 'gpt',
            'status' => $status,
            'answer_text' => $answerText,
        ]);
    }
}
