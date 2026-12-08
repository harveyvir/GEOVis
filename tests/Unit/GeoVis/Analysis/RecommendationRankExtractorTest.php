<?php

namespace Tests\Unit\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\RecommendationRankExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RecommendationRankExtractorTest extends TestCase
{
    #[DataProvider('answers')]
    public function test_only_explicit_order_is_reported(string $answer, string $brand, string $prompt, ?int $rank, bool $hasRanking, bool $ambiguous = false): void
    {
        $result = (new RecommendationRankExtractor)->extract($answer, $brand, $prompt);
        $this->assertSame($rank, $result['rank']);
        $this->assertSame($hasRanking, $result['has_ranking']);
        $this->assertSame($ambiguous, $result['ambiguous']);
        if ($rank !== null) {
            $this->assertStringContainsString(mb_strtolower($brand), mb_strtolower($result['evidence']));
        } else {
            $this->assertNull($result['evidence']);
        }
    }

    public static function answers(): array
    {
        return [
            'explicit markers' => ["#1 AeroPure\n#2 Lumina Air", 'Lumina Air', '', 2, true],
            'rank heading' => ["## Ranking\n1. AeroPure\n2. **Lumina Air**", 'Lumina Air', '', 2, true],
            'ranking prompt' => ["1. Lumina Air\n2. AeroPure", 'lumina air', 'Rank air purifier brands', 1, true],
            'Chinese rank' => ["第1名：其他品牌\n第2名：明净", '明净', '', 2, true],
            'Chinese list' => ["推荐顺序\n1、明净\n2、其他品牌", '明净', '', 1, true],
            'rank table' => ["| Brand | Rank |\n| --- | --- |\n| Lumina Air | 3 |", 'Lumina Air', '', 3, true],
            'unordered table' => ["| Brand | Price |\n| Lumina Air | 3 |", 'Lumina Air', '', null, false],
            'unordered mentions' => ["Try Lumina Air or AeroPure.\n- Lumina Air\n- AeroPure", 'Lumina Air', '', null, false],
            'numbered options without rank claim' => ["Recommendations\n1. Lumina Air\n2. AeroPure", 'Lumina Air', '', null, false],
            'instructions' => ["1. Buy a Lumina Air filter.\n2. Install it.", 'Lumina Air', '', null, false],
            'single numbered feature' => ["Ranking methodology\n1. Lumina Air battery life", 'Lumina Air', '', null, false],
            'brand absent' => ["#1 AeroPure\n#2 ClearWind", 'Lumina Air', '', null, true],
            'conflicting positions' => ["#1 Lumina Air\n#2 Lumina Air", 'Lumina Air', '', null, true, true],
            'references are not recommendations' => ["Sources\n#1 Lumina Air", 'Lumina Air', '', null, false],
            'new section ends rank context' => ["## Ranking\n## Setup\n1. Buy Lumina Air.\n2. Install it.", 'Lumina Air', '', null, false],
        ];
    }
}
