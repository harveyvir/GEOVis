<?php

namespace Tests\Unit\GeoVis\Competitors;

use App\Services\GeoVis\Competitors\CompetitorNameParser;
use PHPUnit\Framework\TestCase;

/**
 * The LLM-response parser: JSON list preferred, tolerant line-list
 * fallback, never throws. The literal-occurrence guard downstream is
 * the authority on whether a parsed name is real — this test only
 * covers the shaping.
 */
class CompetitorNameParserTest extends TestCase
{
    private CompetitorNameParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->parser = new CompetitorNameParser;
    }

    public function test_parses_json_array_of_objects(): void
    {
        $this->assertSame(
            ['AeroPure', 'ClearWind'],
            $this->parser->parse('[{"name": "AeroPure"}, {"name": "ClearWind"}]'),
        );
    }

    public function test_parses_json_array_of_plain_strings(): void
    {
        $this->assertSame(
            ['AeroPure', 'ClearWind'],
            $this->parser->parse('["AeroPure", "ClearWind"]'),
        );
    }

    public function test_parses_fenced_json_block(): void
    {
        $this->assertSame(
            ['AeroPure'],
            $this->parser->parse("```json\n[{\"name\": \"AeroPure\"}]\n```"),
        );
    }

    public function test_parses_empty_json_array(): void
    {
        $this->assertSame([], $this->parser->parse('[]'));
    }

    public function test_malformed_json_returns_empty_without_throwing(): void
    {
        $this->assertSame([], $this->parser->parse('[{"name": "AeroPure",]'));
        $this->assertSame([], $this->parser->parse('[not json'));
        $this->assertSame([], $this->parser->parse('{"brands": ["AeroPure"]}'));
    }

    public function test_empty_response_returns_empty(): void
    {
        $this->assertSame([], $this->parser->parse(''));
        $this->assertSame([], $this->parser->parse("  \n  "));
    }

    public function test_parses_line_list_with_bullets_and_numbers(): void
    {
        $this->assertSame(
            ['AeroPure', 'ClearWind', 'PureHaven'],
            $this->parser->parse("- AeroPure\n* ClearWind\n1. PureHaven\n"),
        );
    }

    public function test_line_list_skips_prose_looking_lines(): void
    {
        $this->assertSame(
            ['AeroPure'],
            $this->parser->parse("Here are the brands:\nAeroPure\nIs that all?\nThis sentence ends with a period.\n"),
        );
    }

    public function test_dedupes_case_insensitively_first_spelling_wins(): void
    {
        $this->assertSame(
            ['AeroPure'],
            $this->parser->parse('[{"name": "AeroPure"}, {"name": "aeropure"}, {"name": "AEROPURE"}]'),
        );
    }

    public function test_skips_overlong_and_control_character_names(): void
    {
        $long = str_repeat('x', 121);

        $this->assertSame(
            ['AeroPure'],
            $this->parser->parse(json_encode([['name' => $long], ['name' => "Bad\x01Name"], ['name' => 'AeroPure']])),
        );
    }

    public function test_caps_at_fifty_names(): void
    {
        $names = array_map(static fn (int $i): array => ['name' => "Brand{$i}"], range(1, 60));

        $parsed = $this->parser->parse(json_encode($names));

        $this->assertCount(50, $parsed);
        $this->assertSame('Brand1', $parsed[0]);
        $this->assertSame('Brand50', $parsed[49]);
    }
}
