<?php

namespace App\Services\GeoVis\PromptBank;

/**
 * Prompt canonicalization for stage-4 dedup: lowercase, strip
 * punctuation, collapse whitespace. Two prompts that differ only in
 * case, punctuation, or spacing canonicalize identically (and hash
 * identically). CJK characters survive: only Unicode punctuation /
 * symbols / separators are stripped, letters and numbers are kept.
 */
final class PromptCanonicalizer
{
    public static function canonicalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        // Punctuation becomes a space (not nothing): "smart-lighting"
        // and "smart lighting" are the same prompt.
        $text = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $text) ?? '';
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return trim($text);
    }

    public static function hash(string $text): string
    {
        return sha1(self::canonicalize($text));
    }
}
