<?php

namespace App\Services\GeoVis\Probing;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * A pre-configured outbound request (built by HttpClientFactory via
 * SafeHttp). Every send goes through SafeHttp, so the host allowlist,
 * response-size limit, and redirect guard apply to every call — callers
 * cannot bypass them by holding the underlying pending request.
 */
final class SafeHttpRequest
{
    public function __construct(
        private readonly SafeHttp $safeHttp,
        private PendingRequest $request,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     */
    public function withHeaders(array $headers): self
    {
        $this->request = $this->request->withHeaders($headers);

        return $this;
    }

    public function withBody(string $content, string $contentType = 'application/json'): self
    {
        $this->request = $this->request->withBody($content, $contentType);

        return $this;
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(string $url, array $query = []): Response
    {
        return $this->safeHttp->send($this->request, 'GET', $url, $query);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function post(string $url, array $data = []): Response
    {
        return $this->safeHttp->send($this->request, 'POST', $url, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function delete(string $url, array $data = []): Response
    {
        return $this->safeHttp->send($this->request, 'DELETE', $url, $data);
    }

    public function send(string $method, string $url): Response
    {
        return $this->safeHttp->send($this->request, $method, $url);
    }
}
