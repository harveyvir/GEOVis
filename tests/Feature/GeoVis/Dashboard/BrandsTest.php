<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\Competitor;
use App\Models\CompetitorDetection;
use App\Models\Mention;
use App\Models\PlatformPost;
use App\Models\ProbeRun;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BrandsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->create());
    }

    private function brand(string $name, bool $activated = true): Brand
    {
        $brand = Brand::query()->create([
            'name' => $name,
            'website_url' => 'https://example.com/',
            'language' => 'en',
            'brand_understanding_json' => ['terms' => [$name]],
            'active_bank_version' => $activated ? 'v1' : null,
        ]);
        $topic = $brand->topics()->create(['name' => 'Air quality', 'intent' => 'discovery']);
        $brand->prompts()->create([
            'canonical_text' => 'Which air purifier is best?',
            'bank_version' => 'v1', 'tier' => 'core', 'language' => 'en', 'topic_id' => $topic->id,
        ]);

        return $brand;
    }

    public function test_brands_lists_completed_and_incomplete_brands_with_setup_entry_points(): void
    {
        $ready = $this->brand('Ready Brand');
        $draft = $this->brand('Draft Brand', false);
        $topics = Brand::query()->create(['name' => 'Topics Only', 'brand_understanding_json' => []]);
        $fetch = Brand::query()->create(['name' => 'Fetch Interrupted', 'website_url' => 'https://example.com']);

        $this->get(route('brands.index'))->assertOk()
            ->assertSee('Ready Brand')->assertSee('Draft Brand')->assertSee('Setup incomplete')
            ->assertSee(route('brands.create'), false)
            ->assertSee(route('brands.edit', $ready), false)
            ->assertSee(route('onboarding.bank', $draft), false)
            ->assertSee(route('onboarding.topics', $topics), false)
            ->assertSee(route('onboarding.retry-fetch', $fetch), false);
        $this->get(route('brands.create'))->assertOk()->assertSee('Step 1 of 3')->assertSee('Brand + website');
        $this->get(route('onboarding.create'))->assertOk();
        $this->get(route('onboarding.bank', $draft))->assertSee(route('brands.index'), false);
    }

    public function test_empty_brands_page_offers_onboarding(): void
    {
        $this->get(route('brands.index'))->assertOk()->assertSee('No brands yet')->assertSee('Add brand');
    }

    public function test_management_page_links_to_existing_topics_bank_and_monitoring(): void
    {
        $brand = $this->brand('Managed');
        $this->get(route('brands.edit', $brand))->assertOk()
            ->assertSee('Brand settings')->assertSee('Delete brand')
            ->assertSee(route('onboarding.topics', $brand), false)
            ->assertSee(route('onboarding.bank', $brand), false)
            ->assertSee(route('dashboard.prompts', $brand), false)
            ->assertSee(route('dashboard', ['brand' => $brand->id]), false);
    }

    public function test_settings_update_preserves_existing_banks_and_understanding(): void
    {
        $brand = $this->brand('Before');
        $prompt = $brand->prompts()->firstOrFail();
        $understanding = $brand->brand_understanding_json;
        $this->patch(route('brands.update', $brand), [
            'name' => 'After', 'website_url' => 'https://new.example.com/', 'language' => 'zh-CN',
        ])->assertRedirect(route('brands.edit', $brand))->assertSessionHasNoErrors();

        $brand->refresh();
        $this->assertSame('After', $brand->name);
        $this->assertSame('https://new.example.com/', $brand->website_url);
        $this->assertSame('zh-CN', $brand->language);
        $this->assertSame('v1', $brand->active_bank_version);
        $this->assertSame($understanding, $brand->brand_understanding_json);
        $this->assertSame('Which air purifier is best?', $prompt->fresh()->canonical_text);
    }

    public function test_settings_reject_duplicate_name_unsafe_url_and_invalid_language(): void
    {
        $brand = $this->brand('First');
        $this->brand('Taken');
        $this->patch(route('brands.update', $brand), [
            'name' => 'Taken', 'website_url' => 'javascript:alert(1)', 'language' => 'invalid',
        ])->assertSessionHasErrors(['name', 'website_url', 'language']);
        $this->assertSame('First', $brand->fresh()->name);
        $this->patch(route('brands.update', $brand), [
            'name' => 'First', 'website_url' => null, 'language' => 'en',
        ])->assertSessionHasNoErrors();
    }

    public function test_deletion_requires_the_correct_brand_name(): void
    {
        $brand = $this->brand('Keep Me');
        foreach ([[], ['confirmation' => 'Other Brand']] as $payload) {
            $this->delete(route('brands.destroy', $brand), $payload)->assertSessionHasErrors('confirmation');
            $this->assertDatabaseHas('brands', ['id' => $brand->id]);
        }
    }

    public function test_deletion_cleans_completed_brand_history_without_deleting_other_brands_or_shared_posts(): void
    {
        $brand = $this->brand('Delete Me');
        $other = $this->brand('Keep Me');
        $prompt = $brand->prompts()->firstOrFail();
        $competitor = Competitor::query()->create(['brand_id' => $brand->id, 'name' => 'Rival']);
        $run = ProbeRun::query()->create(['prompt_id' => $prompt->id, 'keyword' => 'air purifier', 'provider_type' => 'gpt_responses', 'status' => 'completed']);
        $citation = Citation::query()->create(['probe_run_id' => $run->id, 'url' => 'https://example.com/source']);
        Mention::query()->create(['probe_run_id' => $run->id, 'entity' => 'Rival', 'competitor_id' => $competitor->id]);
        CompetitorDetection::query()->create(['probe_run_id' => $run->id, 'name' => 'Rival']);
        Report::query()->create(['brand_id' => $brand->id, 'type' => 'weekly', 'period_start' => '2026-12-01', 'period_end' => '2026-12-07', 'payload' => []]);
        $post = PlatformPost::query()->create(['citation_id' => $citation->id, 'video_id' => 'video-1', 'url' => 'https://www.douyin.com/video/1']);

        $this->delete(route('brands.destroy', $brand), ['confirmation' => 'Delete Me'])
            ->assertRedirect(route('brands.index'))->assertSessionHasNoErrors();

        foreach (['brands', 'prompts', 'topics', 'competitors', 'reports'] as $table) {
            $this->assertDatabaseMissing($table, [$table === 'brands' ? 'id' : 'brand_id' => $brand->id]);
        }
        $this->assertDatabaseMissing('probe_runs', ['id' => $run->id]);
        foreach (['citations', 'mentions', 'competitor_detections'] as $table) {
            $this->assertDatabaseMissing($table, ['probe_run_id' => $run->id]);
        }
        $this->assertDatabaseHas('brands', ['id' => $other->id]);
        $this->assertSame(1, $other->prompts()->count());
        $this->assertNotNull($post->fresh());
        $this->assertNull($post->fresh()->citation_id);
        $this->assertSame(0, ProbeRun::query()->whereNull('prompt_id')->count());
    }

    public function test_deletion_is_blocked_while_probes_are_queued_or_running(): void
    {
        $brand = $this->brand('Busy');
        $run = ProbeRun::query()->create(['prompt_id' => $brand->prompts()->firstOrFail()->id, 'keyword' => 'test', 'provider_type' => 'gpt_responses', 'status' => 'queued']);
        foreach (['queued', 'running'] as $status) {
            $run->update(['status' => $status]);
            $this->delete(route('brands.destroy', $brand), ['confirmation' => 'Busy'])
                ->assertRedirect(route('brands.edit', $brand))->assertSessionHasErrors('confirmation');
            $this->assertDatabaseHas('brands', ['id' => $brand->id]);
        }
    }

    public function test_last_brand_deletion_returns_to_an_empty_brands_page(): void
    {
        $brand = $this->brand('Last');
        $this->delete(route('brands.destroy', $brand), ['confirmation' => 'Last'])
            ->assertRedirect(route('brands.index'));
        $this->get(route('brands.index'))->assertOk()->assertSee('No brands yet');
    }

    public function test_brand_management_requires_login(): void
    {
        $brand = $this->brand('Private');
        auth()->logout();
        foreach (['brands.index', 'brands.create', 'brands.edit'] as $route) {
            $this->get(route($route, $route === 'brands.edit' ? $brand : []))->assertRedirect(route('login'));
        }
        $this->patch(route('brands.update', $brand), ['name' => 'Changed'])->assertRedirect(route('login'));
        $this->delete(route('brands.destroy', $brand), ['confirmation' => 'Private'])->assertRedirect(route('login'));
        $this->assertDatabaseHas('brands', ['id' => $brand->id]);
    }
}
