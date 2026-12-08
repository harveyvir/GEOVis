<?php

namespace Tests\Unit\GeoVis\PromptBank;

use App\Services\GeoVis\PromptBank\PromptTemplateSet;
use PHPUnit\Framework\TestCase;

/**
 * The committed recommendation templates across the four
 * intents. The {topic} regression test is the important one — a
 * template without a {topic} slot renders identically for every topic
 * and stage 4 silently dedupes the copies away (found during the P4
 * smoke run: 8 prompts lost to one topic-less template).
 */
class PromptTemplateSetTest extends TestCase
{
    public function test_template_counts(): void
    {
        $this->assertSame(['discovery', 'comparison', 'use-case', 'branded'], PromptTemplateSet::INTENTS);

        foreach (['discovery' => 8, 'comparison' => 5, 'use-case' => 3, 'branded' => 2] as $intent => $count) {
            $this->assertCount($count, PromptTemplateSet::templates('en', $intent), "EN {$intent} templates");
            $this->assertCount($count, PromptTemplateSet::templates('zh-CN', $intent), "ZH {$intent} templates");
        }
    }

    public function test_every_template_has_a_topic_slot(): void
    {
        foreach (PromptTemplateSet::LANGUAGES as $language) {
            foreach (PromptTemplateSet::INTENTS as $intent) {
                foreach (PromptTemplateSet::templates($language, $intent) as $template) {
                    $this->assertContains(
                        'topic',
                        PromptTemplateSet::slots($template),
                        "Template without {topic}: {$template}",
                    );
                }
            }
        }
    }

    public function test_only_known_slots_are_used(): void
    {
        foreach (PromptTemplateSet::LANGUAGES as $language) {
            foreach (PromptTemplateSet::INTENTS as $intent) {
                foreach (PromptTemplateSet::templates($language, $intent) as $template) {
                    foreach (PromptTemplateSet::slots($template) as $slot) {
                        $this->assertContains(
                            $slot,
                            ['topic', 'brand', 'competitor', 'use_case'],
                            "Unknown slot {{$slot}} in: {$template}",
                        );
                    }
                }
            }
        }
    }

    public function test_comparison_templates_cover_the_competitor_case(): void
    {
        // At least one comparison template per language needs a
        // competitor (skipped when none is tracked) and at least one
        // does not (so comparison prompts exist pre-competitors).
        foreach (PromptTemplateSet::LANGUAGES as $language) {
            $withCompetitor = 0;
            $withoutCompetitor = 0;
            foreach (PromptTemplateSet::templates($language, 'comparison') as $template) {
                if (in_array('competitor', PromptTemplateSet::slots($template), true)) {
                    $withCompetitor++;
                } else {
                    $withoutCompetitor++;
                }
            }
            $this->assertGreaterThan(0, $withCompetitor, "{$language} comparison needs a competitor template");
            $this->assertGreaterThan(0, $withoutCompetitor, "{$language} comparison needs a competitor-free template");
        }
    }

    public function test_use_cases_exist_per_language(): void
    {
        $this->assertNotEmpty(PromptTemplateSet::useCases('en'));
        $this->assertNotEmpty(PromptTemplateSet::useCases('zh-CN'));
    }

    public function test_organic_templates_do_not_inject_the_target_brand(): void
    {
        foreach (PromptTemplateSet::LANGUAGES as $language) {
            foreach (['discovery', 'comparison', 'use-case'] as $intent) {
                foreach (PromptTemplateSet::templates($language, $intent) as $template) {
                    $this->assertNotContains('brand', PromptTemplateSet::slots($template));
                }
            }
        }
    }

    public function test_intent_priority_orders_recommendations_first_and_branded_last(): void
    {
        $this->assertLessThan(
            PromptTemplateSet::intentPriority('branded'),
            PromptTemplateSet::intentPriority('use-case'),
        );
        $this->assertLessThan(
            PromptTemplateSet::intentPriority('use-case'),
            PromptTemplateSet::intentPriority('comparison'),
        );
        $this->assertLessThan(
            PromptTemplateSet::intentPriority('comparison'),
            PromptTemplateSet::intentPriority('discovery'),
        );
    }
}
