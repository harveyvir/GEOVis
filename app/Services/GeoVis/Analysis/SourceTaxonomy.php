<?php

namespace App\Services\GeoVis\Analysis;

/**
 * Source taxonomy for citation rows (Doubao panel rows and GPT footnotes).
 *
 * Verbatim port of the Python prototype's `code/geoflow/taxonomy.py`:
 * same priority order, same domain tables (which live in
 * `config/geovis.php` under `geovis.taxonomy.*`).
 *
 * `classify()` maps a citation URL (plus optional title / platform hint)
 * to `[source_class, source_platform]`:
 *
 * - `"ecosystem"` — ByteDance surfaces: Toutiao （今日头条）, Douyin （抖音）,
 *   Xigua （西瓜视频）, ByteDance encyclopedia (baike.com / Doubao baike).
 * - `"owned"` — the pilot brand's own domains (caller-supplied).
 * - `"earned"` — known third-party media / review domains (curated set).
 * - `"competitor"` — competitor domains (caller-supplied).
 * - `"other"` — everything else, including TikTok: the domestic Doubao index
 *   serves Douyin, not international TikTok, so `tiktok.com` rows are
 *   recorded as `["other", "tiktok"]` and there is no TikTok adapter.
 *
 * Priority: owned / competitor (explicit config wins) > TikTok special case >
 * ecosystem domains > platform hint > earned list > title last resort > other.
 * `source_platform` is a short platform label for known platforms and the
 * normalized domain for everything else, so the value stays auditable.
 */
final class SourceTaxonomy
{
    /** @var array<string, string> domain suffix => short platform label */
    private array $ecosystemDomains;

    /** @var array<string, string> domain suffix => short platform label */
    private array $earnedDomains;

    /** @var array<string, string> platform hint => short platform label */
    private array $platformHints;

    /** @var list<string> */
    private array $tiktokDomains;

    /**
     * @param  array<string, string>|null  $ecosystemDomains
     * @param  array<string, string>|null  $earnedDomains
     * @param  array<string, string>|null  $platformHints
     * @param  list<string>|null  $tiktokDomains
     */
    public function __construct(
        ?array $ecosystemDomains = null,
        ?array $earnedDomains = null,
        ?array $platformHints = null,
        ?array $tiktokDomains = null,
    ) {
        $this->ecosystemDomains = $ecosystemDomains ?? (array) config('geovis.taxonomy.ecosystem_domains', []);
        $this->earnedDomains = $earnedDomains ?? (array) config('geovis.taxonomy.earned_domains', []);
        $this->platformHints = $platformHints ?? (array) config('geovis.taxonomy.platform_hints', []);
        $this->tiktokDomains = $tiktokDomains ?? (array) config('geovis.taxonomy.tiktok_domains', []);
    }

