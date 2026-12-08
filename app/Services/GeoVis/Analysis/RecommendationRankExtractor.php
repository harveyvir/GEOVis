<?php

namespace App\Services\GeoVis\Analysis;

/** Conservative, text-only extraction; unordered mentions never imply rank. */
final class RecommendationRankExtractor
{
    /** @return array{rank: int|null, evidence: string|null, has_ranking: bool, ambiguous: bool} */
    public function extract(string $answer, string $brand, string $prompt = ''): array
    {
        $items = [];
        $ordered = [];
        $rankingContext = preg_match('/\b(?:rank(?:ed|ing|ings)?|in order of preference)\b|排名|排行|推荐顺序|按.{0,12}排序/iu', $prompt) === 1;
        $rankColumn = null;

        foreach (preg_split('/\R/u', $answer) ?: [] as $line) {
            $plain = trim(str_replace(['**', '__'], '', $line));
            if (preg_match('/^(?:#{1,6}\s*)?(?:references|sources|参考资料|参考来源|引用来源)\s*[:：]?$/iu', $plain)) {
                break;
            }

            // Tables must explicitly identify a rank column; row order alone is insufficient.
            if (str_contains($plain, '|')) {
                $cells = array_map('trim', explode('|', trim($plain, '| ')));
                foreach ($cells as $column => $cell) {
                    if (preg_match('/^(?:rank|ranking|排名|名次|推荐顺序)$/iu', $cell)) {
                        $rankColumn = $column;
                    }
                }
                if ($rankColumn !== null && preg_match('/^#?([1-9]\d{0,2})$/u', $cells[$rankColumn] ?? '', $match)) {
                    $items[] = [(int) $match[1], $plain];
                }

                continue;
            }
            $rankColumn = null;

            if (preg_match('/^(?:#{1,6}\s*)?(?:#\s*([1-9]\d{0,2})\b|第\s*([1-9]\d{0,2})\s*名|(?:rank|排名)\s*[:：#]?\s*([1-9]\d{0,2})\b)\s*[:：.、)\-]?\s*\S+/iu', $plain, $match)) {
                $items[] = [(int) ($match[1] ?: ($match[2] ?: $match[3])), $plain];
            } elseif (preg_match('/^(?:#{1,6}\s*)?([1-9]\d{0,2})[.)、]\s*(\S.+)$/u', $plain, $match)) {
                if ($rankingContext) {
                    $ordered[] = [(int) $match[1], $plain];
                }
            } elseif (preg_match('/\b(?:rank(?:ed|ing|ings)?|in order of preference)\b|排名|排行|推荐顺序|按.{0,12}排序/iu', $plain)) {
                $rankingContext = true;
            } elseif (preg_match('/^#{1,6}\s/u', $plain)) {
                $rankingContext = false;
            }
        }

        // A single numbered paragraph is often a feature or instruction, not a ranked list.
        if (count($ordered) >= 2 && $ordered[0][0] === 1) {
            $sequential = true;
            foreach ($ordered as $index => [$rank]) {
                $sequential = $sequential && $rank === $index + 1;
            }
            if ($sequential) {
                $items = array_merge($items, $ordered);
            }
        }

        $matches = [];
        foreach ($items as [$rank, $text]) {
            if (trim($brand) !== '' && mb_stripos($text, $brand) !== false) {
                $matches[$rank] = $text;
            }
        }

        // Conflicting lists are ambiguous; do not choose the most flattering position.
        $rank = count($matches) === 1 ? (int) array_key_first($matches) : null;

        return ['rank' => $rank, 'evidence' => $rank === null ? null : $matches[$rank], 'has_ranking' => $items !== [], 'ambiguous' => count($matches) > 1];
    }
}
