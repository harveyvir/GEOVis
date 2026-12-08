<?php

namespace App\Services\GeoVis\Probing;

use App\Models\ProbeRun;
use RuntimeException;

/**
 * GPT provider client: OpenAI Responses API + `web_search` tool.
 *
 * Port of the Python prototype's `code/geoflow/adapters/gpt.py` (request
 * shape, `web_search` tool config, `url_citation` parsing, fixture mode),
 * structured as a raw Laravel HTTP client mirroring
 * `DoubaoArkClient` — no `openai-php/client` for v0.1.
 *
 * Two call shapes share one HTTP path:
 * - `answerWithWebSearch()` — the probe call (web search tool on,
 *   fixture mode available, exactly as the prototype).
 * - `complete()` — a plain completion with no tools (P6: competitor
 *   detection's extraction call). Live-only by design: there is no
 *   fixture completion, so a call without `OPENAI_API_KEY` fails with
 *   the same clear error as live probing. A detection result must never
 *   be fabricated from fixture text.
 *
 * Configuration lives in `config/geovis.php` (`providers.gpt`); the
 * API key comes from the `OPENAI_API_KEY` environment variable only, is
 * never committed and never logged. The configured base URL must pass the
 * `EndpointPolicy` allowlist (`openai.com`).
 *
 * Fixture mode (no key configured, or `GEOVIS_GPT_FIXTURE=true`, or
 * an explicit per-instance / per-call override) returns deterministic demo
 * results derived from the prompt text — marked `fixture: true` in the raw
 * response, citations on `example.com` — without any network call. Live
 * mode without a key FAILS with a clear, actionable error: fixture data is
 * never silently substituted for a live measurement.
 */
final class GptResponsesClient
{
    /**
     * Default model for the "GPT" target in v0.1. Placeholder pending
     * Haodi's decision (build-kickoff Q5); configurable via
     * `GEOVIS_GPT_MODEL` and the `model` call option.
     */
    public const DEFAULT_MODEL = 'gpt-5';

    public const PROVIDER_KEY = 'gpt';

    public const CONFIG_KEY = 'gpt';

    public const KEY_ENV_VAR = 'OPENAI_API_KEY';

    /**
     * Deterministic fixture content, ported verbatim from the Python
     * adapter. Deliberately example.com so fixture citations can never be
     * mistaken for real measurements.
     *
     * @var list<string>
     */
    private const FIXTURE_ANSWERS = [
        '这是一个演示回答（fixture 模式，未调用真实 API）。品牌在回答中被提及，引用来自演示来源。Fixture mode demo answer: the brand is mentioned and cited from demo sources only.',
        '演示回答（fixture 模式）。该回答模拟一次带网络搜索的 GPT 回答，包含两条演示引用。Fixture mode demo answer with two demo citations.',
        'Fixture mode demo answer (no live API call). This simulated GPT answer mentions the brand and carries demo citations for end-to-end testing.',
    ];

    /** @var list<array{0: string, 1: string}> title, url */
    private const FIXTURE_CITATIONS = [
        ['Demo source one — example.com', 'https://example.com/demo/source-1'],
        ['Demo source two — example.com', 'https://example.com/demo/source-2'],
        ['Demo source three — example.com', 'https://example.com/demo/source-3'],
    ];

    public function __construct(
        private readonly HttpClientFactory $httpClientFactory,
        private readonly ResultNormalizer $normalizer,
        private readonly EndpointPolicy $endpointPolicy,
        private readonly ?bool $fixtureMode = null,
    ) {}

    /**
     * Probe GPT with one prompt via the Responses API + web search.
     *
     * Options: `model` (override the configured model),
     * `search_context_size` (passed to the `web_search` tool),
     * `fixture_mode` (explicit true/false wins over config and auto-detect).
     *
     * @param  array<string,mixed>  $options
     */
    public function answerWithWebSearch(string $prompt, array $options = []): ProbeResult
    {
        $prompt = trim($prompt);
        if ($prompt === '') {
            throw new RuntimeException('GPT Responses 查询提示词为空');
        }

        $model = trim((string) ($options['model'] ?? $this->config('model', self::DEFAULT_MODEL)));
        if ($model === '') {
            throw new RuntimeException('GPT Responses 模型 ID 为空');
        }

        if ($this->isFixtureMode($options)) {
            return $this->fixtureResult($prompt, $model);
        }

        return $this->postResponses($this->buildPayload($model, $prompt, $options), $model);
    }