    /**
     * Classify a citation source.
     *
     * @param  string|null  $url  Citation URL (may be null for platform-id-only rows).
     * @param  string|null  $title  Row title; only used as a last-resort platform-name signal
     *                              when neither URL nor `platform_hint` resolves.
     * @param  string|null  $platformHint  Panel "source" label, e.g. "今日头条" / "抖音".
     * @param  list<string>  $brandDomains  The pilot brand's own domains (bare or full URLs).
     *                                      Matched rows are `"owned"`.
     * @param  list<string>  $competitorDomains  Competitor domains. Matched rows are `"competitor"`.
     * @param  array<string, string>|null  $earnedDomains  Per-call earned-domain table
     *                                                     (suffix => label); defaults to the
     *                                                     configured table.
     * @return array{0: string, 1: string|null} `[source_class, source_platform]` where
     *                                          `source_class` is one of `"ecosystem" |
     *                                          "owned" | "earned" | "competitor" | "other"`
     *                                          and `source_platform` is a short platform
     *                                          label, the normalized domain for unclassified
     *                                          rows, or null when nothing identifies the source.
     */
    public function classify(
        ?string $url,
        ?string $title = null,
        ?string $platformHint = null,
        array $brandDomains = [],
        array $competitorDomains = [],
        ?array $earnedDomains = null,
    ): array {
        $domain = $this->extractDomain($url);

        // 1. Explicit config wins: owned, then competitor.
        $brand = $this->normalizeDomainList($brandDomains);
        if ($domain !== null && $this->matchesAny($domain, $brand)) {
            return ['owned', $domain];
        }
        $competitors = $this->normalizeDomainList($competitorDomains);
        if ($domain !== null && $this->matchesAny($domain, $competitors)) {
            return ['competitor', $domain];
        }

        // 2. TikTok special case: recorded, never an ecosystem/video source.
        if ($domain !== null && $this->matchesAny($domain, $this->tiktokDomains)) {
            return ['other', 'tiktok'];
        }

        // 3. ByteDance ecosystem domains.
        if ($domain !== null) {
            foreach ($this->ecosystemDomains as $suffix => $label) {
                if ($this->domainMatches($domain, (string) $suffix)) {
                    return ['ecosystem', (string) $label];
                }
            }
        }

        // 4. Platform hint (panel "source" label), when the URL did not resolve.
        $hinted = $this->hintPlatform($platformHint);
        if ($hinted === 'tiktok') {
            return ['other', 'tiktok'];
        }
        if ($hinted !== null) {
            return ['ecosystem', $hinted];
        }

        // 5. Curated earned-media / review domains.
        if ($domain !== null) {
            foreach (($earnedDomains ?? $this->earnedDomains) as $suffix => $label) {
                if ($this->domainMatches($domain, (string) $suffix)) {
                    return ['earned', (string) $label];
                }
            }
        }

        // 6. Last resort: platform names inside the row title (weak signal).
        if ($title !== null) {
            $titled = $this->hintPlatform($title);
            if ($titled === 'tiktok') {
                return ['other', 'tiktok'];
            }
            if ($titled !== null) {
                return ['ecosystem', $titled];
            }
        }

        // 7. Everything else: "other", platform = the domain when known.
        return ['other', $domain];
    }

    /**
     * Best-effort registrable-ish domain from a URL or bare domain string.
     *
     * Returns the lowercased host with a leading `www.` stripped, or null
     * when no host can be found. Accepts scheme-less input
     * (`"m.toutiao.com/article/123"`) and bare domains.
     */
    private function extractDomain(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }

        $text = trim($url);
        if ($text === '') {
            return null;
        }

        if (! str_contains($text, '://')) {
            $text = '//'.$text;
        }

        $parts = parse_url($text);
        if ($parts === false) {
            return null;
        }

        $host = $parts['host'] ?? null;
        if ($host === null || $host === '') {
            // Fall back to the first path segment, mirroring the prototype's
            // netloc-or-path fallback.
            $host = explode('/', $parts['path'] ?? '')[0] ?? '';
        }

        $host = mb_strtolower(trim((string) $host));
        $host = explode('@', $host);
        $host = end($host);
        $host = explode(':', (string) $host)[0]; // drop userinfo / port
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        if ($host === '') {
            return null;
        }

        // Single-label hosts are not real citation domains.
        if (! str_contains($host, '.') && $host !== 'localhost') {
            return null;
        }

        return $host;
    }

    /** True when `$domain` is `$suffix` or a subdomain of it. */
    private function domainMatches(string $domain, string $suffix): bool
    {
        return $domain === $suffix || str_ends_with($domain, '.'.$suffix);
    }

    /**
     * @param  list<string>  $domains
     */
    private function matchesAny(string $domain, array $domains): bool
    {
        foreach ($domains as $suffix) {
            if ($this->domainMatches($domain, (string) $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize caller-supplied brand/competitor domains (bare or URLs).
     *
     * @param  list<string>  $domains
     * @return list<string>
     */
    private function normalizeDomainList(array $domains): array
    {
        $out = [];
        foreach ($domains as $item) {
            $domain = $this->extractDomain((string) $item);
            if ($domain !== null) {
                $out[] = $domain;
            }
        }

        return array_values(array_unique($out));
    }

    /** Map a free-text platform hint to a short platform label, if known. */
    private function hintPlatform(?string $platformHint): ?string
    {
        if ($platformHint === null) {
            return null;
        }

        $hint = mb_strtolower(trim($platformHint));
        if (isset($this->platformHints[$hint])) {
            return (string) $this->platformHints[$hint];
        }

        // Substring match for hints like "今日头条 · 头条号" or "抖音视频".
        foreach ($this->platformHints as $key => $label) {
            if (str_contains($hint, (string) $key)) {
                return (string) $label;
            }
        }

        return null;
    }
}
