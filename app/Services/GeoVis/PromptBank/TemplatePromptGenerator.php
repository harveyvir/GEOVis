<?php

namespace App\Services\GeoVis\PromptBank;

use App\Models\Brand;
use App\Models\Competitor;
use App\Models\Topic;
use Illuminate\Support\Collection;

/**
 * Stages 1–3 of the generation pipeline, template-based (the v0.1
 * default — no LLM, no network, no API keys):
 *
 * 1. Intent expansion: every topic × every intent × every template
 *    of that intent, in both languages.
 * 2. Entity/competitor injection: {brand} is the brand name;
 *    {competitor} renders once per tracked competitor (templates
 *    needing a competitor are skipped when none is tracked — a
 *    comparison prompt with no one to compare against is garbage).
 * 3. Demand shaping: the templates themselves vary the question form
 *    (best-X-for-Y, comparison, how-to, vs, review-seeking), and
 *    {use_case} templates render once per use-case (capped) so the
 *    bank is not one template repeated.
 *
 * Aliases are NOT multiplied into templates in v0.1: only the primary
 * brand name is injected (aliases feed classification, not
 * generation), which keeps the bank human-plausible and bounded.
 */
class TemplatePromptGenerator implements PromptGeneratorInterface
{
    /**
     * @param  Collection<int, Topic>  $topics
     * @param  Collection<int, Competitor>  $competitors  Tracked competitors only.
     * @param  list<string>  $languages
     * @return list<array{text: string, topic_id: int|null, topic_name: string|null, intent: string, language: string}>
     */
    public function generate(Brand $brand, Collection $topics, Collection $competitors, array $languages): array
    {
        $candidates = [];
        $maxUseCases = max(1, (int) config('geovis.prompt_bank.max_use_cases_per_template', 2));

        foreach ($languages as $language) {
            foreach ($topics as $topic) {
                foreach (PromptTemplateSet::INTENTS as $intent) {
                    foreach (PromptTemplateSet::templates($language, $intent) as $template) {
                        foreach ($this->render($template, $brand, $topic, $competitors, $language, $maxUseCases) as $text) {
                            $candidates[] = [
                                'text' => $text,
                                'topic_id' => $topic->id,
                                'topic_name' => $topic->name,
                                'intent' => $intent,
                                'language' => $language,
                            ];
                        }
                    }
                }
            }
        }

        return $candidates;
    }

    /**
     * Render one template into 0..N prompt texts: 0 when it needs a
     * competitor and none is tracked; one per competitor when it has
     * a {competitor} slot; one per use-case (capped) when it has a
     * {use_case} slot; exactly one otherwise.
     *
     * @param  Collection<int, Competitor>  $competitors
     * @return list<string>
     */
    private function render(string $template, Brand $brand, Topic $topic, Collection $competitors, string $language, int $maxUseCases): array
    {
        $slots = PromptTemplateSet::slots($template);

        $competitorNames = [''];
        if (in_array('competitor', $slots, true)) {
            $competitorNames = $competitors->map(fn (Competitor $c): string => $c->name)->values()->all();
            if ($competitorNames === []) {
                return [];
            }
        }

        $useCases = [''];
        if (in_array('use_case', $slots, true)) {
            $useCases = array_slice(PromptTemplateSet::useCases($language), 0, $maxUseCases);
        }

        $rendered = [];
        foreach ($competitorNames as $competitor) {
            foreach ($useCases as $useCase) {
                $rendered[] = trim(strtr($template, [
                    '{topic}' => $topic->name,
                    '{brand}' => $brand->name,
                    '{competitor}' => $competitor,
                    '{use_case}' => $useCase,
                ]));
            }
        }

        return $rendered;
    }
}
