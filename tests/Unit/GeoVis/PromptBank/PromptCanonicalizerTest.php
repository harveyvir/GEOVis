<?php

namespace Tests\Unit\GeoVis\PromptBank;

use App\Services\GeoVis\PromptBank\PromptCanonicalizer;
use PHPUnit\Framework\TestCase;

class PromptCanonicalizerTest extends TestCase
{
    public function test_case_punctuation_and_whitespace_insensitive(): void
    {
        $this->assertSame(
            PromptCanonicalizer::canonicalize('What is the best smart lighting?'),
            PromptCanonicalizer::canonicalize('  WHAT is  the best Smart-Lighting! '),
        );
        $this->assertSame(
            PromptCanonicalizer::hash('What is the best smart lighting?'),
            PromptCanonicalizer::hash('what is the best smart lighting'),
        );
    }

    public function test_cjk_characters_survive(): void
    {
        $this->assertSame('什么是智能照明', PromptCanonicalizer::canonicalize('什么是智能照明？'));
        $this->assertSame(
            PromptCanonicalizer::hash('什么是智能照明？'),
            PromptCanonicalizer::hash('什么是智能照明'),
        );
    }

    public function test_different_prompts_hash_differently(): void
    {
        $this->assertNotSame(
            PromptCanonicalizer::hash('What is the best smart lighting?'),
            PromptCanonicalizer::hash('What is the best home security?'),
        );
    }

    public function test_empty_text_canonicalizes_to_empty(): void
    {
        $this->assertSame('', PromptCanonicalizer::canonicalize('  !!!  '));
    }
}
