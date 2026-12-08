<?php

namespace App\Services\GeoVis\BrandUnderstanding;

use RuntimeException;

/**
 * A website fetch failed (or was refused): network error, non-200
 * status, redirect loop, oversized body, or an SSRF-guard refusal.
 * The message is safe to show to the operator — it never contains a
 * response body.
 */
class WebsiteFetchException extends RuntimeException {}
