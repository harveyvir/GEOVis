<?php

namespace App\Services\GeoVis\PromptBank;

/**
 * Branded/unbranded classification + entity extraction for generated
 * and imported prompts. Rule-based (substring match, case-insensitive):
 * a prompt is branded when it names the brand or one of its aliases;
 * entities are the brand/competitor names present in the text.
 * Word-boundary matching is deliberately NOT used: Chinese has no
 * word boundaries, and substring matching keeps EN/ZH behaviour
 * identical. Short terms (< 2 chars) are never matched.
 */
final class PromptClassifier
{
    /**
     * @param  list<string>  $brandTerms  Brand name + aliases.
     */
    public static function isBranded(string $text, array $brandTerms): bool
    {
        return self::entities($text, $brandTerms, []) !== [];
    }

    /**
     * @param  list<string>  $brandTerms  Brand name + aliases.
     * @param  list<string>  $competitorTerms  Tracked competitor names + aliases.
     * @return list<string> The matched terms, in first-occurrence order, deduplicated.
     */
    public static function entities(string $text, array $brandTerms, array $competitorTerms): array
    {
        $found = [];
        foreach (array_merge($brandTerms, $competitorTerms) as $term) {
            $term = trim((string) $term);
            if (mb_strlen($term) < 2) {
                continue;
            }
            if (mb_stripos($text, $term) !== false) {
                $found[mb_strtolower($term)] = $term;
            }
        }

        return array_values($found);
    }
}
