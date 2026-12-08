<?php

namespace Tests\Feature\GeoVis\Analysis;

use App\Models\Citation;
use App\Models\Mention;
use App\Models\ProbeRun;
use App\Models\Prompt;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Port of code/tests/test_store.py (8 tests), adapted to Eloquent: prompts
 * are Prompt rows, probe runs are ProbeRun rows (the
 * answer is folded into `answer_text`, per the gap analysis), citations are
 * Citation rows, mentions are Mention rows.
 */
class AnalysisStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_prompt_insert_and_get(): void
    {
        Prompt::query()->create([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'canonical_text' => 'What is the best air purifier?',
            'intent_class' => 'comparison',
            'entities' => ['Lumina Air'],
            'bank_version' => 'demo-1',
            'tier' => 'core',
            'language' => 'en',
        ]);

        $prompts = Prompt::query()->get();

        $this->assertCount(1, $prompts);
        $this->assertSame('What is the best air purifier?', $prompts[0]->canonical_text);
        $this->assertSame('demo-1', $prompts[0]->bank_version);
        $this->assertSame(['Lumina Air'], $prompts[0]->entities);
    }

    public function test_prompt_insert_is_replace_idempotent(): void
    {
        $attributes = [
            'canonical_text' => 'What is the best air purifier?',
            'intent_class' => 'comparison',
            'bank_version' => 'demo-1',
        ];

        Prompt::query()->updateOrCreate(['uuid' => '11111111-1111-4111-8111-111111111111'], $attributes);
        Prompt::query()->updateOrCreate(['uuid' => '11111111-1111-4111-8111-111111111111'], $attributes);

        $this->assertCount(1, Prompt::query()->get());
    }

    public function test_run_insert_and_filters(): void
    {
        $prompt1 = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $prompt2 = $this->createPrompt('22222222-2222-4222-8222-222222222222');

        $this->createRun($prompt1, 'gpt');
        $this->createRun($prompt1, 'doubao');
        $this->createRun($prompt2, 'gpt');

        $this->assertCount(3, ProbeRun::query()->get());
        $this->assertCount(2, ProbeRun::query()->where('assistant', 'gpt')->get());
        $this->assertCount(2, ProbeRun::query()->where('prompt_id', $prompt1->id)->get());
        $this->assertCount(1, ProbeRun::query()->where('assistant', 'doubao')->where('prompt_id', $prompt1->id)->get());
        $this->assertSame(
            ['doubao', 'gpt'],
            ProbeRun::query()->distinct()->orderBy('assistant')->pluck('assistant')->all(),
        );
    }

    public function test_duplicate_run_uuid_rejected_and_original_kept(): void
    {
        $prompt = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $this->createRun($prompt, 'gpt', ['uuid' => '33333333-3333-4333-8333-333333333333', 'status' => ProbeRun::STATUS_COMPLETED]);

        // The duplicate insert runs in a nested transaction (savepoint):
        // on Postgres a unique violation aborts the whole transaction,
        // and RefreshDatabase wraps the test in one — without the
        // savepoint the assertions below would fail with "current
        // transaction is aborted". SQLite tolerates the bare insert.
        try {
            DB::transaction(function () use ($prompt): void {
                $this->createRun($prompt, 'gpt', ['uuid' => '33333333-3333-4333-8333-333333333333', 'status' => ProbeRun::STATUS_FAILED]);
            });
            $this->fail('Creating a run with a duplicate uuid should fail.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }

        $runs = ProbeRun::query()->get();
        $this->assertCount(1, $runs);
        $this->assertSame(ProbeRun::STATUS_COMPLETED, $runs[0]->status);
        $this->assertNull($runs[0]->error_message);
    }

    public function test_answer_round_trip_and_answers_for_prompt(): void
    {
        $prompt = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $gptRun = $this->createRun($prompt, 'gpt', ['answer_text' => 'Lumina Air is a strong option.']);
        $this->createRun($prompt, 'doubao', ['answer_text' => 'Lumina Air is a strong option.']);

        // The answer is folded into the run (gap analysis §4): no separate
        // answers table in v0.1.
        $got = ProbeRun::query()->find($gptRun->id);
        $this->assertNotNull($got);
        $this->assertSame('Lumina Air is a strong option.', $got->answer_text);
        $this->assertNull(ProbeRun::query()->find(999999));

        $this->assertCount(2, $prompt->probeRuns()->get());
        $this->assertCount(1, $prompt->probeRuns()->where('assistant', 'gpt')->get());
        $this->assertSame($gptRun->id, $prompt->probeRuns()->where('assistant', 'gpt')->first()->id);
    }

    public function test_citations_nullable_fields_and_ordering(): void
    {
        $prompt = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $run = $this->createRun($prompt, 'gpt');

        // Doubao-style panel row: required fields only, everything else NULL.
        Citation::query()->create([
            'probe_run_id' => $run->id,
            'position' => 1,
            'title' => 'Toutiao piece',
        ]);
        Citation::query()->create([
            'probe_run_id' => $run->id,
            'position' => 0,
            'title' => 'Lumina Air official',
            'url' => 'https://luminaair.example.com/',
            'domain' => 'luminaair.example.com',
            'media_type' => 'article',
            'snippet' => 'Lumina Air purifies...',
            'source_class' => 'owned',
            'source_platform' => 'web',
            'confidence' => 0.9,
        ]);

        $got = $run->citations()->orderBy('position')->get();

        $this->assertCount(2, $got);
        $this->assertSame('Lumina Air official', $got[0]->title); // ordered by position
        $this->assertSame('Toutiao piece', $got[1]->title);
        $this->assertNull($got[1]->url);
        $this->assertNull($got[1]->domain);
        $this->assertNull($got[1]->media_type);
        $this->assertNull($got[1]->snippet);
        $this->assertNull($got[1]->confidence);
        $this->assertSame('owned', $got[0]->source_class);
    }

    public function test_citation_platform_id_without_url(): void
    {
        $prompt = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $run = $this->createRun($prompt, 'doubao');

        Citation::query()->create([
            'probe_run_id' => $run->id,
            'position' => 0,
            'title' => 'Douyin video',
            'platform_id' => 'douyin:12345',
            'media_type' => 'video',
            'source_platform' => 'douyin',
        ]);

        $got = $run->citations()->orderBy('position')->get();

        $this->assertCount(1, $got);
        $this->assertSame('douyin:12345', $got[0]->platform_id);
        $this->assertNull($got[0]->url);
    }

    public function test_mentions_round_trip(): void
    {
        $prompt = $this->createPrompt('11111111-1111-4111-8111-111111111111');
        $run = $this->createRun($prompt, 'gpt');

        Mention::query()->create([
            'probe_run_id' => $run->id,
            'entity' => 'Lumina Air',
            'entity_type' => 'brand',
            'position' => 0,
            'linked' => true,
            'sentiment' => 'positive',
            'claim_text' => 'Lumina Air is a strong option.',
        ]);

        $got = $run->mentions()->get();

        $this->assertCount(1, $got);
        $this->assertSame('Lumina Air', $got[0]->entity);
        $this->assertSame('positive', $got[0]->sentiment);
        $this->assertTrue($got[0]->linked);
        $this->assertSame('Lumina Air is a strong option.', $got[0]->claim_text);
    }

    private function createPrompt(string $uuid): Prompt
    {
        return Prompt::query()->create([
            'uuid' => $uuid,
            'canonical_text' => 'What is the best air purifier?',
            'intent_class' => 'comparison',
            'entities' => ['Lumina Air'],
            'bank_version' => 'demo-1',
            'tier' => 'core',
            'language' => 'en',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createRun(Prompt $prompt, string $assistant, array $overrides = []): ProbeRun
    {
        return ProbeRun::query()->create(array_merge([
            'keyword' => 'air purifier',
            'provider_type' => ProbeRun::PROVIDER_GPT_RESPONSES,
            'prompt_id' => $prompt->id,
            'assistant' => $assistant,
            'status' => ProbeRun::STATUS_COMPLETED,
        ], $overrides));
    }
}
