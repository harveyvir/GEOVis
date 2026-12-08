<?php

namespace App\Services\GeoVis\Probing;

/**
 * One completed probe: the assistant's answer text plus the citations the
 * normalizer pulled out of the Responses-API payload, with the raw
 * request/response kept for audit. The probe job persists this into a
 * ProbeRun + its Citation rows.
 */
final class ProbeResult
{
    /**
     * @param  list<CitationData>  $sources
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $rawRequest
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public readonly string $providerType,
        public readonly ?string $providerKey,
        public readonly ?string $modelId,
        public readonly string $answerText,
        public readonly array $sources,
        public readonly array $usage,
        public readonly array $metadata,
        public readonly array $rawRequest,
        public readonly array $rawResponse,
        public readonly int $latencyMs,
    ) {}
}
