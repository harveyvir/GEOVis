<?php

namespace Tests\Feature\GeoVis\Probing;

use App\Models\ProbeRun;
use App\Services\GeoVis\Probing\DoubaoArkClient;
use App\Services\GeoVis\Probing\EndpointPolicy;
use App\Services\GeoVis\Probing\HttpClientFactory;
use App\Services\GeoVis\Probing\ResultNormalizer;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * Doubao Ark client tests, mirroring `GptResponsesClientTest` — plus the
 * Ark-specific rules: fixture mode works with NO model configured (the
 * `doubao-ark-fixture` placeholder id), while live mode without a model
 * fails naming `GEOVIS_DOUBAO_MODEL`; the `web_search` tool carries
 * `max_keyword` clamped 1–10; the Ark normalizer keeps every annotation
 * type, not just `url_citation`.
 *
 * No live API calls anywhere (`Http::fake` / fixture mode only).
 */
class DoubaoArkClientTest extends TestCase
{
    private const PROMPT = '哪个品牌的扫地机器人最好？';

    private const MODEL = 'ep-test-doubao-model';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'geovis.providers.doubao.api_key' => '',
            'geovis.providers.doubao.fixture' => false,
            'geovis.providers.doubao.model' => '',
            'geovis.providers.doubao.base_url' => 'https://ark.cn-beijing.volces.com/api/v3',
        ]);
    }

    private function client(?bool $fixtureMode = null): DoubaoArkClient
    {
        return new DoubaoArkClient(
            app(HttpClientFactory::class),
            app(ResultNormalizer::class),
            app(EndpointPolicy::class),
            $fixtureMode,
        );
    }

    public function test_fixture_mode_without_key_or_model_returns_well_formed_result(): void
    {
        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertSame(ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES, $result->providerType);
        $this->assertSame('doubao_ark', $result->providerKey);
        $this->assertSame(DoubaoArkClient::FIXTURE_MODEL, $result->modelId);
        $this->assertNotSame('', $result->answerText);
        $this->assertStringContainsString('Doubao', $result->answerText);
        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertCount(2, $result->sources);
        foreach ($result->sources as $source) {
            $this->assertNotSame('', (string) $source->title);
            $this->assertStringStartsWith('https://example.com/demo/doubao-source-', (string) $source->url);
            $this->assertSame('example.com', $source->domain);
        }
    }

    public function test_fixture_mode_uses_configured_model_when_present(): void
    {
        config(['geovis.providers.doubao.model' => self::MODEL]);

        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertSame(self::MODEL, $result->modelId);
        $this->assertTrue($result->rawResponse['fixture']);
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
        config(['geovis.providers.doubao.api_key' => 'ark-fake-key']);

        $result = $this->client(fixtureMode: true)->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
        $this->assertNotSame('', $result->answerText);
    }

    public function test_fixture_mode_config_flag_forces_fixture_with_key(): void
    {
        config([
            'geovis.providers.doubao.api_key' => 'ark-fake-key',
            'geovis.providers.doubao.model' => self::MODEL,
            'geovis.providers.doubao.fixture' => true,
        ]);

        $result = $this->client()->answerWithWebSearch(self::PROMPT);

        $this->assertTrue($result->rawResponse['fixture']);
    }

    public function test_live_mode_without_key_raises_clear_error(): void
    {
        config(['geovis.providers.doubao.model' => self::MODEL]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DOUBAO_ARK_API_KEY');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_live_mode_without_model_raises_clear_error(): void
    {
        config(['geovis.providers.doubao.api_key' => 'ark-fake-key']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GEOVIS_DOUBAO_MODEL');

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
        config([
            'geovis.providers.doubao.api_key' => 'ark-fake-key',
            'geovis.providers.doubao.model' => self::MODEL,
        ]);
        Http::fake(['https://ark.cn-beijing.volces.com/api/v3/responses' => Http::response([
            'id' => 'resp_ark_1',
            'model' => self::MODEL,
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        ['type' => 'output_text', 'text' => 'Live Ark answer.', 'annotations' => []],
                    ],
                ],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://ark.cn-beijing.volces.com/api/v3/responses'
                && $data['model'] === self::MODEL
                && ($data['stream'] ?? null) === false
                && $data['tools'] === [['type' => 'web_search', 'max_keyword' => 2]]
                && $data['input'] === [
                    [
                        'role' => 'user',
                        'content' => [
                            ['type' => 'input_text', 'text' => self::PROMPT],
                        ],
                    ],
                ];
        });
        $this->assertSame('Live Ark answer.', $result->answerText);
        $this->assertFalse($result->rawResponse['fixture'] ?? false);
        $this->assertSame('resp_ark_1', $result->metadata['response_id']);
    }

    public function test_live_mode_keeps_all_annotation_types_as_sources(): void
    {
        config([
            'geovis.providers.doubao.api_key' => 'ark-fake-key',
            'geovis.providers.doubao.model' => self::MODEL,
        ]);
        Http::fake(['https://ark.cn-beijing.volces.com/api/v3/responses' => Http::response([
            'id' => 'resp_ark_2',
            'model' => self::MODEL,
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_ark_1',
                    'status' => 'completed',
                    'action' => ['type' => 'search', 'query' => self::PROMPT],
                ],
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'Cited Ark answer.',
                            'annotations' => [
                                ['type' => 'url_citation', 'url' => 'https://www.example.com/a', 'title' => 'Source A'],
                                ['type' => 'web_citation', 'url' => 'https://example.com/c', 'title' => 'Source C'],
                            ],
                        ],
                    ],
                ],
            ],
        ], 200)]);

        $result = $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);

        $this->assertSame('Cited Ark answer.', $result->answerText);
        // Unlike GPT/DeepSeek, the Ark path keeps every annotation type.
        $this->assertCount(2, $result->sources);
        $this->assertSame('https://www.example.com/a', $result->sources[0]->url);
        $this->assertSame('https://example.com/c', $result->sources[1]->url);
        $this->assertSame('ws_ark_1', $result->metadata['web_search_calls'][0]['id']);
    }

    public function test_request_payload_clamps_max_keyword_to_one_through_ten(): void
    {
        $low = $this->client()->requestPayload(self::PROMPT, ['model' => self::MODEL, 'max_keyword' => 0]);
        $high = $this->client()->requestPayload(self::PROMPT, ['model' => self::MODEL, 'max_keyword' => 99]);
        $mid = $this->client()->requestPayload(self::PROMPT, ['model' => self::MODEL, 'max_keyword' => 5]);

        $this->assertSame(1, $low['tools'][0]['max_keyword']);
        $this->assertSame(10, $high['tools'][0]['max_keyword']);
        $this->assertSame(5, $mid['tools'][0]['max_keyword']);
        $this->assertSame('web_search', $mid['tools'][0]['type']);
    }

    public function test_request_payload_passes_through_sampling_options(): void
    {
        $payload = $this->client()->requestPayload(self::PROMPT, [
            'model' => self::MODEL,
            'temperature' => 0.3,
            'top_p' => 0.9,
            'max_output_tokens' => 512,
        ]);

        $this->assertSame(0.3, $payload['temperature']);
        $this->assertSame(0.9, $payload['top_p']);
        $this->assertSame(512, $payload['max_output_tokens']);
    }

    public function test_request_payload_without_model_raises_clear_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GEOVIS_DOUBAO_MODEL');

        $this->client()->requestPayload(self::PROMPT);
    }

    public function test_live_mode_non_2xx_throws(): void
    {
        config([
            'geovis.providers.doubao.api_key' => 'ark-fake-key',
            'geovis.providers.doubao.model' => self::MODEL,
        ]);
        Http::fake(['https://ark.cn-beijing.volces.com/api/v3/responses' => Http::response(
            ['error' => ['message' => 'boom']], 500,
        )]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 500');

        $this->client(fixtureMode: false)->answerWithWebSearch(self::PROMPT);
    }

    public function test_live_mode_rejects_non_allowlisted_base_url(): void
    {
        config([
            'geovis.providers.doubao.api_key' => 'ark-fake-key',
            'geovis.providers.doubao.model' => self::MODEL,
            'geovis.providers.doubao.base_url' => 'https://evil.example.com/api/v3',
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
