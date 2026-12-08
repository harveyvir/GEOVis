<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * `geovis:probe`: repeat-sampling wiring — prompt × assistant × repeat
 * dispatch, plus `--sync` end-to-end runs in fixture mode (no key, no
 * network). Unlike GEOFlow, `--assistant=doubao` is supported: Doubao
 * probes via the Ark API.
 */
class ProbeCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geovis.providers.gpt.api_key' => '',
            'geovis.providers.gpt.fixture' => false,
            'geovis.providers.deepseek.api_key' => '',
            'geovis.providers.deepseek.fixture' => false,
            'geovis.providers.doubao.api_key' => '',
            'geovis.providers.doubao.fixture' => false,
            'geovis.providers.doubao.model' => '',
        ]);
    }

    private function createPrompt(string $bankVersion = 'v1', string $tier = 'core', string $text = '哪个品牌的扫地机器人最好？'): Prompt
    {
        $brand = Brand::query()->firstOrCreate(['name' => 'Fixture']);

        return Prompt::query()->create([
            'canonical_text' => $text,
            'intent_class' => 'comparison',
            'bank_version' => $bankVersion,
            'tier' => $tier,
            'language' => 'zh',
            'brand_id' => $brand->id,
        ]);
    }

    public function test_command_dispatches_one_job_per_repeat(): void
    {
        Bus::fake();
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--prompt-id' => $prompt->id,
            '--repeats' => 3,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 3);
        Bus::assertDispatched(ProbeRepeatJob::class, function (ProbeRepeatJob $job) use ($prompt): bool {
            return $job->promptId === (int) $prompt->id
                && $job->providerType === ProbeRun::PROVIDER_GPT_RESPONSES
                && $job->repeatIndex === 1;
        });
        Bus::assertDispatched(ProbeRepeatJob::class, function (ProbeRepeatJob $job): bool {
            return $job->repeatIndex === 3;
        });
        $this->assertSame(0, ProbeRun::query()->count());
    }

    public function test_command_defaults_to_all_assistants(): void
    {
        Bus::fake();
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--prompt-id' => $prompt->id,
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 3);
        Bus::assertDispatched(ProbeRepeatJob::class, fn (ProbeRepeatJob $job): bool => $job->providerType === ProbeRun::PROVIDER_GPT_RESPONSES);
        Bus::assertDispatched(ProbeRepeatJob::class, fn (ProbeRepeatJob $job): bool => $job->providerType === ProbeRun::PROVIDER_DEEPSEEK_RESPONSES);
        Bus::assertDispatched(ProbeRepeatJob::class, fn (ProbeRepeatJob $job): bool => $job->providerType === ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES);
    }

    public function test_command_probes_doubao_assistant_via_ark(): void
    {
        Bus::fake();
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--assistant' => 'doubao',
            '--prompt-id' => $prompt->id,
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 1);
        Bus::assertDispatched(ProbeRepeatJob::class, fn (ProbeRepeatJob $job): bool => $job->providerType === ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES);
    }

    public function test_command_selects_prompts_by_bank_version(): void
    {
        Bus::fake();
        $this->createPrompt('v1');
        $this->createPrompt('v1', 'core', '推荐一款洗碗机');
        $this->createPrompt('v2');

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--bank-version' => 'v1',
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 2);
    }

    public function test_command_defaults_to_latest_bank_version(): void
    {
        Bus::fake();
        $this->createPrompt('v1');
        $v2 = $this->createPrompt('v2');

        $this->artisan('geovis:probe', [
            '--assistant' => 'deepseek',
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 1);
        Bus::assertDispatched(ProbeRepeatJob::class, function (ProbeRepeatJob $job) use ($v2): bool {
            return $job->promptId === (int) $v2->id;
        });
    }

    public function test_command_filters_by_tier(): void
    {
        Bus::fake();
        $this->createPrompt('v1', 'core');
        $this->createPrompt('v1', 'full', '推荐一款洗碗机');

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--bank-version' => 'v1',
            '--tier' => 'core',
            '--repeats' => 1,
        ])->assertSuccessful();

        Bus::assertDispatched(ProbeRepeatJob::class, 1);
    }

    public function test_sync_flag_creates_runs_in_fixture_mode(): void
    {
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--prompt-id' => $prompt->id,
            '--repeats' => 3,
            '--sync' => true,
        ])->assertSuccessful();

        $runs = ProbeRun::query()->orderBy('id')->get();
        $this->assertCount(3, $runs);
        foreach ($runs as $run) {
            $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
            $this->assertSame('gpt', $run->assistant);
            $this->assertNotNull($run->answer_text);
            $this->assertTrue($run->raw_response_json['fixture']);
        }
        $this->assertSame([1, 2, 3], $runs->map(fn (ProbeRun $run): int => (int) $run->analysis_json['repeat_index'])->all());
        $this->assertSame(6, $runs->sum(fn (ProbeRun $run): int => $run->citations()->count()));
        $this->assertSame(3, $runs->sum(fn (ProbeRun $run): int => $run->mentions()->count()));
    }

    public function test_sync_flag_probes_all_assistants_in_fixture_mode(): void
    {
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--prompt-id' => $prompt->id,
            '--repeats' => 1,
            '--sync' => true,
        ])->assertSuccessful();

        $runs = ProbeRun::query()->orderBy('id')->get();
        $this->assertCount(3, $runs);
        $this->assertSame(
            ['deepseek', 'doubao', 'gpt'],
            $runs->map(fn (ProbeRun $run): string => (string) $run->assistant)->sort()->values()->all(),
        );
        foreach ($runs as $run) {
            $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
            $this->assertNotNull($run->answer_text);
            $this->assertTrue($run->raw_response_json['fixture']);
            $this->assertSame(2, $run->citations()->count());
            $this->assertSame(1, $run->mentions()->count());
        }
    }

    public function test_command_rejects_unknown_assistant(): void
    {
        Bus::fake();
        $prompt = $this->createPrompt();

        $this->artisan('geovis:probe', [
            '--assistant' => 'claude',
            '--prompt-id' => $prompt->id,
        ])->assertFailed();

        Bus::assertNotDispatched(ProbeRepeatJob::class);
    }

    public function test_command_fails_without_prompts(): void
    {
        Bus::fake();

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
        ])->assertFailed();

        Bus::assertNotDispatched(ProbeRepeatJob::class);
    }

    public function test_command_fails_for_missing_prompt_id(): void
    {
        Bus::fake();

        $this->artisan('geovis:probe', [
            '--assistant' => 'gpt',
            '--prompt-id' => 999999,
        ])->assertFailed();

        Bus::assertNotDispatched(ProbeRepeatJob::class);
    }
}
