<?php

namespace App\Services\GeoVis\Probing;

/**
 * Builds JSON requests for the provider clients. Retry policy comes
 * from config (`geovis.providers.http`: 2 attempts, 300 ms between
 * them); timeouts and all safety guards live in SafeHttp. Provider
 * clients use singleAttemptJsonRequest for probe calls (a failed probe
 * is data, not something to silently retry at the HTTP layer).
 */
final class HttpClientFactory
{
    public function __construct(
        private readonly SafeHttp $safeHttp,
    ) {}

    public function jsonRequest(string $apiKey, ?int $timeoutSeconds = null): SafeHttpRequest
    {
        return $this->build($apiKey, $timeoutSeconds, $this->retryAttempts());
    }

    public function singleAttemptJsonRequest(string $apiKey, ?int $timeoutSeconds = null): SafeHttpRequest
    {
        return $this->build($apiKey, $timeoutSeconds, 1);
    }

    private function build(string $apiKey, ?int $timeoutSeconds, int $attempts): SafeHttpRequest
    {
        return new SafeHttpRequest(
            $this->safeHttp,
            $this->safeHttp->pendingRequest($apiKey, $timeoutSeconds, $attempts, $this->retrySleepMs()),
        );
    }

    private function retryAttempts(): int
    {
        return max(1, (int) config('geovis.providers.http.retries', 2));
    }

    private function retrySleepMs(): int
    {
        return max(0, (int) config('geovis.providers.http.retry_delay_ms', 300));
    }
}
