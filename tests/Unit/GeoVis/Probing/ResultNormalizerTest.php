<?php

namespace Tests\Unit\GeoVis\Probing;

use App\Services\GeoVis\Probing\CitationData;
use App\Services\GeoVis\Probing\ResultNormalizer;
use PHPUnit\Framework\TestCase;

class ResultNormalizerTest extends TestCase
{
    public function test_it_normalizes_doubao_ark_responses_annotations(): void
    {
        $result = (new ResultNormalizer)->normalizeArkResponses([
            'id' => 'resp_123',
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'ws_123',
                    'status' => 'completed',
                    'action' => ['query' => 'GEOVis'],
                ],
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'GEOVis 是一个面向 AI 可见性的监测系统。',
                            'annotations' => [
                                [
                                    'type' => 'url_citation',
                                    'title' => 'GEOVis Docs',
                                    'url' => 'https://www.example.com/geovis',
                                    'text' => 'GEOVis Docs',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'usage' => [
                'input_tokens' => 100,
                'tool_usage' => ['web_search' => 1],
            ],
        ], ['payload' => ['model' => 'doubao-seed']], 'doubao-seed', 120);

        $this->assertSame('GEOVis 是一个面向 AI 可见性的监测系统。', $result->answerText);
        $this->assertSame('doubao-seed', $result->modelId);
        $this->assertSame(120, $result->latencyMs);
        $this->assertCount(1, $result->sources);
        $this->assertSame('native_annotation', $result->sources[0]->sourceType);
        $this->assertSame('example.com', $result->sources[0]->domain);
        $this->assertSame('ws_123', $result->metadata['web_search_calls'][0]['id']);
    }

    public function test_it_normalizes_gpt_responses_annotations(): void
    {
        $result = (new ResultNormalizer)->normalizeGptResponses([
            'id' => 'resp_gpt_1',
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'GPT answer with citations.',
                            'annotations' => [
                                [
                                    'type' => 'url_citation',
                                    'title' => 'Source One',
                                    'url' => 'https://www.example.com/one',
                                ],
                                // Non-citation annotations are not sources.
                                ['type' => 'file_citation', 'file_id' => 'file_1'],
                                [
                                    'type' => 'url_citation',
                                    'title' => 'Source Two',
                                    'url' => 'https://example.com/two',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'usage' => ['input_tokens' => 50],
        ], ['payload' => ['model' => 'gpt-5']], 'gpt-5', 200);

        $this->assertSame('gpt_responses', $result->providerType);
        $this->assertSame('gpt', $result->providerKey);
        $this->assertSame('GPT answer with citations.', $result->answerText);
        $this->assertSame(200, $result->latencyMs);
        $this->assertCount(2, $result->sources);
        $this->assertSame('example.com', $result->sources[0]->domain);
        $this->assertSame(1, $result->sources[0]->rank);
        $this->assertSame(2, $result->sources[1]->rank);
    }

    public function test_it_normalizes_deepseek_responses_annotations(): void
    {
        $result = (new ResultNormalizer)->normalizeDeepSeekResponses([
            'id' => 'resp_ds_1',
            'output' => [
                [
                    'type' => 'web_search_call',
                    'id' => 'srvtoolu_s_00_abc',
                    'status' => 'completed',
                    'kind' => 'search',
                    'action' => [
                        'type' => 'search',
                        'queries' => ['DeepSeek V4.1'],
                        'sources' => [
                            ['type' => 'url', 'url' => 'https://example.com/news', 'title' => 'Example News'],
                        ],
                    ],
                ],
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'DeepSeek answer.',
                            'annotations' => [
                                [
                                    'type' => 'url_citation',
                                    'title' => 'Example News',
                                    'url' => 'https://example.com/news',
                                    'start_index' => 0,
                                    'end_index' => 5,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'usage' => ['server_tool_use' => ['tool_search' => 1]],
        ], ['payload' => ['model' => 'deepseek-flash']], 'deepseek-flash', 150);

        $this->assertSame('deepseek_responses', $result->providerType);
        $this->assertSame('deepseek', $result->providerKey);
        $this->assertSame('DeepSeek answer.', $result->answerText);
        $this->assertCount(1, $result->sources);
        $this->assertSame('example.com', $result->sources[0]->domain);
        $this->assertSame('search', $result->metadata['web_search_calls'][0]['kind']);
        $this->assertSame(
            'https://example.com/news',
            $result->metadata['web_search_calls'][0]['action']['sources'][0]['url'],
        );
    }

    public function test_it_deduplicates_sources_by_url(): void
    {
        $result = (new ResultNormalizer)->normalizeGptResponses([
            'output' => [
                [
                    'type' => 'message',
                    'content' => [
                        [
                            'type' => 'output_text',
                            'text' => 'Answer citing the same source twice.',
                            'annotations' => [
                                ['type' => 'url_citation', 'title' => 'Same', 'url' => 'https://example.com/same'],
                                ['type' => 'url_citation', 'title' => 'Same again', 'url' => 'https://example.com/same'],
                                ['type' => 'url_citation', 'title' => 'Other', 'url' => 'https://example.com/other'],
                            ],
                        ],
                    ],
                ],
            ],
        ], [], 'gpt-5', 10);

        $this->assertCount(2, $result->sources);
        $this->assertSame('https://example.com/same', $result->sources[0]->url);
        $this->assertSame(1, $result->sources[0]->rank);
        $this->assertSame('https://example.com/other', $result->sources[1]->url);
        $this->assertSame(2, $result->sources[1]->rank);
    }

    public function test_it_falls_back_to_output_text(): void
    {
        $result = (new ResultNormalizer)->normalizeGptResponses([
            'output' => [],
            'output_text' => 'Top-level fallback answer.',
        ], [], 'gpt-5', 10);

        $this->assertSame('Top-level fallback answer.', $result->answerText);
        $this->assertSame([], $result->sources);
    }

    public function test_citation_data_maps_rank_to_zero_based_position(): void
    {
        $ranked = new CitationData(sourceType: 'native_annotation', rank: 3);

        $this->assertSame(2, $ranked->toDatabaseAttributes()['position']);
        $this->assertSame(3, $ranked->toDatabaseAttributes()['rank']);

        $unranked = new CitationData(sourceType: 'native_annotation');

        $this->assertNull($unranked->toDatabaseAttributes()['position']);
    }
}
