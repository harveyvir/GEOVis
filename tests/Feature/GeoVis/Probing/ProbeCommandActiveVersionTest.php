<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\Prompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * P4 activation semantics in the probe command: the default bank
 * version is the ACTIVE version, not the latest generated one — a
 * generated-but-unreviewed version must never be probed by default.
 * (The no-active-version fallback to latest-created is covered by
 * ProbeCommandTest::test_command_defaults_to_latest_bank_version.)
 */
class ProbeCommandActiveVersionTest extends TestCase
{
    use RefreshDatabase;

    private function createPrompt(Brand $brand, string $bankVersion, string $text): Prompt
    {
        return Prompt::query()->create([
            'canonical_text' => $text,
            'intent_class' => 'discovery',
            'bank_version' => $bankVersion,
            'tier' => 'core',
            'language' => 'en',
            'brand_id' => $brand->id,
        ]);
    }

    public function test_probe_defaults_to_the_active_version_not_the_latest(): void
    {
        Bus::fake();
        $brand = Brand::query()->create(['name' => 'NovaHome']);
        $active = $this->createPrompt($brand, 'v1', 'What is the best smart lighting?');
        $this->createPrompt($brand, 'v2', 'What is the best home security?');
        $brand->update(['active_bank_version' => 'v1']);

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 1);
        Bus::assertDispatched(ProbeRepeatJob::class, function (ProbeRepeatJob $job) use ($active): bool {
            return $job->promptId === (int) $active->id;
        });
    }

    public function test_explicit_bank_version_overrides_the_active_version(): void
    {
        Bus::fake();
        $brand = Brand::query()->create(['name' => 'NovaHome']);
        $this->createPrompt($brand, 'v1', 'What is the best smart lighting?');
        $v2 = $this->createPrompt($brand, 'v2', 'What is the best home security?');
        $brand->update(['active_bank_version' => 'v1']);

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--bank-version' => 'v2',
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 1);
        Bus::assertDispatched(ProbeRepeatJob::class, function (ProbeRepeatJob $job) use ($v2): bool {
            return $job->promptId === (int) $v2->id;
        });
    }
}
