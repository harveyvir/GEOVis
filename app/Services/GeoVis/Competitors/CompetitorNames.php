<?php

namespace App\Services\GeoVis\Competitors;

/**
 * Name normalization for the competitor module — the single home of
 * "same brand, different spelling" matching. Every lookup in the
 * suggestion service and the registry normalizes through here, so a
 * detected "Acme Corp", a stored "acme corp", and an alias "ACME CORP"
 * all resolve to one entity.
 */
final class CompetitorNames
{
    /**
     * The match key for a brand name: lowercased, whitespace collapsed
     * to single spaces, trimmed. An empty result means "not a name".
     */
    public static function normalize(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $name = (string) preg_replace('/\s+/u', ' ', $name);

        return trim($name);
    }

    /**
     * Whitespace-normalized text for the literal-occurrence guard
     * (case is kept — the match itself is case-insensitive).
     */
    public static function normalizeText(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Does the name literally occur in the text (case-insensitive
     * substring over whitespace-normalized strings)? This is the
     * hallucination guard's test: a model-invented name fails it.
     */
    public static function occursLiterally(string $name, string $text): bool
    {
        $name = self::normalize($name);
        if ($name === '') {
            return false;
        }

        return mb_stripos(self::normalizeText($text), $name) !== false;
    }
}
