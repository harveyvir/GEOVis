<?php

namespace Tests\Feature\GeoVis\Reports;

use App\Models\Brand;
use App\Models\Report;
use App\Services\GeoVis\Reports\ReportService;
use Carbon\Carbon;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Scheduled insight reports on fixture data ("Lumina Air": 12 prompts /
 * 72 runs / 381 citations / 154 mentions; gpt 36 + doubao 36 runs on
 * 2026-11-10..12, no deepseek runs). Weekly reports anchored at
 * 2026-11-18 cover Mon 2026-11-09 – Sun 2026-11-15, which contains all
 * fixture runs.
 */
class ReportServiceTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();
    }

    private function service(): ReportService
    {
        return app(ReportService::class);
    }

    public function test_generate_weekly_builds_the_expected_payload(): void
    {
        $report = $this->service()->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));

        $this->assertSame('weekly', $report->type);
        $this->assertSame('2026-11-09', $report->period_start->toDateString());
        $this->assertSame('2026-11-15', $report->period_end->toDateString());
        $this->assertNotNull($report->generated_at);

        $payload = $report->payload;
        $this->assertSame('Lumina Air', $payload['brand']);
        $this->assertSame('weekly', $payload['type']);
        $this->assertSame(['start' => '2026-11-09', 'end' => '2026-11-15'], $payload['period']);
        $this->assertArrayHasKey('scope_note', $payload);
        $this->assertSame(['gpt', 'doubao', 'deepseek'], array_keys($payload['assistants']));

        // Per-assistant, never blended; n stated everywhere.
        $gpt = $payload['assistants']['gpt'];
        $this->assertSame(36, $gpt['n_runs']);
        $this->assertSame(36, $gpt['n_answers']);
        $this->assertSame(36, $gpt['period']['n_runs']);
        $this->assertSame(36, $gpt['period']['n_answers']);
        $this->assertSame(0.6944, round($gpt['metrics']['mention_rate']['rate'], 4));
        $this->assertSame(36, $gpt['metrics']['mention_rate']['n']);
        $this->assertArrayHasKey('n_lost_answers', $gpt['gaps']);
        $this->assertArrayHasKey('recommended_never_cited', $gpt['gaps']);
        $this->assertSame([], $gpt['gaps']['recommended_never_cited']);
        $this->assertNotEmpty($gpt['top_sources']['domains']);
        $this->assertSame(169, $gpt['top_sources']['n']);

        $deepseek = $payload['assistants']['deepseek'];
        $this->assertSame(0, $deepseek['n_answers']);
        $this->assertSame(0, $deepseek['period']['n_runs']);

        // Competitor standings: the 4 tracked competitors, period-scoped.
        $this->assertCount(4, $payload['competitors']);
        $names = array_column($payload['competitors'], 'name');
        $this->assertEqualsCanonicalizing(['AeroPure', 'ClearWind', 'PureHaven', 'Breeza'], $names);
        foreach ($payload['competitors'] as $row) {
            $this->assertGreaterThan(0, $row['period_mentions']);
            $this->assertGreaterThan(0, $row['period_answers']);
            $this->assertSame('tracked', $row['status']);
        }
        $this->assertSame([], $payload['suggested']);
    }

    public function test_generate_is_idempotent_for_the_same_period(): void
    {
        $first = $this->service()->generate($this->brand, 'weekly', Carbon::parse('2026-11-18'));
        $second = $this->service()->generate($this->brand, 'weekly', Carbon::parse('2026-11-19'));

        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, Report::query()->count());
    }

    public function test_monthly_period_is_the_previous_calendar_month(): void
    {
        [$start, $end] = $this->service()->periodFor('monthly', Carbon::parse('2026-11-18'));

        $this->assertSame('2026-10-01', $start->toDateString());
        $this->assertSame('2026-10-31', $end->toDateString());
    }

    public function test_weekly_period_is_the_previous_full_week(): void
    {
        // A Monday anchor covers the week that just ended.
        [$start, $end] = $this->service()->periodFor('weekly', Carbon::parse('2026-11-16'));

        $this->assertSame('2026-11-09', $start->toDateString());
        $this->assertSame('2026-11-15', $end->toDateString());
    }

    public function test_generate_rejects_an_unknown_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Unknown report type 'daily'");

        $this->service()->generate($this->brand, 'daily', Carbon::parse('2026-11-18'));
    }

    public function test_command_generates_a_weekly_report(): void
    {
        $this->artisan('geovis:reports:generate', [
            '--type' => 'weekly',
            '--brand' => 'Lumina Air',
            '--date' => '2026-11-18',
        ])->expectsOutputToContain('Weekly report for Lumina Air: 2026-11-09 to 2026-11-15')
            ->assertExitCode(0);

        $this->assertSame(1, Report::query()->count());
    }

    public function test_command_rejects_an_unknown_type(): void
    {
        $this->artisan('geovis:reports:generate', ['--type' => 'daily'])
            ->expectsOutputToContain("Unknown report type 'daily'")
            ->assertExitCode(1);
    }

    public function test_command_fails_for_unknown_brand(): void
    {
        $this->artisan('geovis:reports:generate', ['--brand' => 'No Such Brand'])
            ->expectsOutputToContain('Brand not found')
            ->assertExitCode(1);
    }
}
