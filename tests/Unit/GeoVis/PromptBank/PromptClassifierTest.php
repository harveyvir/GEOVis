<?php

namespace Tests\Unit\GeoVis\PromptBank;

use App\Services\GeoVis\PromptBank\PromptClassifier;
use PHPUnit\Framework\TestCase;

class PromptClassifierTest extends TestCase
{
    public function test_branded_when_brand_term_present(): void
    {
        $this->assertTrue(PromptClassifier::isBranded(
            'Is NovaHome good for smart lighting?',
            ['NovaHome', 'Nova Home'],
        ));
        $this->assertTrue(PromptClassifier::isBranded(
            'Is novahome good for smart lighting?',
            ['NovaHome'],
        ));
        $this->assertTrue(PromptClassifier::isBranded(
            'Nova Home的智能照明好用吗？',
            ['NovaHome', 'Nova Home'],
        ));
    }

    public function test_unbranded_when_no_brand_term_present(): void
    {
        $this->assertFalse(PromptClassifier::isBranded(
            'What is the best smart lighting brand?',
            ['NovaHome'],
        ));
        $this->assertFalse(PromptClassifier::isBranded('什么是智能照明？', ['NovaHome']));
    }

    public function test_entities_include_brand_and_competitors(): void
    {
        $this->assertSame(
            ['NovaHome', 'Acme'],
            PromptClassifier::entities(
                'NovaHome vs Acme: which is better for smart lighting?',
                ['NovaHome'],
                ['Acme', 'Globex'],
            ),
        );
    }

    public function test_short_terms_never_match(): void
    {
        $this->assertSame([], PromptClassifier::entities('Is AI good?', ['A'], []));
        $this->assertFalse(PromptClassifier::isBranded('Is AI good?', ['A']));
    }

    public function test_entities_deduplicated(): void
    {
        $this->assertSame(
            ['NovaHome'],
            PromptClassifier::entities(
                'NovaHome vs novahome: which NovaHome is best?',
                ['NovaHome'],
                [],
            ),
        );
    }
}
