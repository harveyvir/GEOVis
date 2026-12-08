<?php

namespace App\Services\GeoVis\Probing;

use App\Models\ProbeRun;
use RuntimeException;

/**
 * DeepSeek provider client: DeepSeek Responses API + `deepseek_web_search`
 * tool on `deepseek-flash`.
 *
 * DeepSeek opened its chat-app capabilities to the API on 2026-11-13
 * (api-docs.deepseek.com/guides/web_tools): the Responses endpoint is
 * `POST https://api.deepseek.com/responses`, the tool is declared as
 * `{"type": "deepseek_web_search"}`, and — with thinking disabled — the
 * model searches the web and answers with citations. The answer is a
 * `message` item whose `output_text` carries `url_citation` annotations,
 * exactly like OpenAI, so parsing shares the normalizer's Responses path.
 *
 * Configuration lives in `config/geovis.php` (`providers.deepseek`);
 * the API key comes from the `DEEPSEEK_API_KEY` environment variable only,
 * is never committed and never logged. The configured base URL must pass
 * the `EndpointPolicy` allowlist (`deepseek.com`).
 *
 * Cost note: DeepSeek bills web searches and page fetches at $0.75 per
 * 1,000 successful requests on top of token fees (`usage.server_tool_use`
 * counts the billed calls as `tool_search` / `tool_fetch` /
 * `tool_image_search`). v0.1 does not enforce a budget; keep repeat counts
 * small until a quota is wired in.
 *
 * Fixture mode follows the GPT client exactly: no key (or
 * `GEOVIS_DEEPSEEK_FIXTURE=true`, or an explicit override) returns
 * deterministic demo results with `example.com` citations and no network
 * call. Live mode without a key FAILS with a clear, actionable error.
 */
final class DeepSeekResponsesClient
{
    public const DEFAULT_MODEL = 'deepseek-flash';

    public const PROVIDER_KEY = 'deepseek';

    public const CONFIG_KEY = 'deepseek';

    public const KEY_ENV_VAR = 'DEEPSEEK_API_KEY';

    /**
     * Deterministic fixture content, mirroring the GPT fixture shape with
     * DeepSeek-flavoured demo answers. Deliberately example.com so fixture
     * citations can never be mistaken for real measurements.
     *
     * @var list<string>
     */
    private const FIXTURE_ANSWERS = [
        '这是一个演示回答（fixture 模式，未调用真实 API）。DeepSeek 演示回答中提及了品牌，引用来自演示来源。Fixture mode demo answer from DeepSeek: the brand is mentioned and cited from demo sources only.',
        '演示回答（fixture 模式）。该回答模拟一次带 deepseek_web_search 的 DeepSeek 回答，包含两条演示引用。Fixture mode demo answer with two demo citations.',
        'Fixture mode demo answer from DeepSeek (no live API call). This simulated deepseek-flash answer mentions the brand and carries demo citations for end-to-end testing.',
    ];

    /** @var list<array{0: string, 1: string}> title, url */
    private const FIXTURE_CITATIONS = [
        ['DeepSeek demo source one — example.com', 'https://example.com/demo/deepseek-source-1'],
        ['DeepSeek demo source two — example.com', 'https://example.com/demo/deepseek-source-2'],
        ['DeepSeek demo source three — example.com', 'https://example.com/demo/deepseek-source-3'],
    ];

    public function __construct(
        private readonly HttpClientFactory $httpClientFactory,
        private readonly ResultNormalizer $normalizer,
        private readonly EndpointPolicy $endpointPolicy,
        private readonly ?bool $fixtureMode = null,
    ) {}