    /**
     * A plain Responses-API completion: one input string, no tools, no
     * web search. The returned ProbeResult's `answerText` is the model's
     * output text and `rawResponse` is the full Responses envelope.
     *
     * Live-only by design (see the class docblock): fixture config and
     * any `fixture_mode` option are ignored here — a completion without
     * `OPENAI_API_KEY` fails loudly instead of returning demo text.
     *
     * @param  array<string,mixed>  $options  `model` (override the configured model).
     */
    public function complete(string $input, array $options = []): ProbeResult
    {
        $input = trim($input);
        if ($input === '') {
            throw new RuntimeException('GPT Responses completion input is empty');
        }

        $model = trim((string) ($options['model'] ?? $this->config('model', self::DEFAULT_MODEL)));
        if ($model === '') {
            throw new RuntimeException('GPT Responses 模型 ID 为空');
        }

        return $this->postResponses(['model' => $model, 'input' => $input], $model);
    }

    /**
     * The shared live HTTP path for both call shapes: one POST to the
     * Responses endpoint, normalized through `ResultNormalizer`. A
     * failed probe/completion is the caller's problem to record — this
     * method throws, it never fabricates a result.
     *
     * @param  array<string,mixed>  $payload
     */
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
                'GPT Responses 请求失败：HTTP %d %s',
                $response->status(),
                trim($response->body())
            ));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('GPT Responses 返回了非 JSON 结构');
        }

        $responseModel = trim((string) ($json['model'] ?? ''));

        return $this->normalizer->normalizeGptResponses($json, [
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
            throw new RuntimeException('GPT Responses 查询提示词为空');
        }
        if ($model === '') {
            throw new RuntimeException('GPT Responses 模型 ID 为空');
        }

        return $this->buildPayload($model, $prompt, $options);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function buildPayload(string $model, string $prompt, array $options): array
    {
        $tool = ['type' => 'web_search'];
        $searchContextSize = trim((string) ($options['search_context_size'] ?? ''));
        if ($searchContextSize !== '') {
            $tool['search_context_size'] = $searchContextSize;
        }

        return [
            'model' => $model,
            'input' => $prompt,
            'tools' => [$tool],
        ];
    }

    /**
     * Fixture-mode resolution, mirroring the Python adapter: an explicit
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
            providerType: ProbeRun::PROVIDER_GPT_RESPONSES,
            providerKey: self::PROVIDER_KEY,
            modelId: $model,
            answerText: $answerText,
            sources: $sources,
            usage: [],
            metadata: ['fixture' => true],
            rawRequest: ['fixture' => true, 'model_requested' => $model],
            rawResponse: [
                'fixture' => true,
                'note' => 'Deterministic demo result; no live API call was made. Citations point at example.com and are not measurements.',
                'model_requested' => $model,
            ],
            latencyMs: 0,
        );
    }

    private function responsesEndpoint(): string
    {
        $baseUrl = trim((string) $this->config('base_url', 'https://api.openai.com/v1'));
        if ($baseUrl === '' || ! $this->endpointPolicy->acceptsModelApi('openai', $baseUrl)) {
            throw new RuntimeException(
                'GPT Responses API 地址未通过允许列表校验（仅允许 api.openai.com 的 HTTPS 地址）；请检查 geovis.providers.gpt.base_url（GEOVIS_GPT_BASE_URL）。'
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
                'OPENAI_API_KEY is not set; GPT live mode cannot run. Set it in .env (OPENAI_API_KEY) or on the Accounts page (/dashboard/accounts), or use fixture mode (GEOVIS_GPT_FIXTURE=true) for deterministic demo results (marked fixture=true, not real measurements).'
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
