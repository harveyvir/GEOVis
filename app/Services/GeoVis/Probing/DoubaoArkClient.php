<?php

namespace App\Services\GeoVis\Probing;

use App\Models\ProbeRun;
use RuntimeException;

/**
 * Doubao provider client: Volcano Ark Responses API + `web_search` tool.
 *
 * Fresh GEOVis code following the `GptResponsesClient` pattern (raw
 * Laravel HTTP client, env-key config, fixture mode, live-without-key
 * fails loudly) — written from the Ark wire shape, not ported from
 * GEOFlow's Ark client. The endpoint is `{base}/responses` with a
 * `web_search` tool carrying `max_keyword` (clamped 1–10, default 2);
 * answers come back as `message` items whose `output_text` parts carry
 * annotations, parsed by the normalizer's Ark path (which keeps every
 * annotation type, unlike the GPT/DeepSeek `url_citation`-only filter).
 *
 * Configuration lives in `config/geovis.php` (`providers.doubao`); the
 * API key comes from the `DOUBAO_ARK_API_KEY` environment variable only,
 * is never committed and never logged. The configured base URL must pass
 * the `EndpointPolicy` allowlist (`volces.com`).
 *
 * The model id has NO default: it is deployment-specific (an Ark
 * inference-endpoint model id) and must be set via `GEOVIS_DOUBAO_MODEL`.
 * Live mode without a configured model FAILS with a clear error naming
 * the env var. Fixture mode needs no model at all — it reports the
 * placeholder model id `doubao-ark-fixture`, marked `fixture: true`,
 * never a measurement — so the fixture probe gate runs with zero config.
 *
 * Fixture mode (no key configured, or `GEOVIS_DOUBAO_FIXTURE=true`, or
 * an explicit per-instance / per-call override) returns deterministic demo
 * results derived from the prompt text — marked `fixture: true` in the raw
 * response, citations on `example.com` — without any network call.
 */
final class DoubaoArkClient
{
    public const PROVIDER_KEY = 'doubao_ark';

    public const CONFIG_KEY = 'doubao';

    public const KEY_ENV_VAR = 'DOUBAO_ARK_API_KEY';

    /**
     * Model id reported by fixture results when no model is configured.
     * A placeholder, never a measurement — fixture results are always
     * marked `fixture: true`.
     */
    public const FIXTURE_MODEL = 'doubao-ark-fixture';

    /**
     * Deterministic fixture content, written for GEOVis in the same
     * bilingual style as the GPT/DeepSeek fixtures. Deliberately
     * example.com so fixture citations can never be mistaken for real
     * measurements.
     *
     * @var list<string>
     */
    private const FIXTURE_ANSWERS = [
        '这是一个演示回答（fixture 模式，未调用真实 API）。Doubao 演示回答中提及了品牌，引用来自演示来源。Fixture mode demo answer from Doubao (Ark): the brand is mentioned and cited from demo sources only.',
        '演示回答（fixture 模式）。该回答模拟一次带 web_search 的 Doubao Ark 回答，包含两条演示引用。Fixture mode demo answer with two demo citations.',
        'Fixture mode demo answer from Doubao (no live API call). This simulated Ark answer mentions the brand and carries demo citations for end-to-end testing.',
    ];

    /** @var list<array{0: string, 1: string}> title, url */
    private const FIXTURE_CITATIONS = [
        ['Doubao demo source one — example.com', 'https://example.com/demo/doubao-source-1'],
        ['Doubao demo source two — example.com', 'https://example.com/demo/doubao-source-2'],
        ['Doubao demo source three — example.com', 'https://example.com/demo/doubao-source-3'],
    ];

    public function __construct(
        private readonly HttpClientFactory $httpClientFactory,
        private readonly ResultNormalizer $normalizer,
        private readonly EndpointPolicy $endpointPolicy,
        private readonly ?bool $fixtureMode = null,
    ) {}

