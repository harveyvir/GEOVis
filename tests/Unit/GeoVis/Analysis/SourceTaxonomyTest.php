<?php

namespace Tests\Unit\GeoVis\Analysis;

use App\Services\GeoVis\Analysis\SourceTaxonomy;
use Tests\TestCase;

/**
 * Port of code/tests/test_taxonomy.py (17 tests, same cases and expected
 * values) against the Laravel SourceTaxonomy.
 */
class SourceTaxonomyTest extends TestCase
{
    private SourceTaxonomy $taxonomy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->taxonomy = new SourceTaxonomy;
    }

    public function test_toutiao_ecosystem(): void
    {
        $this->assertSame(
            ['ecosystem', 'toutiao'],
            $this->taxonomy->classify('https://www.toutiao.com/article/123'),
        );
    }

    public function test_toutiao_subdomain_ecosystem(): void
    {
        $this->assertSame(
            ['ecosystem', 'toutiao'],
            $this->taxonomy->classify('https://m.toutiao.com/article/123'),
        );
    }

    public function test_douyin_ecosystem(): void
    {
        $this->assertSame(
            ['ecosystem', 'douyin'],
            $this->taxonomy->classify('https://www.douyin.com/video/456'),
        );
    }

    public function test_xigua_ecosystem(): void
    {
        $this->assertSame(
            ['ecosystem', 'xigua'],
            $this->taxonomy->classify('https://www.ixigua.com/789'),
        );
    }

    public function test_baike_ecosystem(): void
    {
        $this->assertSame(
            ['ecosystem', 'baike'],
            $this->taxonomy->classify('https://www.baike.com/wiki/abc'),
        );
    }

    public function test_owned_brand_domain(): void
    {
        $this->assertSame(
            ['owned', 'acme-brand.com'],
            $this->taxonomy->classify(
                'https://www.acme-brand.com/products',
                brandDomains: ['acme-brand.com'],
            ),
        );
    }

    public function test_owned_brand_subdomain(): void
    {
        $this->assertSame(
            ['owned', 'blog.acme-brand.com'],
            $this->taxonomy->classify(
                'https://blog.acme-brand.com/post',
                brandDomains: ['https://acme-brand.com'],
            ),
        );
    }

    public function test_competitor_domain(): void
    {
        $this->assertSame(
            ['competitor', 'rival.example'],
            $this->taxonomy->classify(
                'https://rival.example/products',
                competitorDomains: ['rival.example'],
            ),
        );
    }

    public function test_earned_media_domain(): void
    {
        $this->assertSame(
            ['earned', 'zhihu'],
            $this->taxonomy->classify('https://www.zhihu.com/question/1'),
        );
    }

    public function test_other_unknown_domain(): void
    {
        $this->assertSame(
            ['other', 'random-blog.example'],
            $this->taxonomy->classify('https://random-blog.example/post'),
        );
    }

    public function test_tiktok_recorded_as_other_not_ecosystem(): void
    {
        // Domestic Doubao serves Douyin, not TikTok: tiktok.com rows are kept
        // as ("other", "tiktok"); there is no TikTok adapter.
        $this->assertSame(
            ['other', 'tiktok'],
            $this->taxonomy->classify('https://www.tiktok.com/@user/video/1'),
        );
    }

    public function test_platform_hint_toutiao_without_url(): void
    {
        $this->assertSame(
            ['ecosystem', 'toutiao'],
            $this->taxonomy->classify(null, platformHint: '今日头条'),
        );
    }

    public function test_platform_hint_douyin_without_url(): void
    {
        $this->assertSame(
            ['ecosystem', 'douyin'],
            $this->taxonomy->classify(null, platformHint: '抖音'),
        );
    }

    public function test_url_wins_over_platform_hint(): void
    {
        $this->assertSame(
            ['ecosystem', 'douyin'],
            $this->taxonomy->classify(
                'https://www.douyin.com/video/1',
                platformHint: '今日头条',
            ),
        );
    }

    public function test_scheme_less_url(): void
    {
        $this->assertSame(
            ['ecosystem', 'toutiao'],
            $this->taxonomy->classify('www.toutiao.com/article/1'),
        );
    }

    public function test_no_url_no_hint(): void
    {
        $this->assertSame(['other', null], $this->taxonomy->classify(null));
    }

    public function test_title_platform_name_last_resort(): void
    {
        $this->assertSame(
            ['ecosystem', 'douyin'],
            $this->taxonomy->classify(null, title: '抖音视频：品牌测评'),
        );
    }
}
