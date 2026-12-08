<?php

namespace App\Services\GeoVis\BrandUnderstanding;

/**
 * One fetched page: its final URL (after redirects), HTTP status, and
 * HTML body. Non-HTML and failed pages are never constructed — the
 * fetcher skips them and records the miss on FetchedWebsite instead.
 */
final readonly class FetchedPage
{
    public function __construct(
        public string $url,
        public int $status,
        public string $html,
    ) {}
}