    /**
     * Probe Doubao with one prompt via the Ark Responses API + web search.
     *
     * Options: `model` (override the configured model), `max_keyword`
     * (web_search keyword count, clamped 1–10, default 2), `temperature` /
     * `top_p` / `max_output_tokens` (passed through when present),
     * `fixture_mode` (explicit true/false wins over config and auto-detect).
     *
     * @param  array<string,mixed>  $options
     */
    public function answerWithWebSearch(string $prompt, array $options = []): ProbeResult
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new RuntimeException('豆包 Ark Responses 查询提示词为空');
        }

        // Fixture mode is resolved before the model check: fixture probes
        // must work with no model configured at all.
        if ($this->isFixtureMode($options)) {
            $model = trim((string) ($options['model'] ?? $this->config('model', '')));

            return $this->fixtureResult($prompt, $model !== '' ? $model : self::FIXTURE_MODEL);
        }

        $model = trim((string) ($options['model'] ?? $this->config('model', '')));
        if ($model === '') {
            throw new RuntimeException(
                'GEOVIS_DOUBAO_MODEL is not set; Doubao Ark live mode needs a model id. Set it in .env (GEOVIS_DOUBAO_MODEL) to an Ark inference-endpoint model id, or on the Accounts page (/dashboard/accounts), or use fixture mode (GEOVIS_DOUBAO_FIXTURE=true) for deterministic demo results (marked fixture=true, not real measurements).'
            );
        }

        $apiKey = $this->apiKey();
        $endpoint = $this->responsesEndpoint();
        $payload = $this->buildPayload($model, $prompt, $options);

        $startedAt = hrtime(true);
        $response = $this->httpClientFactory
            ->singleAttemptJsonRequest($apiKey, $this->timeoutSeconds())
            ->post($endpoint, $payload);
        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                '豆包 Ark Responses 请求失败：HTTP %d %s',
                $response->status(),
                trim($response->body())
            ));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('豆包 Ark Responses 返回了非 JSON 结构');
        }

        $responseModel = trim((string) ($json['model'] ?? ''));

        return $this->normalizer->normalizeArkResponses($json, [
            'endpoint' => $endpoint,
            'payload' => $payload,
        ], $responseModel !== '' ? $responseModel : $model, $latencyMs);
    }

    /**
     * Build the live request payload without sending it. This is a
     * live-payload builder, so it requires a model id just like the live
     * path does.
     *
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    public function requestPayload(string $prompt, array $options = []): array
    {
        $prompt = trim($prompt);
        $model = trim((string) ($options['model'] ?? $this->config('model', '')));
        if ($prompt === '') {
            throw new RuntimeException('豆包 Ark Responses 查询提示词为空');
        }
        if ($model === '') {
            throw new RuntimeException(
                'GEOVIS_DOUBAO_MODEL is not set; Doubao Ark live mode needs a model id. Set it in .env (GEOVIS_DOUBAO_MODEL) to an Ark inference-endpoint model id, or on the Accounts page (/dashboard/accounts).'
            );
        }

        return $this->buildPayload($model, $prompt, $options);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function buildPayload(string $model, string $prompt, array $options): array
    {
        $maxKeyword = max(1, min(10, (int) ($options['max_keyword'] ?? 2)));

        $payload = [
            'model' => $model,
            'stream' => false,
            'tools' => [
                [
                    'type' => 'web_search',
                    'max_keyword' => $maxKeyword,
                ],
            ],
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $prompt,
                        ],
                    ],
                ],
            ],
        ];

        foreach (['temperature', 'top_p', 'max_output_tokens'] as $key) {
            if (array_key_exists($key, $options)) {
                $payload[$key] = $options[$key];
            }
        }

        return $payload;
    }

    /**
     * Fixture-mode resolution, mirroring `GptResponsesClient`: an explicit
     * override (per-call option, then per-instance constructor value) wins;
     * then the config flag forces fixture; otherwise fixture is automatic
     * when no API key is configured.
     *
     * @param  array<string,mixed>  $options
     */
    private function isFixtureMode(array $options): bool
    {
        $override = $options['fixture_mode'] ?? $this->fixtureMode;
        if ($override !== null) {
            return (bool) $override;
        }
        if ((bool) $this->config('fixture', false)) {
            return true;
        }

        return $this->configuredApiKey() === '';
    }

    private function fixtureResult(string $prompt, string $model): ProbeResult
    {
        $digest = hash('sha256', $prompt);
        $pick = hexdec(substr($digest, 0, 8));
        $answerText = self::FIXTURE_ANSWERS[$pick % count(self::FIXTURE_ANSWERS)];
        $first = $pick % count(self::FIXTURE_CITATIONS);
        $chosen = [
            self::FIXTURE_CITATIONS[$first],
            self::FIXTURE_CITATIONS[($first + 1) % count(self::FIXTURE_CITATIONS)],
        ];

        $sources = [];
        foreach ($chosen as $index => [$title, $url]) {
            $sources[] = new CitationData(
                sourceType: 'native_annotation',
                citationKey: 'S'.((string) ($index + 1)),
                title: $title,
                url: $url,
                domain: 'example.com',
                rank: $index + 1,
                metadata: ['fixture' => true],
            );
        }

        return new ProbeResult(
            providerType: ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES,
            providerKey: self::PROVIDER_KEY,
            modelId: $model,
            answerText: $answerText,
            sources: $sources,
            usage: [],
            metadata: ['fixture' => true],
            rawRequest: ['fixture' => true, 'model_requested' => $model],
            rawResponse: [
                'fixture' => true,
                'note' => 'Deterministic demo result simulating a Doubao Ark web_search response; no live API call was made. Citations point at example.com and are not measurements.',
                'model_requested' => $model,
            ],
            latencyMs: 0,
        );
    }

    private function responsesEndpoint(): string
    {
        $baseUrl = trim((string) $this->config('base_url', 'https://ark.cn-beijing.volces.com/api/v3'));
        if ($baseUrl === '' || ! $this->endpointPolicy->acceptsModelApi('ark', $baseUrl)) {
            throw new RuntimeException(
                '豆包 Ark Responses API 地址未通过允许列表校验（仅允许 ark.cn-beijing.volces.com 的 HTTPS 地址）；请检查 geovis.providers.doubao.base_url（GEOVIS_DOUBAO_BASE_URL）。'
            );
        }

        $path = trim((string) $this->config('responses_path', '/responses'));
        $path = $path !== '' ? $path : '/responses';

        return rtrim($baseUrl, '/').'/'.ltrim($path, '/');
    }

    private function apiKey(): string
    {
        $apiKey = $this->configuredApiKey();
        if ($apiKey === '') {
            throw new RuntimeException(
                'DOUBAO_ARK_API_KEY is not set; Doubao Ark live mode cannot run. Set it in .env (DOUBAO_ARK_API_KEY) or on the Accounts page (/dashboard/accounts), or use fixture mode (GEOVIS_DOUBAO_FIXTURE=true) for deterministic demo results (marked fixture=true, not real measurements).'
            );
        }

        return $apiKey;
    }

    private function configuredApiKey(): string
    {
        return trim((string) $this->config('api_key', ''));
    }

    private function timeoutSeconds(): int
    {
        return max(5, (int) $this->config('timeout', 120));
    }

    private function config(string $key, mixed $default): mixed
    {
        return config('geovis.providers.'.self::CONFIG_KEY.'.'.$key, $default);
    }
}
