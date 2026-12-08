<?php

namespace App\Services\GeoVis\Competitors;

/**
 * Parses an LLM extraction response into brand names. Fresh GEOVis code
 * (the format is this module's own — see below); it never throws, so a
 * malformed or empty model response degrades to "no names" instead of
 * crashing the detection job. The literal-occurrence guard downstream
 * is the authority on whether a parsed name is real — this parser only
 * shapes the text.
 *
 * Accepted formats, in order:
 * 1. JSON array (preferred): `[{"name": "Acme"}, {"name": "Beta"}]` or
 *    plain strings `["Acme", "Beta"]`, optionally wrapped in a ```json
 *    fenced block. A response that *looks* like JSON (starts with `[`,
 *    `{`, or a fence) is JSON-or-nothing: a parse failure returns [].
 * 2. Line list (tolerant fallback, for models that ignore the format):
 *    one name per line; leading bullets (`-`, `*`, `•`) and numbering
 *    (`1.`, `1)`) are stripped, surrounding quotes are stripped. Lines
 *    that look like prose rather than names are skipped: over 120
 *    characters, containing control characters or `?`, or ending in
 *    `:` or `.`.
 *
 * Names are trimmed, capped at 50, and deduplicated case-insensitively
 * (first spelling wins).
 */
final class CompetitorNameParser
{
    public const MAX_NAMES = 50;

    public const MAX_NAME_LENGTH = 120;

    /** @return list<string> */
    public function parse(string $response): array
    {
        $raw = trim($response);
        if ($raw === '') {
            return [];
        }

        if (preg_match('/\A```(?:json)?\s*(.*?)\s*```\z/is', $raw, $matches) === 1) {
            $raw = trim($matches[1]);
        }

        if (str_starts_with($raw, '[') || str_starts_with($raw, '{')) {
            return $this->parseJson($raw);
        }

        return $this->parseLines($raw);
    }

    /** @return list<string> */
    private function parseJson(string $raw): array
    {
        try {
            $items = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (! is_array($items) || ! array_is_list($items)) {
            return [];
        }

        $names = [];
        foreach ($items as $item) {
            $name = is_array($item) ? ($item['name'] ?? null) : $item;
            if (! is_string($name)) {
                continue;
            }
            $names[] = $name;
        }

        return $this->clean($names);
    }

    /** @return list<string> */
    private function parseLines(string $raw): array
    {
        $names = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim((string) $line);
            // Strip a leading bullet or list number, then quotes.
            $line = (string) preg_replace('/\A(?:[-*•]\s+|\d+[.)]\s+)/u', '', $line);
            $line = trim($line, "\"' \t");
            if ($line === '') {
                continue;
            }
            // Prose-looking lines are not names.
            if (mb_strlen($line) > self::MAX_NAME_LENGTH
                || str_contains($line, '?')
                || str_ends_with($line, ':')
                || str_ends_with($line, '.')
                || preg_match('/[\x00-\x1f]/u', $line) === 1) {
                continue;
            }
            $names[] = $line;
        }

        return $this->clean($names);
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function clean(array $names): array
    {
        $cleaned = [];
        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
                continue;
            }
            if (preg_match('/[\x00-\x1f]/u', $name) === 1) {
                continue;
            }
            $key = CompetitorNames::normalize($name);
            if (! isset($cleaned[$key])) {
                $cleaned[$key] = $name;
            }
            if (count($cleaned) >= self::MAX_NAMES) {
                break;
            }
        }

        return array_values($cleaned);
    }
}
