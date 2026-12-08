<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Models\ProbeRun;
use App\Services\GeoVis\Probing\DeepSeekResponsesClient;
use App\Services\GeoVis\Probing\EndpointPolicy;
use App\Services\GeoVis\Probing\HttpClientFactory;
use App\Services\GeoVis\Probing\ResultNormalizer;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * DeepSeek Responses client tests, mirroring `GptResponsesClientTest`.
 * There is no Python DeepSeek adapter to port: the fixture shape mirrors
 * the GPT fixture (deterministic demo answers + `example.com` citations),
 * and the live payload follows the official DeepSeek Responses API format
 * (api-docs.deepseek.com/guides/web_tools): `url_citation` annotations on
 * `output_text`, `web_search_call` items with `action.sources`.
 *
 * No live API calls anywhere (`Http::fake` / fixture mode only).
 */
class DeepSeekResponsesClientTest extends TestCase
{
    private const PROMPT = '哪个品牌的扫地机器人最好？';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geovis.providers.deepseek.api_key' => '',
            'geovis.providers.deepseek.fixture' => false,
            'geovis.providers.deepseek.model' => 'deepseek-flash',
            'geovis.providers.deepseek.base_url' => 'https://api.deepseek.com',
        ]);
    }

    private function client(?bool $fixtureMode = null): DeepSeekResponsesClient
    {
        return new DeepSeekResponsesClient(
            app(HttpClientFactory::class),
            app(ResultNormalizer::class),
            app(EndpointPolicy::class),
            $fixtureMode,
        );
    }

    public function test_fixture_mode_without_key_returns_well_formed_result(): void
    {
        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertSame(ProbeRun::PROVIDER_DEEPSEEK_RESPONSES, $result->providerType);
        $this->assertSame('deepseek', $result->providerKey);
        $this->assertSame('deepseek-flash', $result->modelId);
        $this->assertNotSame('', $result->answerText);
        $this->assertStringContainsString('DeepSeek', $result->answerText);
        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertCount(2, $result->sources);
        foreach ($result->sources as $source) {
            $this->assertNotSame('', (string) $source->title);
            $this->assertStringStartsWith('https://example.com/demo/deepseek-source-', (string) $source->url);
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
        config(['geovis.providers.deepseek.api_key' => 'sk-fake']);

        $result = $this->client(fixtureMode: true)->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertNotSame('', $result->answerText);
    }

    public function test_live_mode_without_key_raises_clear_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DEEPSEEK_API_KEY');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_fixture_mode_makes_no_network_call(): void
    {
        Http::preventStrayRequests();

        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
        Http::assertNothingSent();
    }

    public function test_live_mode_sends_responses_request_with_deepseek_web_search_tool(): void
    {
        config(['geovis.providers.deepseek.api_key' => 'sk-fake']);
        Http::fake(['https://api.deepseek.com/responses' => Http::response([
            'id' => 'resp_ds_1',
            'model' => 'deepseek-flash',
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        ['type' => 'output_text', 'text' => 'Live DeepSeek answer.', 'annotations' => []],
                    ],
                ],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://api.deepseek.com/responses'
                && $data['model'] === 'deepseek-flash'
                && $data['input'] === self::PROMPT
                && $data['tools'] === [['type' => 'deepseek_web_search']]
                && ($data['stream'] ?? null) === false;
        });
        $this->assertSame('Live DeepSeek answer.', $result->answerText);
        $this->assertFalse($result->rawResponse['fixture'] ?? false);
    }

    public function test_live_mode_parses_url_citations_and_search_call_sources(): void
    {
        config(['geovis.providers.deepseek.api_key' => 'sk-fake']);
        Http::fake(['https://api.deepseek.com/responses' => Http::response([
            'id' => 'resp_ds_2',
            'model' => 'deepseek-flash',
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'srvtoolu_s_00_abc',
                    'status' => 'completed',
                    'kind' => 'search',
                    'action' => [
                        'type' => 'search',
                        'queries' => [self::PROMPT],
                        'sources' => [
                            [
                                'type' => 'url',
                                'url' => 'https://example.com/news',
                                'title' => 'Example News',
                                'snippet' => 'Snippet text.',
                                'site_name' => 'Example News',
                                'published_at' => '2026-01-02T03:04:05+00:00',
                            ],
                        ],
                    ],
                ],
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'Cited DeepSeek answer.',
                            'annotations' => [
                                ['type' => 'url_citation', 'url' => 'https://example.com/news', 'title' => 'Example News', 'start_index' => 0, 'end_index' => 5],
                                ['type' => 'url_citation', 'url' => 'https://example.com/other', 'title' => '', 'start_index' => 6, 'end_index' => 10],
                            ],
                        ],
                    ],
                ],
            ],
            'usage' => ['server_tool_use' => ['tool_search' => 1, 'tool_fetch' => 0, 'tool_image_search' => 0]],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        $this->assertSame('Cited DeepSeek answer.', $result->answerText);
        // Citations come from url_citation annotations only; the search-call
        // sources are audit metadata, not citation rows.
        $this->assertCount(2, $result->sources);
        $this->assertSame('https://example.com/news', $result->sources[0]->url);
        $this->assertSame('Example News', $result->sources[0]->title);
        $this->assertSame('https://example.com/other', $result->sources[1]->url);
        // Empty annotation title falls back to the domain.
        $this->assertSame('example.com', $result->sources[1]->title);
        $this->assertSame('search', $result->metadata['web_search_calls'][0]['kind']);
        $this->assertSame(
            'https://example.com/news',
            $result->metadata['web_search_calls'][0]['action']['sources'][0]['url'],
        );
        $this->assertSame(1, $result->usage['server_tool_use']['tool_search']);
    }

    public function test_live_mode_non_2xx_throws(): void
    {
        config(['geovis.providers.deepseek.api_key' => 'sk-fake']);
        Http::fake(['https://api.deepseek.com/responses' => Http::response(
            ['error' => ['message' => 'boom']], 429,
        )]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 429');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_live_mode_rejects_non_allowlisted_base_url(): void
    {
        config([
            'geovis.providers.deepseek.api_key' => 'sk-fake',
            'geovis.providers.deepseek.base_url' => 'https://evil.example.com',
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
}
