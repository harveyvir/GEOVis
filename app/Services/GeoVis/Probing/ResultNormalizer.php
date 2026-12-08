<?php

namespace App\Services\GeoVis\Probing;

use App\Models\ProbeRun;

/**
 * Turns raw Responses-API payloads (GPT, DeepSeek, Doubao Ark) into
 * ProbeResult value objects.
 *
 * All three providers share the shape: `output[]` holds `message` items
 * whose `output_text` parts carry the answer text plus `url_citation`
 * annotations, and `web_search_call` items record the searches that ran.
 * GPT and DeepSeek keep only `url_citation` annotations as sources (other
 * annotation types, e.g. `file_citation`, are not citations); Ark keeps
 * every annotation. Sources are de-duplicated by URL and ranked 1-based
 * in first-seen order.
 */
final class ResultNormalizer
{
    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $request
     */
    public function normalizeArkResponses(array $response, array $request, string $modelId, int $latencyMs): ProbeResult
    {
        return $this->parseResponsesPayload(
            $response, $request, $modelId, $latencyMs,
            ProbeRun::PROVIDER_DOUBAO_ARK_RESPONSES, 'doubao_ark', false,
        );
    }

    /**
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $request
     */
    public function normalizeGptResponses(array $response, array $request, string $modelId, int $latencyMs): ProbeResult
    {
        return $this->parseResponsesPayload(
            $response, $request, $modelId, $latencyMs,
            ProbeRun::PROVIDER_GPT_RESPONSES, 'gpt', true,
        );
    }

    /**
     * DeepSeek Responses API (`POST /responses` with the
     * `deepseek_web_search` tool): the answer is a `message` item whose
     * `output_text` carries citations as `url_citation` annotations,
     * exactly like OpenAI, so it shares the GPT path. `web_search_call`
     * items (with their `action.sources`) are kept in metadata for audit,
     * not turned into citation rows — only cited sources count.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $request
     */
    public function normalizeDeepSeekResponses(array $response, array $request, string $modelId, int $latencyMs): ProbeResult
    {
        return $this->parseResponsesPayload(
            $response, $request, $modelId, $latencyMs,
            ProbeRun::PROVIDER_DEEPSEEK_RESPONSES, 'deepseek', true,
        );
    }

    /**
     * Shared Responses-API parsing: answer text from `message` items'
     * text parts, citations from annotations, `web_search_call` items
     * recorded in metadata.
     *
     * @param  array<string, mixed>  $response
     * @param  array<string, mixed>  $request
     */
    private function parseResponsesPayload(
        array $response,
        array $request,
        string $modelId,
        int $latencyMs,
        string $providerType,
        ?string $providerKey,
        bool $urlCitationsOnly,
    ): ProbeResult {
        $answerSegments = [];
        $sources = [];
        $webSearchCalls = [];

        $output = $response['output'] ?? [];
        if (! is_array($output)) {
            $output = [];
        }

        foreach ($output as $item) {
            if (! is_array($item)) {
                continue;
            }

            $type = $this->textValue($item['type'] ?? '');
            if ($type === 'web_search_call') {
                $webSearchCalls[] = array_filter([
                    'id' => $this->textValue($item['id'] ?? ''),
                    'status' => $this->textValue($item['status'] ?? ''),
                    'kind' => $this->textValue($item['kind'] ?? ''),
                    'action' => is_array($item['action'] ?? null) ? $item['action'] : null,
                ], static fn (mixed $value): bool => $value !== null && $value !== '');

                continue;
            }

            if ($type !== 'message') {
                continue;
            }

            $content = $item['content'] ?? [];
            if (! is_array($content)) {
                continue;
            }

            foreach ($content as $part) {
                if (! is_array($part)) {
                    continue;
                }

                $text = $this->textValue($part['text'] ?? '');
                if ($text !== '') {
                    $answerSegments[] = $text;
                }

                $annotations = $part['annotations'] ?? [];
                if (! is_array($annotations)) {
                    continue;
                }

                foreach ($annotations as $annotation) {
                    if (! is_array($annotation)) {
                        continue;
                    }
                    if ($urlCitationsOnly && $this->textValue($annotation['type'] ?? '') !== 'url_citation') {
                        continue;
                    }

                    $citation = $this->citationFromAnnotation($annotation, count($sources) + 1);
                    if ($citation !== null) {
                        $sources = $this->addUniqueCitation($sources, $citation);
                    }
                }
            }
        }

        $answerText = trim(implode("\n\n", array_filter(
            $answerSegments,
            static fn (string $segment): bool => trim($segment) !== '',
        )));
        if ($answerText === '') {
            $answerText = $this->textValue($response['output_text'] ?? '');
        }

        $usage = is_array($response['usage'] ?? null) ? $response['usage'] : [];

        return new ProbeResult(
            providerType: $providerType,
            providerKey: $providerKey,
            modelId: $modelId,
            answerText: $answerText,
            sources: $sources,
            usage: $usage,
            metadata: array_filter([
                'response_id' => $this->textValue($response['id'] ?? ''),
                'web_search_calls' => $webSearchCalls,
                'tool_usage' => is_array($usage['tool_usage'] ?? null) ? $usage['tool_usage'] : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '' && $value !== []),
            rawRequest: $request,
            rawResponse: $response,
            latencyMs: $latencyMs,
        );
    }

    /**
     * @param  array<string, mixed>  $annotation
     */
    private function citationFromAnnotation(array $annotation, int $rank): ?CitationData
    {
        $source = is_array($annotation['source'] ?? null) ? $annotation['source'] : [];
        $url = $this->textValue($annotation['url'] ?? $annotation['uri'] ?? ($source['url'] ?? ''));
        $title = $this->textValue($annotation['title'] ?? ($source['title'] ?? ''));

        if ($url === '' && $title === '') {
            return null;
        }

        return new CitationData(
            sourceType: 'native_annotation',
            citationKey: 'S'.((string) $rank),
            title: $title !== '' ? $title : $this->hostFromUrl($url),
            url: $url !== '' ? $url : null,
            domain: $this->hostFromUrl($url),
            siteName: $this->nullableText($annotation['site_name'] ?? ($source['site_name'] ?? null)),
            snippet: $this->nullableText($annotation['text'] ?? null),
            rank: $rank,
            metadata: $annotation,
        );
    }

    /**
     * @param  list<CitationData>  $sources
     * @return list<CitationData>
     */
    private function addUniqueCitation(array $sources, CitationData $citation): array
    {
        if ($citation->url === null || $citation->url === '') {
            $sources[] = $citation;

            return $sources;
        }

        foreach ($sources as $existing) {
            if ($existing->url === $citation->url) {
                return $sources;
            }
        }

        $sources[] = $citation;

        return $sources;
    }

    private function nullableText(mixed $value): ?string
    {
        $text = $this->textValue($value);

        return $text !== '' ? $text : null;
    }

    private function textValue(mixed $value): string
    {
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    private function hostFromUrl(string $url): ?string
    {
        $host = mb_strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        if ($host === '') {
            return null;
        }

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
