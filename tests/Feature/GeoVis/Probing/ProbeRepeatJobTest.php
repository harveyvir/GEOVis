<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Jobs\ProbeRepeatJob;
use App\Models\Brand;
use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Services\GeoVis\Analysis\MentionExtractor;
use App\Services\GeoVis\Analysis\SourceTaxonomy;
use App\Services\GeoVis\Probing\DeepSeekResponsesClient;
use App\Services\GeoVis\Probing\DoubaoArkClient;
use App\Services\GeoVis\Probing\GptResponsesClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * `ProbeRepeatJob`: one repeat of one prompt via one provider.
 * All probes run in fixture mode (no key, no network) except the failed-
 * probe test, which fakes a 500 from the live endpoint.
 *
 * The brand is named "Fixture" deliberately: every fixture answer (GPT,
 * DeepSeek, and Doubao Ark) contains the word "fixture", so the job's
 * mention-extraction step deterministically produces one brand mention
 * per probe — the Laravel half of the Python
 * `test_fixture_mentions_from_entities` test.
 */
class ProbeRepeatJobTest extends TestCase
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

    private function createPrompt(): Prompt
    {
        $brand = Brand::query()->create(['name' => 'Fixture']);

        return Prompt::query()->create([
            'canonical_text' => '哪个品牌的扫地机器人最好？',
            'intent_class' => 'comparison',
            'bank_version' => 'test-1',
            'tier' => 'core',
            'language' => 'zh',
            'brand_id' => $brand->id,
        ]);
    }

    public function test_successful_gpt_probe_persists_run_sources_and_mentions(): void
    {
        $prompt = $this->createPrompt();

        (new ProbeRepeatJob(
            $prompt->id,
            ProbeRun::PROVIDER_GPT_RESPONSES,
            repeatIndex: 2,
            accountCohort: 'cohort-a',
        ))->handle(...$this->jobDependencies());

        $run = ProbeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('complete', $run->completion_state);
        $this->assertSame('gpt', $run->assistant);
        $this->assertSame(ProbeRun::PROVIDER_GPT_RESPONSES, $run->provider_type);
        $this->assertSame('gpt', $run->provider_key);
        $this->assertSame($prompt->id, (int) $run->prompt_id);
        $this->assertSame($prompt->id, (int) $run->prompt->id);
        $this->assertSame('cohort-a', $run->account_cohort);
        $this->assertSame('api', $run->device_profile);
        $this->assertSame(ProbeRepeatJob::PARSER_VERSION, $run->parser_version);
        $this->assertSame('zh_CN', $run->locale);
        $this->assertNotNull($run->answer_text);
        $this->assertNotSame('', trim((string) $run->answer_text));
        $this->assertSame(2, $run->analysis_json['repeat_index']);
        $this->assertTrue($run->raw_response_json['fixture']);
        $this->assertNull($run->error_message);

        $sources = Citation::query()->where('probe_run_id', $run->id)->orderBy('position')->get();
        $this->assertCount(2, $sources);
        $this->assertSame(0, (int) $sources[0]->position);
        $this->assertSame(1, (int) $sources[0]->rank);
        $this->assertSame(1, (int) $sources[1]->position);
        $this->assertSame(2, (int) $sources[1]->rank);
        $this->assertSame('other', $sources[0]->source_class);
        $this->assertSame('example.com', $sources[0]->source_platform);
        $this->assertSame(1.0, (float) $sources[0]->confidence);

        $mentions = Mention::query()->where('probe_run_id', $run->id)->get();
        $this->assertCount(1, $mentions);
        $this->assertSame('Fixture', $mentions[0]->entity);
        $this->assertSame('brand', $mentions[0]->entity_type);
        $this->assertSame('neutral', $mentions[0]->sentiment);
    }

    public function test_successful_deepseek_probe_sets_deepseek_assistant(): void
    {
        $prompt = $this->createPrompt();

        (new ProbeRepeatJob(
            $prompt->id,
            ProbeRun::PROVIDER_DEEPSEEK_RESPONSES,
        ))->handle(...$this->jobDependencies());

        $run = ProbeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('deepseek', $run->assistant);
        $this->assertSame(ProbeRun::PROVIDER_DEEPSEEK_RESPONSES, $run->provider_type);
        $this->assertSame('deepseek', $run->provider_key);
        $this->assertStringContainsString('DeepSeek', (string) $run->answer_text);
        $this->assertCount(2, $run->citations);
        $this->assertCount(1, $run->mentions);
    }

    public function test_successful_doubao_ark_probe_sets_doubao_assistant(): void
    {
        $prompt = $this->createPrompt();

        (new ProbeRepeatJob(
            $prompt->id,
            ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES,
        ))->handle(...$this->jobDependencies());

        $run = ProbeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertSame(ProbeRun::STATUS_COMPLETED, $run->status);
        $this->assertSame('doubao', $run->assistant);
        $this->assertSame(ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES, $run->provider_type);
        $this->assertSame('doubao_ark', $run->provider_key);
        // No model configured: the fixture placeholder id is recorded.
        $this->assertSame(DoubaoArkClient::FIXTURE_MODEL, $run->model_id);
        $this->assertStringContainsString('Doubao', (string) $run->answer_text);
        $this->assertTrue($run->raw_response_json['fixture']);
        $this->assertCount(2, $run->citations);
        $this->assertCount(1, $run->mentions);
    }

    public function test_failed_probe_persists_failed_run_with_error_and_no_fabricated_answer(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(
            ['error' => ['message' => 'upstream down']], 500,
        )]);
        $prompt = $this->createPrompt();

        // Must NOT throw: a failed probe is data, not a job failure.
        (new ProbeRepeatJob(
            $prompt->id,
            ProbeRun::PROVIDER_GPT_RESPONSES,
        ))->handle(...$this->jobDependencies());

        $run = ProbeRun::query()->first();
        $this->assertNotNull($run);
        $this->assertSame(ProbeRun::STATUS_FAILED, $run->status);
        $this->assertSame('error', $run->completion_state);
        $this->assertSame('gpt', $run->assistant);
        $this->assertStringContainsString('HTTP 500', (string) $run->error_message);
        $this->assertNull($run->answer_text);
        $this->assertNotNull($run->completed_at);
        $this->assertCount(0, Citation::query()->where('probe_run_id', $run->id)->get());
        $this->assertCount(0, Mention::query()->where('probe_run_id', $run->id)->get());
    }

    public function test_job_refuses_doubao_panel(): void
    {
        $prompt = $this->createPrompt();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Phase 7');

        try {
            (new ProbeRepeatJob($prompt->id, 'doubao_panel'))
                ->handle(...$this->jobDependencies());
        } finally {
            $this->assertSame(0, ProbeRun::query()->count());
        }
    }

    public function test_job_refuses_unsupported_provider(): void
    {
        $prompt = $this->createPrompt();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported provider');

        try {
            (new ProbeRepeatJob($prompt->id, 'search_custom'))
                ->handle(...$this->jobDependencies());
        } finally {
            $this->assertSame(0, ProbeRun::query()->count());
        }
    }

    public function test_job_with_missing_prompt_creates_no_run(): void
    {
        (new ProbeRepeatJob(999999, ProbeRun::PROVIDER_GPT_RESPONSES))
            ->handle(...$this->jobDependencies());

        $this->assertSame(0, ProbeRun::query()->count());
    }

    public function test_job_is_not_retried_on_probe_failure(): void
    {
        $job = new ProbeRepeatJob(1, ProbeRun::PROVIDER_GPT_RESPONSES);

        $this->assertSame(1, $job->tries);
    }

    /** @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed} */
    private function jobDependencies(): array
    {
        return [
            app(GptResponsesClient::class),
            app(DeepSeekResponsesClient::class),
            app(DoubaoArkClient::class),
            app(MentionExtractor::class),
            app(SourceTaxonomy::class),
        ];
    }
}
