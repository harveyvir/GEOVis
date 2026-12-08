<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Report;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BrandSelectionTest extends TestCase
{
    use RefreshDatabase;

    private Brand $first;

    private Brand $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AnalysisFixtureSeeder::class);
        $this->first = Brand::query()->orderBy('id')->firstOrFail();
        $this->other = Brand::query()->create(['name' => 'NovaHome', 'language' => 'en', 'active_bank_version' => 'v1']);
        $this->actingAs(User::factory()->create());
    }

    private function assertSelected(TestResponse $response, string $url): void
    {
        $this->assertSame(1, substr_count($response->getContent(), 'id="nav-brand-switcher"'));
        $this->assertMatchesRegularExpression('~<option value="'.preg_quote(e($url), '~').'"\s+selected\s*>~', $response->getContent());
    }

    public function test_overview_selection_controls_all_navigation_links_and_is_remembered(): void
    {
        $response = $this->get(route('dashboard', ['brand' => $this->other->id]));
        $response->assertOk()->assertSessionHas('dashboard.brand_id', $this->other->id);
        $this->assertSelected($response, route('dashboard', ['brand' => $this->other->id]));
        $response->assertDontSee('id="brand-switcher"', false);
        foreach (self::panels() as [$panel]) {
            $response->assertSee('href="'.route($panel, ['brand' => $this->other->id]).'"', false);
        }

        $response = $this->get(route('dashboard'));
        $response->assertOk()->assertViewHas('brand', fn (Brand $brand): bool => $brand->is($this->other));
        $this->assertSelected($response, route('dashboard', ['brand' => $this->other->id]));
    }

    #[DataProvider('panels')]
    public function test_each_panel_can_switch_brands_and_route_selection_wins(string $panel): void
    {
        $response = $this->withSession(['dashboard.brand_id' => $this->first->id])
            ->get(route($panel, ['brand' => $this->other->id]));
        $response->assertOk()->assertSessionHas('dashboard.brand_id', $this->other->id);
        $this->assertSelected($response, route($panel, ['brand' => $this->other->id]));
        $response->assertSee('value="'.route($panel, ['brand' => $this->first->id]).'"', false);
        $response->assertSee('href="'.e(route('dashboard', ['brand' => $this->other->id])).'"', false);
    }

    public static function panels(): array
    {
        return array_map(static fn (string $panel): array => ['dashboard.'.$panel], ['answers', 'sources', 'gaps', 'competitors', 'prompts', 'reports']);
    }

    public function test_switching_an_answer_clears_answer_and_prompt_ids_but_keeps_shared_filters(): void
    {
        $run = ProbeRun::query()->whereHas('prompt', fn ($query) => $query->where('brand_id', $this->first->id))->firstOrFail();
        $filters = ['assistant' => 'gpt', 'channel' => 'api', 'market' => 'US'];
        $response = $this->get(route('dashboard.answers.show', [
            'brand' => $this->first->id, 'run' => $run->uuid, 'prompt_id' => $run->prompt->uuid, ...$filters,
        ]));
        $response->assertOk();
        $target = route('dashboard.answers', [...$filters, 'brand' => $this->other->id]);
        $response->assertSee('value="'.e($target).'"', false);
        $this->get($target)->assertOk()->assertSessionHas('dashboard.brand_id', $this->other->id);
    }

    public function test_switching_reports_does_not_carry_the_previous_brands_report_id(): void
    {
        $report = Report::query()->create([
            'brand_id' => $this->first->id, 'type' => 'weekly', 'period_start' => '2026-12-01',
            'period_end' => '2026-12-07', 'generated_at' => now(), 'payload' => [],
        ]);
        $response = $this->get(route('dashboard.reports', ['brand' => $this->first->id, 'report' => $report->id]));
        $response->assertOk();
        $target = route('dashboard.reports', ['brand' => $this->other->id]);
        $response->assertSee('value="'.$target.'"', false);
        $this->get($target)->assertOk();
    }

    public function test_accounts_navigation_preserves_the_selection(): void
    {
        Http::fake(['*' => Http::response(['status' => 'ok', 'accounts' => [], 'current_job' => null])]);
        $this->get(route('dashboard', ['brand' => $this->other->id]))->assertOk();
        $response = $this->get(route('dashboard.accounts'))->assertOk()
            ->assertSee('href="'.route('dashboard.answers', ['brand' => $this->other->id]).'"', false)
            ->assertSessionHas('dashboard.brand_id', $this->other->id);
        $this->assertMatchesRegularExpression('~<option value="'.$this->other->id.'"\s+selected\s*>NovaHome</option>~', $response->getContent());
        $this->get(route('dashboard'))->assertViewHas('brand', fn (Brand $brand): bool => $brand->is($this->other));
    }

    public function test_explicit_overview_selection_overrides_the_remembered_brand(): void
    {
        $response = $this->withSession(['dashboard.brand_id' => $this->other->id])
            ->get(route('dashboard', ['brand' => $this->first->id]));
        $response->assertOk()->assertSessionHas('dashboard.brand_id', $this->first->id);
        $this->assertSelected($response, route('dashboard', ['brand' => $this->first->id]));
    }

    public function test_deleted_selection_falls_back_but_an_explicit_unknown_brand_is_404(): void
    {
        $id = $this->other->id;
        $this->other->delete();
        $this->withSession(['dashboard.brand_id' => $id])->get(route('dashboard'))
            ->assertOk()->assertSessionHas('dashboard.brand_id', $this->first->id);
        $this->get(route('dashboard', ['brand' => $id]))->assertNotFound();
    }
}
