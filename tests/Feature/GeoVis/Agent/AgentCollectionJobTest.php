<?php

namespace Tests\Feature\GeoVis\Agent;

use App\Jobs\AgentCollectionJob;
use App\Models\Brand;
use App\Models\ProbeRun;
use App\Services\GeoVis\AgentClient;
use App\Services\Import\CollectorExporter;
use App\Services\Import\DoubaoExtractionImporter;
use App\Services\Import\DouyinSnapshotImporter;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * `AgentCollectionJob`: export → agent collect/extract/enrich → import.
 *
 * The agent HTTP is faked (`Http::fake`); the export and import legs
 * run for real against the test database and a temp data dir. The
 * fixture extraction (tests/Fixtures/doubao-extraction) stands in for
 * the agent's output on the success path.
 */
class AgentCollectionJobTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    private string $tmp;

    private string $agentUrl;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->tmp = sys_get_temp_dir().'/geovis-agent-test-'.Str::random(8);
        File::makeDirectory($this->tmp, 0755, true);
        config()->set('collectors.data_dir', $this->tmp);
        config()->set('collectors.agent.token', 'test-token');

        $this->agentUrl = rtrim((string) config('collectors.agent.url'), '/');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);

        parent::tearDown();
    }

    public function test_success_imports_agent_extraction(): void
    {
        $jobId = (string) Str::uuid();
        $extraction = "{$this->tmp}/agent-runs/{$jobId}/extraction";
        File::copyDirectory(base_path('tests/Fixtures/doubao-extraction'), $extraction);

        Http::fake([
            $this->agentUrl.'/jobs' => Http::response([
                'job_id' => $jobId, 'status' => 'running', 'stage' => 'collect',
                'prompts_total' => 3, 'prompts_done' => 0,
            ], 202),
            $this->agentUrl.'/jobs/*' => Http::response([
                'job_id' => $jobId, 'status' => 'completed', 'stage' => 'done',
                'prompts_total' => 3, 'prompts_done' => 3, 'observations' => 2,
                'output_dir' => "agent-runs/{$jobId}/extraction", 'douyin_dir' => null,
            ], 200),
        ]);

        $this->runJob($jobId);

        // The fixture extraction imports 2 observations (1 completed,
        // 1 answer-timeout) for account-0; no placeholders are made.
        $webRuns = ProbeRun::query()
            ->where('channel', ProbeRun::CHANNEL_WEB)
            ->where('account_cohort', 'account-0')
            ->get();
        $this->assertCount(2, $webRuns);
        $this->assertSame(1, $webRuns->where('status', ProbeRun::STATUS_COMPLETED)->count());
        $this->assertSame(0, ProbeRun::query()->where('external_id', 'like', "agent:{$jobId}:%")->count());

        // The job asked the agent with data-dir-relative paths.
        Http::assertSent(function ($request) use ($jobId) {
            return $request->method() === 'POST'
                && $request->url() === $this->agentUrl.'/jobs'
                && $request['run_dir'] === "agent-runs/{$jobId}/runs/{$jobId}"
                && $request['prompts'] === "agent-runs/{$jobId}/prompts.jsonl"
                && $request['account_id'] === 'account-0'
                && $request['limit'] === 3;
        });

        // The export wrote the full bank (12 fixture prompts).
        $this->assertSame(12, count(file("{$this->tmp}/agent-runs/{$jobId}/prompts.jsonl")));
    }

    public function test_agent_failure_marks_limited_prompts_failed(): void
    {
        $jobId = (string) Str::uuid();
        $reason = 'Doubao is not authenticated in profile /tmp/p; log in with this same profile first';

        Http::fake([
            $this->agentUrl.'/jobs' => Http::response(['job_id' => $jobId, 'status' => 'running'], 202),
            $this->agentUrl.'/jobs/*' => Http::response([
                'job_id' => $jobId, 'status' => 'failed', 'error' => $reason,
            ], 200),
        ]);

        $this->runJob($jobId);

        // Only the 3 prompts the agent was asked to collect are marked
        // failed — the rest of the 12-prompt bank was never attempted.
        $placeholders = ProbeRun::query()
            ->where('external_id', 'like', "agent:{$jobId}:%")
            ->get();
        $this->assertCount(3, $placeholders);
        foreach ($placeholders as $run) {
            $this->assertSame(ProbeRun::STATUS_FAILED, $run->status);
            $this->assertSame('doubao', $run->assistant);
            $this->assertSame(ProbeRun::PROVIDER_DOUBAO_WEB, $run->provider_type);
            $this->assertSame(ProbeRun::CHANNEL_WEB, $run->channel);
            $this->assertSame('account-0', $run->account_cohort);
            $this->assertSame($reason, $run->error_message);
            $this->assertSame(AgentCollectionJob::PARSER_VERSION, $run->parser_version);
        }
    }

    public function test_agent_unreachable_marks_failed_with_plain_reason(): void
    {
        $jobId = (string) Str::uuid();

        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->runJob($jobId);

        $placeholders = ProbeRun::query()->where('external_id', 'like', "agent:{$jobId}:%")->get();
        $this->assertCount(3, $placeholders);
        $this->assertStringContainsString('not reachable', $placeholders->first()->error_message);
    }

    public function test_agent_conflict_marks_failed_with_agent_reason(): void
    {
        $jobId = (string) Str::uuid();

        Http::fake([
            $this->agentUrl.'/jobs' => Http::response(
                ['error' => 'Another collection is already running (job other).'], 409
            ),
        ]);

        $this->runJob($jobId);

        $placeholders = ProbeRun::query()->where('external_id', 'like', "agent:{$jobId}:%")->get();
        $this->assertCount(3, $placeholders);
        $this->assertStringContainsString('already running', $placeholders->first()->error_message);
    }

    public function test_timeout_cancels_agent_and_marks_failed(): void
    {
        $jobId = (string) Str::uuid();

        Http::fake([
            $this->agentUrl.'/jobs' => Http::response(['job_id' => $jobId, 'status' => 'running'], 202),
            $this->agentUrl.'/jobs/*' => Http::response(['job_id' => $jobId, 'status' => 'running'], 200),
        ]);

        $job = new AgentCollectionJob($this->brand->id, 'account-0', 3, $jobId, 0, 1);
        $job->handle(
            app(AgentClient::class),
            app(CollectorExporter::class),
            app(DoubaoExtractionImporter::class),
            app(DouyinSnapshotImporter::class),
        );

        Http::assertSent(function ($request) use ($jobId) {
            return $request->method() === 'POST'
                && $request->url() === $this->agentUrl."/jobs/{$jobId}/cancel";
        });

        $placeholders = ProbeRun::query()->where('external_id', 'like', "agent:{$jobId}:%")->get();
        $this->assertCount(3, $placeholders);
        $this->assertSame('agent timed out', $placeholders->first()->error_message);
    }

    public function test_poll_timeout_scales_with_prompt_count(): void
    {
        $job = new AgentCollectionJob($this->brand->id, 'account-0', 3, null, 10, null);
        $ref = new \ReflectionMethod($job, 'pollTimeoutSeconds');

        $this->assertSame(600 + 120 * 3, $ref->invoke($job, 3));
        $this->assertSame(3600, $ref->invoke($job, 100));
    }

    private function runJob(string $jobId): void
    {
        $job = new AgentCollectionJob($this->brand->id, 'account-0', 3, $jobId, 0);
        $job->handle(
            app(AgentClient::class),
            app(CollectorExporter::class),
            app(DoubaoExtractionImporter::class),
            app(DouyinSnapshotImporter::class),
        );
    }
}
