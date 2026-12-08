<?php

namespace Tests\Feature\GeoVis\Import;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Prompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * `geovis:export-prompt-bank` + `geovis:export-entities`: collector
 * input exports.
 *
 * The prompt-bank test validates the exported file against the vendored
 * collector's own `validate-prompts` rules (and the entities file
 * against the extractor's `load_entities`) by running the Python tools
 * — skipped when python3 is unavailable.
 */
class CollectorExporterTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->brand = Brand::query()->create([
            'name' => 'NovaHome',
            'aliases' => ['Nova Home', 'NH'],
            'active_bank_version' => 'v1',
        ]);
        $this->tmpDir = sys_get_temp_dir().'/geovis-export-test-'.uniqid();
        File::makeDirectory($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmpDir);

        parent::tearDown();
    }

    private function createPrompt(string $text, string $version, bool $branded = false, ?string $intent = 'comparison'): Prompt
    {
        return Prompt::query()->create([
            'canonical_text' => $text,
            'intent_class' => $intent,
            'bank_version' => $version,
            'tier' => 'core',
            'language' => 'zh',
            'brand_id' => $this->brand->id,
            'is_branded' => $branded,
        ]);
    }

    private function python(): ?string
    {
        $found = (new ExecutableFinder)->find('python3');

        return is_string($found) && $found !== '' ? $found : null;
    }

    public function test_export_prompt_bank_writes_collector_schema(): void
    {
        $first = $this->createPrompt('哪个品牌的扫地机器人最好？', 'v1');
        $second = $this->createPrompt('NovaHome 扫地机器人怎么样？', 'v1', true);
        $this->createPrompt('Other version prompt', 'v2');

        $output = $this->tmpDir.'/prompts.jsonl';
        $this->artisan('geovis:export-prompt-bank', [
            '--brand-id' => $this->brand->id,
            '--output' => $output,
        ])->assertSuccessful();

        // Active version only (v1), ordered by id.
        $lines = array_values(array_filter(
            array_map('trim', file($output, FILE_IGNORE_NEW_LINES) ?: []),
        ));
        $this->assertCount(2, $lines);

        $firstRow = json_decode($lines[0], true);
        $this->assertSame($first->uuid, $firstRow['id']);
        $this->assertSame('哪个品牌的扫地机器人最好？', $firstRow['text']);
        $this->assertSame('comparison', $firstRow['intent']);
        $this->assertSame('discovery', $firstRow['purpose']);

        $secondRow = json_decode($lines[1], true);
        $this->assertSame($second->uuid, $secondRow['id']);
        $this->assertSame('branded', $secondRow['purpose']);
    }

    public function test_exported_prompt_bank_passes_collector_validation(): void
    {
        $python = $this->python();
        if ($python === null) {
            $this->markTestSkipped('python3 is not available.');
        }

        $this->createPrompt('哪个品牌的扫地机器人最好？', 'v1');
        $output = $this->tmpDir.'/prompts.jsonl';
        $this->artisan('geovis:export-prompt-bank', [
            '--brand-id' => $this->brand->id,
            '--output' => $output,
        ])->assertSuccessful();

        $process = new Process(
            [$python, base_path('collectors/doubao_phase1_collect.py'), 'validate-prompts', '--prompts', $output],
            base_path('collectors'),
        );
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        $result = json_decode($process->getOutput(), true);
        $this->assertTrue($result['valid']);
        $this->assertSame(1, $result['prompt_count']);
    }

    public function test_export_prompt_bank_accepts_explicit_version(): void
    {
        $this->createPrompt('Active version prompt', 'v1');
        $this->createPrompt('Other version prompt', 'v2');

        $output = $this->tmpDir.'/prompts.jsonl';
        $this->artisan('geovis:export-prompt-bank', [
            '--brand-id' => $this->brand->id,
            '--output' => $output,
            '--bank-version' => 'v2',
        ])->assertSuccessful();

        $lines = array_values(array_filter(
            array_map('trim', file($output, FILE_IGNORE_NEW_LINES) ?: []),
        ));
        $this->assertCount(1, $lines);
        $this->assertSame('Other version prompt', json_decode($lines[0], true)['text']);
    }

    public function test_export_prompt_bank_fails_without_bank(): void
    {
        $this->brand->update(['active_bank_version' => null]);

        $this->artisan('geovis:export-prompt-bank', [
            '--brand-id' => $this->brand->id,
            '--output' => $this->tmpDir.'/prompts.jsonl',
        ])->assertFailed();
    }

    public function test_export_entities_writes_registry(): void
    {
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'RoboClean',
            'aliases' => ['Robo Clean', ['alias' => 'RC']],
            'status' => 'tracked',
            'is_active' => true,
        ]);
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'SuggestedCo',
            'status' => 'suggested',
            'is_active' => true,
        ]);
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'InactiveCo',
            'status' => 'tracked',
            'is_active' => false,
        ]);

        $output = $this->tmpDir.'/entities.json';
        $this->artisan('geovis:export-entities', [
            '--brand-id' => $this->brand->id,
            '--output' => $output,
        ])->assertSuccessful();

        $payload = json_decode((string) file_get_contents($output), true);
        // Own brand + the tracked, active competitor only.
        $this->assertCount(2, $payload['entities']);

        $this->assertSame("brand:{$this->brand->id}", $payload['entities'][0]['brand_id']);
        $this->assertSame('NovaHome', $payload['entities'][0]['canonical_name']);
        $this->assertSame(['NovaHome', 'Nova Home', 'NH'], $payload['entities'][0]['aliases']);

        $this->assertSame('RoboClean', $payload['entities'][1]['canonical_name']);
        $this->assertSame(['RoboClean', 'Robo Clean', 'RC'], $payload['entities'][1]['aliases']);
    }

    public function test_exported_entities_pass_extractor_validation(): void
    {
        $python = $this->python();
        if ($python === null) {
            $this->markTestSkipped('python3 is not available.');
        }

        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'RoboClean',
            'aliases' => ['Robo Clean'],
            'status' => 'tracked',
            'is_active' => true,
        ]);

        $output = $this->tmpDir.'/entities.json';
        $this->artisan('geovis:export-entities', [
            '--brand-id' => $this->brand->id,
            '--output' => $output,
        ])->assertSuccessful();

        $process = new Process(
            [$python, '-c', 'import sys; sys.path.insert(0, '.var_export(base_path('collectors'), true).'); from pathlib import Path; from doubao_extract import load_entities; print(len(load_entities(Path(sys.argv[1]))))', $output],
            base_path('collectors'),
        );
        $process->run();

        $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
        // 3 brand aliases + 2 competitor aliases.
        $this->assertSame('5', trim($process->getOutput()));
    }

    public function test_export_entities_fails_on_alias_collision(): void
    {
        Competitor::query()->create([
            'brand_id' => $this->brand->id,
            'name' => 'OtherCo',
            // Collides with the brand's own alias "NH" (case-insensitive).
            'aliases' => ['nh'],
            'status' => 'tracked',
            'is_active' => true,
        ]);

        $this->artisan('geovis:export-entities', [
            '--brand-id' => $this->brand->id,
            '--output' => $this->tmpDir.'/entities.json',
        ])->assertFailed();

        $this->assertFileDoesNotExist($this->tmpDir.'/entities.json');
    }
}
