<?php

namespace Tests\Feature\GeoVis\Competitors;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\CompetitorDetection;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Competitors\CompetitorSuggestionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The suggestion mechanism: detection rows aggregate into `suggested`
 * competitors (top 20 by 30-day mentions), and nothing enters the
 * tracked set without a user accept. Detection rows are seeded directly
 * here — the detection service itself is covered by its own test.
 */
class CompetitorSuggestionServiceTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private Prompt $prompt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->brand = Brand::query()->create(['name' => 'Lumina Air']);
        $this->prompt = Prompt::query()->create([
            'uuid' => (string) Str::uuid(),
            'canonical_text' => 'What is the best air purifier?',
            'bank_version' => 'test-1',
            'tier' => 'core',
            'language' => 'en',
            'brand_id' => $this->brand->id,
        ]);
    }

    private function service(): CompetitorSuggestionService
    {
        return app(CompetitorSuggestionService::class);
    }

    /**
     * Seed `$count` detection rows for one name (one run each — the
     * (run, name) pair is unique). `$at` pins the detection time.
     */
    private function seedDetections(string $name, int $count, ?Carbon $at = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $run = ProbeRun::query()->create([
                'uuid' => (string) Str::uuid(),
                'keyword' => 'air purifier',
                'provider_type' => ProbeRun::PROVIDER_GPT_RESPONSES,
                'assistant' => 'gpt',
                'prompt_id' => $this->prompt->id,
                'status' => ProbeRun::STATUS_COMPLETED,
                'answer_text' => "Answer mentioning {$name}.",
                'completion_state' => 'complete',
            ]);
            $detection = CompetitorDetection::query()->create([
                'probe_run_id' => (int) $run->id,
                'name' => $name,
                'raw_response' => '[{"name": "'.$name.'"}]',
                'model_id' => 'gpt-5',
            ]);
            if ($at !== null) {
                DB::table('competitor_detections')->where('id', $detection->id)->update([
                    'created_at' => $at,
                    'updated_at' => $at,
                ]);
            }
        }
    }

    private function trackedCompetitor(string $name, array $attributes = []): Competitor
    {
        return Competitor::query()->create(array_merge([
            'brand_id' => $this->brand->id,
            'name' => $name,
            'status' => 'tracked',
            'source' => 'manual',
            'mentions_30d' => 0,
        ], $attributes));
    }

    public function test_refresh_creates_suggested_rows_ranked_by_mentions(): void
    {
        $this->seedDetections('Alpha', 5);
        $this->seedDetections('Beta', 3);
        $this->seedDetections('Gamma', 1);

        $result = $this->service()->refresh($this->brand);

        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $result['created']);
        $this->assertSame(3, $result['detected_names']);
        $suggested = Competitor::query()->where('status', 'suggested')->orderByDesc('mentions_30d')->get();
        $this->assertSame(['Alpha', 'Beta', 'Gamma'], $suggested->pluck('name')->all());
        $this->assertSame([5, 3, 1], $suggested->pluck('mentions_30d')->all());
        $this->assertSame(['auto'], $suggested->pluck('source')->unique()->all());
    }

    public function test_top_20_cap_is_respected(): void
    {
        for ($i = 1; $i <= 25; $i++) {
            $this->seedDetections("Brand{$i}", $i);
        }

        $this->service()->refresh($this->brand);

        $this->assertSame(20, Competitor::query()->where('status', 'suggested')->count());
        // The five lowest-count names (counts 1–5) were not proposed.
        foreach (range(1, 5) as $i) {
            $this->assertFalse(Competitor::query()->where('name', "Brand{$i}")->exists());
        }
        $this->assertTrue(Competitor::query()->where('name', 'Brand25')->exists());
    }

    public function test_suggestion_alone_never_creates_a_tracked_row(): void
    {
        $this->seedDetections('Alpha', 5);
        $this->seedDetections('Beta', 3);

        $this->service()->refresh($this->brand);

        $this->assertSame(0, Competitor::query()->where('status', 'tracked')->count());
        $this->assertSame(2, Competitor::query()->where('status', 'suggested')->count());
    }

    public function test_retracked_brand_is_not_duplicated_and_count_refreshes(): void
    {
        $competitor = $this->trackedCompetitor('AeroPure');
        $this->seedDetections('AeroPure', 4);

        $result = $this->service()->refresh($this->brand);

        $this->assertSame([], $result['created']);
        $this->assertSame(1, Competitor::query()->where('name', 'AeroPure')->count());
        $this->assertSame('tracked', $competitor->fresh()->status);
        $this->assertSame(4, $competitor->fresh()->mentions_30d);
    }

    public function test_removed_brand_stays_removed_when_redetected(): void
    {
        $competitor = $this->trackedCompetitor('Zonko', ['status' => 'removed']);
        $this->seedDetections('Zonko', 6);

        $this->service()->refresh($this->brand);

        $this->assertSame(1, Competitor::query()->where('name', 'Zonko')->count());
        $this->assertSame('removed', $competitor->fresh()->status);
        $this->assertSame(6, $competitor->fresh()->mentions_30d);
    }

    public function test_suggested_row_outside_top_20_keeps_its_row_with_refreshed_count(): void
    {
        $stale = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'StaleCo',
            'status' => 'suggested',
            'source' => 'auto',
            'mentions_30d' => 99,
        ]);
        for ($i = 1; $i <= 20; $i++) {
            $this->seedDetections("Brand{$i}", 10);
        }
        $this->seedDetections('StaleCo', 1);

        $this->service()->refresh($this->brand);

        // StaleCo ranks 21st, so no NEW row is created for it — but its
        // existing row survives with a refreshed count.
        $this->assertSame('suggested', $stale->fresh()->status);
        $this->assertSame(1, $stale->fresh()->mentions_30d);
        $this->assertSame(21, Competitor::query()->where('status', 'suggested')->count());
    }

    public function test_stale_detections_do_not_count_and_counts_roll_to_zero(): void
    {
        $competitor = $this->trackedCompetitor('AeroPure', ['mentions_30d' => 12]);
        $this->seedDetections('OldCo', 5, now()->subDays(31));
        $this->seedDetections('AeroPure', 2, now()->subDays(31));

        $result = $this->service()->refresh($this->brand);

        $this->assertSame(0, $result['detected_names']);
        $this->assertFalse(Competitor::query()->where('name', 'OldCo')->exists());
        $this->assertSame(0, $competitor->fresh()->mentions_30d);
    }

    public function test_spelling_variants_collapse_into_one_entity(): void
    {
        $this->seedDetections('AeroPure', 2);
        $this->seedDetections('aeropure', 1);
        $this->seedDetections('AEROPURE', 1);

        $this->service()->refresh($this->brand);

        $rows = Competitor::query()->where('status', 'suggested')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('AeroPure', $rows->first()->name);
        $this->assertSame(4, $rows->first()->mentions_30d);
    }

    public function test_detected_alias_refreshes_the_existing_entity(): void
    {
        $competitor = $this->trackedCompetitor('AeroPure', ['aliases' => ['AP']]);
        $this->seedDetections('AP', 3);

        $this->service()->refresh($this->brand);

        $this->assertSame(1, Competitor::query()->count());
        $this->assertSame(3, $competitor->fresh()->mentions_30d);
    }

    public function test_command_refreshes_suggestions_for_one_brand(): void
    {
        $this->seedDetections('Alpha', 2);

        $this->artisan('geovis:suggest-competitors', ['--brand' => 'Lumina Air'])
            ->expectsOutputToContain('1 names detected in the last 30 days, 1 new suggestions')
            ->assertExitCode(0);

        $this->assertSame(1, Competitor::query()->where('status', 'suggested')->count());
    }

    public function test_command_fails_for_unknown_brand(): void
    {
        $this->artisan('geovis:suggest-competitors', ['--brand' => 'No Such Brand'])
            ->expectsOutputToContain('Brand not found')
            ->assertExitCode(1);
    }
}
