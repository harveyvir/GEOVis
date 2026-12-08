<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\User;
use App\Services\GeoVis\Reports\ReportService;
use Carbon\Carbon;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P6 dashboard surfaces: the reports page (latest report + list +
 * export buttons) and the competitor rail's working accept/remove/
 * manual-add buttons (the same registry service the API uses).
 */
class ReportsDashboardTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());
    }

    public function test_reports_page_with_no_reports_is_an_honest_empty_state(): void
    {
        $this->get(route('dashboard.reports', ['brand' => $this->brand->id]))
            ->assertOk()
            ->assertSee('No reports yet')
            ->assertSee('geovis:reports:generate');
    }

    public function test_reports_page_shows_the_latest_report_with_export_buttons(): void
    {
        app(ReportService::class)->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));

        $this->get(route('dashboard.reports', ['brand' => $this->brand->id]))
            ->assertOk()
            ->assertSee('Weekly report: 2026-11-09 to 2026-11-15')
            ->assertSee('AeroPure')
            ->assertSee('format=csv', escape: false)
            ->assertSee('format=json', escape: false);
    }

    public function test_reports_page_can_show_a_specific_report(): void
    {
        $weekly = app(ReportService::class)->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));
        app(ReportService::class)->generate($this->brand, 'monthly', Carbon::parse('2026-11-18'));

        // The monthly report is latest; ?report= picks the weekly one.
        // The list still shows the monthly row (type cell "Monthly").
        $this->get(route('dashboard.reports', ['brand' => $this->brand->id, 'report' => $weekly->id]))
            ->assertOk()
            ->assertSee('Weekly report: 2026-11-09 to 2026-11-15')
            ->assertSee('Monthly');
    }

    public function test_reports_page_404s_for_an_unknown_report(): void
    {
        $this->get(route('dashboard.reports', ['brand' => $this->brand->id, 'report' => 999999]))
            ->assertStatus(404);
    }

    public function test_overview_rail_accept_button_tracks_a_suggested_competitor(): void
    {
        $suggested = Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'Suggested Co',
            'status' => 'suggested',
            'source' => 'auto',
            'mentions_30d' => 7,
        ]);

        $this->get(route('dashboard', ['brand' => $this->brand->id]))
            ->assertOk()
            ->assertSee('Suggested Co');

        $this->post(route('dashboard.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $suggested->id,
        ]))->assertRedirect();

        $this->assertSame('tracked', $suggested->fresh()->status);
    }

    public function test_competitors_page_remove_and_manual_add_buttons_work(): void
    {
        $tracked = Competitor::query()->where('name', 'Breeza')->firstOrFail();

        $this->post(route('dashboard.competitors.remove', [
            'brand' => $this->brand->id, 'competitor' => $tracked->id,
        ]))->assertRedirect();
        $this->assertSame('removed', $tracked->fresh()->status);

        $this->post(route('dashboard.competitors.store', ['brand' => $this->brand->id]), [
            'name' => 'HandAdded',
            'domains' => 'handadded.example.com',
            'aliases' => 'HA, Hand Added',
        ])->assertRedirect();

        $added = Competitor::query()->where('name', 'HandAdded')->firstOrFail();
        $this->assertSame('tracked', $added->status);
        $this->assertSame(['handadded.example.com'], $added->domains);
        $this->assertSame(['HA', 'Hand Added'], $added->aliases);
    }

    public function test_competitors_page_manual_add_reports_an_alias_conflict(): void
    {
        Competitor::query()->where('name', 'AeroPure')->firstOrFail()->update(['aliases' => ['AP']]);

        $this->post(route('dashboard.competitors.store', ['brand' => $this->brand->id]), [
            'name' => 'NewCo',
            'aliases' => 'AP',
        ])->assertRedirect()
            ->assertSessionHas('competitor_error');

        $this->assertFalse(Competitor::query()->where('name', 'NewCo')->exists());
    }

    public function test_competitor_actions_404_for_another_brands_competitor(): void
    {
        $other = Brand::query()->create(['name' => 'Other Brand']);
        $competitor = Competitor::query()->create([
            'brand_id' => $other->id,
            'name' => 'Elsewhere',
            'status' => 'suggested',
            'source' => 'auto',
        ]);

        $this->post(route('dashboard.competitors.accept', [
            'brand' => $this->brand->id, 'competitor' => $competitor->id,
        ]))->assertStatus(404);
    }
}