    /**
     * Probe DeepSeek with one prompt via the Responses API + web search.
     *
     * Thinking is left disabled (no `thinking` parameter), so
     * `deepseek_web_search` runs plain web search with citations — not
     * deep thinking search (multi-step reasoning, up to ~20 tool calls),
     * which v0.1 does not need.
     *
     * Options: `model` (override the configured model),
     * `fixture_mode` (explicit true/false wins over config and auto-detect).
     *
     * @param  array<string,mixed>  $options
     */
    public function answerWithWebSearch(string $prompt, array $options = []): ProbeResult
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new RuntimeException('DeepSeek Responses 查询提示词为空');
        }

        $model = trim((string) ($options['model'] ?? $this->config('model', self::DEFAULT_MODEL)));
        if ($model === '') {
            throw new RuntimeException('DeepSeek Responses 模型 ID 为空');
        }

        if ($this->isFixtureMode($options)) {
            return $this->fixtureResult($prompt, $model);
        }

        return $this->postResponses($this->buildPayload($model, $prompt, $options), $model);
    }

    /** Plain text extraction: live API only, with no web-search tools. */
    public function complete(string $input): ProbeResult
    {
        if (trim($input) === '') {
            throw new RuntimeException('DeepSeek completion input is empty');
        }
        $model = trim((string) $this->config('model', self::DEFAULT_MODEL));

        return $this->postResponses(['model' => $model, 'input' => $input, 'stream' => false], $model);
    }

    private function postResponses(array $payload, string $model): ProbeResult
    {
        $apiKey = $this->apiKey();
        $endpoint = $this->responsesEndpoint();

        $startedAt = hrtime(true);
        $response = $this->httpClientFactory
            ->singleAttemptJsonRequest($apiKey, $this->timeoutSeconds())
            ->post($endpoint, $payload);
        $latencyMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'DeepSeek Responses 请求失败：HTTP %d %s',
                $response->status(),
                trim($response->body())
            ));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('DeepSeek Responses 返回了非 JSON 结构');
        }

        $responseModel = trim((string) ($json['model'] ?? ''));

        return $this->normalizer->normalizeDeepSeekResponses($json, [
            'endpoint' => $endpoint,
            'payload' => $payload,
        ], $responseModel !== '' ? $responseModel : $model, $latencyMs);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    public function requestPayload(string $prompt, array $options = []): array
    {
        $prompt = trim($prompt);
        $model = trim((string) ($options['model'] ?? $this->config('model', self::DEFAULT_MODEL)));
        if ($prompt === '') {
            throw new RuntimeException('DeepSeek Responses 查询提示词为空');
        }
        if ($model === '') {
            throw new RuntimeException('DeepSeek Responses 模型 ID 为空');
        }

        return $this->buildPayload($model, $prompt, $options);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function buildPayload(string $model, string $prompt, array $options): array
    {
        return [
            'model' => $model,
            'input' => $prompt,
            'tools' => [
                ['type' => 'deepseek_web_search'],
            ],
            'stream' => false,
        ];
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
            providerType: ProbeRun::PROVIDER_DEEPSEEK_RESPONSES,
            providerKey: self::PROVIDER_KEY,
            modelId: $model,
            answerText: $answerText,
            sources: $sources,
            usage: [],
            metadata: ['fixture' => true],
            rawRequest: ['fixture' => true, 'model_requested' => $model],
            rawResponse: [
                'fixture' => true,
                'note' => 'Deterministic demo result simulating a deepseek_web_search response; no live API call was made. Citations point at example.com and are not measurements.',
                'model_requested' => $model,
            ],
            latencyMs: 0,
        );
    }

    private function responsesEndpoint(): string
    {
        $baseUrl = trim((string) $this->config('base_url', 'https://api.deepseek.com'));
        if ($baseUrl === '' || ! $this->endpointPolicy->acceptsModelApi('deepseek', $baseUrl)) {
            throw new RuntimeException(
                'DeepSeek Responses API 地址未通过允许列表校验（仅允许 api.deepseek.com 的 HTTPS 地址）；请检查 geovis.providers.deepseek.base_url（GEOVIS_DEEPSEEK_BASE_URL）。'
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
                'DEEPSEEK_API_KEY is not set; DeepSeek live mode cannot run. Set it in .env (DEEPSEEK_API_KEY) or on the Accounts page (/dashboard/accounts), or use fixture mode (GEOVIS_DEEPSEEK_FIXTURE=true) for deterministic demo results (marked fixture=true, not real measurements).'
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
