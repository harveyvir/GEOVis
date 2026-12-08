<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\ProbeSchedule;
use App\Models\Prompt;
use App\Models\User;
use App\Services\GeoVis\Probing\ProbeTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProbeScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Bus::fake();
        $this->actingAs(User::factory()->create());
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00:00', 'UTC'));
    }

    private function brand(): Brand
    {
        $brand = Brand::create(['name' => 'Schedule brand', 'active_bank_version' => 'v2']);
        foreach (['v1', 'v2'] as $version) {
            foreach (['core', 'full'] as $tier) {
                Prompt::create(['brand_id' => $brand->id, 'bank_version' => $version, 'tier' => $tier, 'canonical_text' => "$version $tier"]);
            }
        }

        return $brand;
    }

    private function data(): array
    {
        return ['bank_version' => 'v1', 'assistant' => 'deepseek', 'scope' => 'full', 'repeats' => 2,
            'frequency' => 'daily', 'time' => '09:00', 'timezone' => 'Asia/Shanghai'];
    }

    public function test_create_pins_brand_and_bank_without_running_collection(): void
    {
        $brand = $this->brand();
        $this->post(route('dashboard.schedules.store', $brand), $this->data())->assertSessionHasNoErrors();
        $schedule = ProbeSchedule::firstOrFail();
        $this->assertSame($brand->id, $schedule->brand_id);
        $this->assertSame('v1', $schedule->bank_version);
        $this->assertSame('2026-12-08 01:00:00', $schedule->next_run_at->toDateTimeString());
        Bus::assertNothingDispatched();
        $this->get(route('dashboard', ['brand' => $brand->id]))->assertOk()->assertSee('Scheduled collection')->assertSee('All prompts in this bank');
    }

    public function test_due_schedule_uses_pinned_bank_repeats_and_dispatches_once(): void
    {
        $brand = $this->brand();
        $this->post(route('dashboard.schedules.store', $brand), $this->data());
        config(['geovis.providers.deepseek.api_key' => 'fake', 'geovis.providers.deepseek.fixture' => false]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 01:01:00', 'UTC'));
        $this->artisan('geovis:run-schedules')->assertSuccessful();
        $this->artisan('geovis:run-schedules')->assertSuccessful();
        Bus::assertDispatchedTimes(ProbeRepeatJob::class, 4);
        $ids = $brand->prompts()->where('bank_version', 'v1')->pluck('id')->all();
        Bus::assertDispatched(ProbeRepeatJob::class, fn ($job) => in_array($job->promptId, $ids) && $job->providerType === 'deepseek_responses');
        $this->assertSame('2026-12-09 01:00:00', ProbeSchedule::first()->next_run_at->toDateTimeString());
    }

    public function test_pause_resume_and_delete_are_brand_scoped(): void
    {
        $brand = $this->brand();
        $this->post(route('dashboard.schedules.store', $brand), $this->data());
        $schedule = ProbeSchedule::first();
        $other = Brand::create(['name' => 'Other']);
        $this->patch(route('dashboard.schedules.toggle', [$other, $schedule]))->assertNotFound();
        $this->delete(route('dashboard.schedules.destroy', [$other, $schedule]))->assertNotFound();
        $this->patch(route('dashboard.schedules.toggle', [$brand, $schedule]))->assertRedirect();
        $this->assertFalse($schedule->fresh()->enabled);
        $this->travelTo(CarbonImmutable::parse('2026-12-09 02:00:00', 'UTC'));
        $this->artisan('geovis:run-schedules')->assertSuccessful();
        Bus::assertNothingDispatched();
        $this->patch(route('dashboard.schedules.toggle', [$brand, $schedule]));
        $this->assertSame('2026-12-10 01:00:00', $schedule->fresh()->next_run_at->toDateTimeString());
        $this->delete(route('dashboard.schedules.destroy', [$brand, $schedule]));
        $this->assertDatabaseCount('probe_schedules', 0);
    }

    public function test_missing_credentials_records_error_instead_of_creating_demo_runs(): void
    {
        $brand = $this->brand();
        $this->post(route('dashboard.schedules.store', $brand), $this->data());
        config(['geovis.providers.deepseek.api_key' => '']);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 02:00:00', 'UTC'));
        $this->artisan('geovis:run-schedules')->assertSuccessful();
        $this->assertStringContainsString('live API key', ProbeSchedule::first()->last_error);
        Bus::assertNothingDispatched();
    }

    public function test_weekly_timezone_and_foreign_bank_validation(): void
    {
        $brand = $this->brand();
        $this->post(route('dashboard.schedules.store', $brand), array_replace($this->data(), ['bank_version' => 'foreign']))->assertSessionHasErrors('bank_version');
        $this->post(route('dashboard.schedules.store', $brand), array_replace($this->data(), ['timezone' => 'invalid']))->assertSessionHasErrors('timezone');
        $this->post(route('dashboard.schedules.store', $brand), array_replace($this->data(), ['frequency' => 'weekly', 'weekday' => 0]));
        $this->assertSame('2026-12-13 01:00:00', ProbeSchedule::first()->next_run_at->toDateTimeString());
        $brand->delete();
        $this->assertDatabaseCount('probe_schedules', 0);
    }

    public function test_manual_full_scope_includes_core_and_full_prompts(): void
    {
        $brand = $this->brand();
        $result = app(ProbeTrigger::class)->trigger($brand, 'deepseek', ['tier' => 'full', 'repeats' => 1]);
        $this->assertSame(2, $result['dispatched']);
        $this->assertSame('v2', $result['bank_version']);
    }
}
