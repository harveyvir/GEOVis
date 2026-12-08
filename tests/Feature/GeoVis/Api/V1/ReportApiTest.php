<?php

namespace Tests\Feature\GeoVis\Api\V1;

use App\Models\Brand;
use App\Models\Report;
use App\Models\User;
use App\Services\GeoVis\Reports\ReportService;
use Carbon\Carbon;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Report API: list, read, export (CSV + JSON). Reports are frozen
 * snapshots — the API serves the stored payload, it never recomputes.
 */
class ReportApiTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private Report $report;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();
        $this->report = app(ReportService::class)->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));

        $user = User::factory()->create();
        $this->token = $user->createToken('test')->plainTextToken;
    }

    private function api(): self
    {
        return $this->withToken($this->token);
    }

    public function test_reports_index_lists_summaries(): void
    {
        $data = $this->api()->getJson(route('api.v1.brands.reports', ['brand' => $this->brand->id]))
            ->assertOk()->json();

        $this->assertSame(1, $data['total']);
        $this->assertSame('weekly', $data['reports'][0]['type']);
        $this->assertSame('2026-11-09', $data['reports'][0]['period_start']);
        $this->assertSame('2026-11-15', $data['reports'][0]['period_end']);
        $this->assertArrayHasKey('generated_at', $data['reports'][0]);
    }

    public function test_reports_show_returns_the_stored_payload(): void
    {
        $data = $this->api()->getJson(route('api.v1.brands.reports.show', [
            'brand' => $this->brand->id, 'report' => $this->report->id,
        ]))->assertOk()->json();

        $this->assertSame('weekly', $data['type']);
        $this->assertSame('Lumina Air', $data['payload']['brand']);
        $this->assertSame(['gpt', 'doubao', 'deepseek'], array_keys($data['payload']['assistants']));
        $this->assertSame(36, $data['payload']['assistants']['gpt']['n_answers']);
    }

    public function test_reports_export_json_returns_the_payload(): void
    {
        $response = $this->api()->getJson(route('api.v1.brands.reports.export', [
            'brand' => $this->brand->id, 'report' => $this->report->id, 'format' => 'json',
        ]))->assertOk();

        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame('Lumina Air', $response->json('payload.brand'));
    }

    public function test_reports_export_csv_has_the_flattened_sections(): void
    {
        $response = $this->api()->get(route('api.v1.brands.reports.export', [
            'brand' => $this->brand->id, 'report' => $this->report->id, 'format' => 'csv',
        ]))->assertOk();

        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));
        $csv = (string) $response->getContent();
        $this->assertStringContainsString('section,assistant,metric,rate,count,n', $csv);
        $this->assertStringContainsString('assistant_metric,gpt,mention_rate', $csv);
        $this->assertStringContainsString('competitor', $csv);
        $this->assertStringContainsString('AeroPure', $csv);
        $this->assertStringContainsString('source,gpt', $csv);
    }

    public function test_reports_export_rejects_an_unknown_format(): void
    {
        $this->api()->getJson(route('api.v1.brands.reports.export', [
            'brand' => $this->brand->id, 'report' => $this->report->id, 'format' => 'pdf',
        ]))->assertStatus(400);
    }

    public function test_reports_404_for_another_brands_report(): void
    {
        $other = Brand::query()->create(['name' => 'Other Brand']);

        $this->api()->getJson(route('api.v1.brands.reports.show', [
            'brand' => $other->id, 'report' => $this->report->id,
        ]))->assertStatus(404);

        $this->api()->getJson(route('api.v1.brands.reports.export', [
            'brand' => $other->id, 'report' => $this->report->id, 'format' => 'json',
        ]))->assertStatus(404);
    }

    public function test_reports_require_auth(): void
    {
        $this->getJson(route('api.v1.brands.reports', ['brand' => $this->brand->id]))->assertStatus(401);
        $this->getJson(route('api.v1.brands.reports.show', ['brand' => $this->brand->id, 'report' => $this->report->id]))
            ->assertStatus(401);
    }
}
