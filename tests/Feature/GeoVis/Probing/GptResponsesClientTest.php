<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Models\ProbeRun;
use App\Services\GeoVis\Probing\EndpointPolicy;
use App\Services\GeoVis\Probing\GptResponsesClient;
use App\Services\GeoVis\Probing\HttpClientFactory;
use App\Services\GeoVis\Probing\ResultNormalizer;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Port of `code/tests/test_gpt_adapter.py` (6 tests), plus live-path tests
 * against `Http::fake` — no live API calls anywhere.
 *
 * Mapping notes:
 * - The Python adapter returns mentions inline; in Laravel mention
 *   extraction is the job's `MentionExtractor` step, so the client tests
 *   assert answer + sources only (see `ProbeRepeatJobTest` for the
 *   mention half of `test_fixture_mentions_from_entities`).
 * - `probe_batch` has no Laravel equivalent on the client: repeats are the
 *   job/command's job (see `ProbeCommandTest`).
 * - Fixture mode is configured via `config('geovis.providers.gpt.*')`
 *   (env-backed) plus an explicit per-instance override, mirroring the
 *   Python adapter's `fixture_mode` constructor argument.
 */
class GptResponsesClientTest extends TestCase
{
    private const PROMPT = '哪个品牌的扫地机器人最好？';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geovis.providers.gpt.api_key' => '',
            'geovis.providers.gpt.fixture' => false,
            'geovis.providers.gpt.model' => 'gpt-5',
            'geovis.providers.gpt.base_url' => 'https://api.openai.com/v1',
        ]);
    }

    private function client(?bool $fixtureMode = null): GptResponsesClient
    {
        return new GptResponsesClient(
            app(HttpClientFactory::class),
            app(ResultNormalizer::class),
            app(EndpointPolicy::class),
            $fixtureMode,
        );
    }

    public function test_fixture_mode_without_key_returns_well_formed_result(): void
    {
        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertSame(ProbeRun::PROVIDER_GPT_RESPONSES, $result->providerType);
        $this->assertSame('gpt', $result->providerKey);
        $this->assertSame('gpt-5', $result->modelId);
        $this->assertNotSame('', $result->answerText);
        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertCount(2, $result->sources);
        foreach ($result->sources as $source) {
            $this->assertNotSame('', (string) $source->title);
            $this->assertStringStartsWith('https://example.com/demo/', (string) $source->url);
            $this->assertSame('example.com', $source->domain);
        }
    }

    public function test_fixture_mode_is_deterministic(): void
    {
        $first = $this->client()->answerWithWebSearch(self::PROMPT);
        $second = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertSame($first->answerText, $second->answerText);
        $this->assertSame(
            array_map(fn ($source) => $source->url, $first->sources),
            array_map(fn ($source) => $source->url, $second->sources),
        );
    }

    public function test_fixture_mode_explicit_even_with_key(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);

        $result = $this->client(fixtureMode: true)->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertNotSame('', $result->answerText);
    }

    public function test_fixture_mode_config_flag_forces_fixture_with_key(): void
    {
        config([
            'geovis.providers.gpt.api_key' => 'sk-fake',
            'geovis.providers.gpt.fixture' => true,
        ]);

        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
    }

    public function test_live_mode_without_key_raises_clear_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENAI_API_KEY');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_fixture_mode_makes_no_network_call(): void
    {
        Http::preventStrayRequests();

        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
        Http::assertNothingSent();
    }

    public function test_live_mode_sends_responses_request_with_web_search_tool(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'id' => 'resp_123',
            'model' => 'gpt-5',
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        ['type' => 'output_text', 'text' => 'Live answer.', 'annotations' => []],
                    ],
                ],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $data['model'] === 'gpt-5'
                && $data['input'] === self::PROMPT
                && $data['tools'] === [['type' => 'web_search']];
        });
        $this->assertSame('Live answer.', $result->answerText);
        $this->assertFalse($result->rawResponse['fixture'] ?? false);
        $this->assertSame('resp_123', $result->metadata['response_id']);
    }

    public function test_live_mode_parses_url_citation_annotations_only(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'id' => 'resp_456',
            'model' => 'gpt-5',
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_1',
                    'status' => 'completed',
                    'action' => ['type' => 'search', 'query' => self::PROMPT],
                ],
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'Cited answer.',
                            'annotations' => [
                                ['type' => 'url_citation', 'url' => 'https://www.example.com/a', 'title' => 'Source A'],
                                ['type' => 'file_citation', 'file_id' => 'file_1', 'filename' => 'doc.pdf'],
                                ['type' => 'url_citation', 'url' => 'https://example.com/b', 'title' => 'Source B'],
                            ],
                        ],
                    ],
                ],
            ],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        $this->assertSame('Cited answer.', $result->answerText);
        $this->assertCount(2, $result->sources);
        $this->assertSame('https://www.example.com/a', $result->sources[0]->url);
        $this->assertSame('example.com', $result->sources[0]->domain);
        $this->assertSame(1, $result->sources[0]->rank);
        $this->assertSame('https://example.com/b', $result->sources[1]->url);
        $this->assertSame('ws_1', $result->metadata['web_search_calls'][0]['id']);
    }

    public function test_live_mode_non_2xx_throws(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response(
            ['error' => ['message' => 'boom']], 500,
        )]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 500');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_live_mode_rejects_non_allowlisted_base_url(): void
    {
        config([
            'geovis.providers.gpt.api_key' => 'sk-fake',
            'geovis.providers.gpt.base_url' => 'https://evil.example.com/v1',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('允许列表');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_empty_prompt_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('提示词为空');

        $this->client()->answerWithWebSearch('  ');
    }

    // -- complete() (P6: the plain-completion call for extraction) ------

    public function test_complete_sends_plain_completion_without_tools(): void
    {
        config(['geovis.providers.gpt.api_key' => 'sk-fake']);
        Http::fake(['https://api.openai.com/v1/responses' => Http::response([
            'id' => 'resp_123',
            'model' => 'gpt-5',
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        ['type' => 'output_text', 'text' => '[{"name": "Acme"}]', 'annotations' => []],
                    ],
                ],
            ],
            'usage' => [],
        ], 200)]);

        $result = $this->client()->complete('List the brands in this answer.');

        $this->assertSame('[{"name": "Acme"}]', $result->answerText);
        $this->assertSame('gpt-5', $result->modelId);
        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $data['model'] === 'gpt-5'
                && $data['input'] === 'List the brands in this answer.'
                && ! isset($data['tools']);
        });
    }

    public function test_complete_without_key_fails_even_when_fixture_is_configured(): void
    {
        // complete() is live-only by design: fixture config never turns
        // a completion into demo text.
        config([
            'geovis.providers.gpt.api_key' => '',
            'geovis.providers.gpt.fixture' => true,
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENAI_API_KEY is not set');

        $this->client()->complete('List the brands in this answer.');
    }
}
