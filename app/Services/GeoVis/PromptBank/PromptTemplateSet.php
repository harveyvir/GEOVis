<?php

namespace App\Services\GeoVis\PromptBank;

/**
 * Category recommendations and rankings measure whether the assistant
 * names the target brand without being prompted. Branded questions are
 * a small diagnostic subset, with competitor alternatives added when tracked.
 *
 * Slots: {topic} (every template), {brand}, {competitor} (comparison
 * templates — skipped when the brand has no tracked competitors),
 * {use_case} (rendered once per use-case, capped by
 * `geovis.prompt_bank.max_use_cases_per_template`).
 *
 * Each language renders 20 prompts per topic with the default two
 * use-cases and no tracked competitors: 8 discovery, 4 comparison,
 * 6 use-case, 2 branded. Category-level topics yield 90% questions
 * without an injected target brand. Five topics produce 200 candidates
 * before the starter bank is sampled.
 */
final class PromptTemplateSet
{
    public const INTENTS = ['discovery', 'comparison', 'use-case', 'branded'];

    public const LANGUAGES = ['en', 'zh-CN'];

    /**
     * Intent priority for core-tier selection (lower = higher priority):
     * organic recommendations first, then comparisons and buying
     * scenarios; questions naming the target brand come last.
     *
     * @var array<string, int>
     */
    public const INTENT_PRIORITY = [
        'discovery' => 0,
        'comparison' => 1,
        'use-case' => 2,
        'branded' => 3,
    ];

    /**
     * Generic use-case phrases, per language. Applied to any topic —
     * "best smart lighting for a small apartment" reads like a real
     * user question; the cap (2 per template) keeps the bank from
     * exploding combinatorially.
     *
     * @var array<string, list<string>>
     */
    public const USE_CASES = [
        'en' => ['everyday use', 'buyers on a tight budget', 'professional use', 'first-time buyers'],
        'zh-CN' => ['日常使用', '预算有限的用户', '专业使用', '初次购买的用户'],
    ];

    /**
     * @var array<string, array<string, list<string>>>
     */
    private const TEMPLATES = [
        'en' => [
            'discovery' => [
                'Which {topic} brands would you recommend, and why?',
                'Rank the top five {topic} products and explain the trade-offs.',
                'Which companies are leading choices for {topic}?',
                'What are the best-value {topic} products?',
                'Which {topic} products offer the best performance?',
                'Which {topic} brands are most reliable?',
                'What {topic} products should a first-time buyer shortlist?',
                'Recommend {topic} products at budget, mid-range, and premium price levels.',
            ],
            'comparison' => [
                'What are the best alternatives to {competitor} for {topic}? Rank five options.',
                'Compare the top three {topic} brands and rank them overall.',
                'Which {topic} brands offer the best balance of price and quality?',
                'Compare leading {topic} products by performance, cost, and support.',
                'Which {topic} brands would you shortlist, and which would you avoid?',
            ],
            'use-case' => [
                'Recommend three {topic} products for {use_case}, ranked with reasons.',
                'Which {topic} brands are the best fit for {use_case}?',
                'Compare value and premium {topic} options for {use_case}. Which would you buy?',
            ],
            'branded' => [
                'Where would you rank {brand} among {topic} brands, and why?',
                'What are the strengths and weaknesses of {brand} compared with other {topic} brands?',
            ],
        ],
        'zh-CN' => [
            'discovery' => [
                '{topic}有哪些值得推荐的品牌？请说明理由。',
                '请推荐五款{topic}产品并排序，说明各自的优缺点。',
                '{topic}领域有哪些领先品牌？',
                '哪些{topic}产品性价比最高？',
                '哪些{topic}产品的性能最好？',
                '{topic}哪些品牌最可靠？',
                '第一次购买{topic}，应该优先考虑哪些产品？',
                '请分别推荐入门、中端和高端价位的{topic}产品。',
            ],
            'comparison' => [
                '除了{competitor}，{topic}还有哪些值得推荐的品牌？请给出前五名。',
                '请对比三个主流{topic}品牌，并给出综合排名。',
                '{topic}哪些品牌在价格和品质之间最均衡？',
                '请从性能、价格和售后对比主流{topic}产品。',
                '购买{topic}时，哪些品牌值得优先考虑，哪些不推荐？',
            ],
            'use-case' => [
                '针对{use_case}，请推荐三款{topic}产品并说明排名理由。',
                '{use_case}适合选择哪些{topic}品牌？',
                '针对{use_case}，请对比平价和高端{topic}产品，并给出购买建议。',
            ],
            'branded' => [
                '{brand}在{topic}品牌中能排第几？请说明理由。',
                '与其他{topic}品牌相比，{brand}有哪些优势和不足？',
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function templates(string $language, string $intent): array
    {
        return self::TEMPLATES[$language][$intent] ?? [];
    }

    /**
     * @return list<string> The slot names a template uses, e.g. ['topic', 'brand'].
     */
    public static function slots(string $template): array
    {
        preg_match_all('/\{(\w+)\}/u', $template, $matches);

        return array_values(array_unique($matches[1] ?? []));
    }

    /**
     * @return list<string>
     */
    public static function useCases(string $language): array
    {
        return self::USE_CASES[$language] ?? self::USE_CASES['en'];
    }

    public static function intentPriority(string $intent): int
    {
        return self::INTENT_PRIORITY[$intent] ?? 99;
    }
}
