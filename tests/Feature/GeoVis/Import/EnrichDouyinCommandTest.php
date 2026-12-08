<?php

namespace Tests\Feature\GeoVis\Import;

use App\Models\Brand;
use App\Models\PlatformPost;
use App\Services\Import\DouyinReferenceGatherer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * `geovis:enrich-douyin`: Douyin URL gathering from imported citations
 * plus the `--skip-collect` import leg. The live collector invocation
 * (Python + Playwright + Chrome) is not tested — no live browser tests.
 */
class EnrichDouyinCommandTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->brand = Brand::query()->create(['name' => 'Fixture Brand']);
    }

    private function importDoubaoFixture(): void
    {
        $this->artisan('geovis:import-doubao', [
            '--dir' => base_path('tests/Fixtures/doubao-extraction'),
            '--brand-id' => $this->brand->id,
        ])->assertSuccessful();
    }

    public function test_gatherer_collects_douyin_video_urls_from_citations(): void
    {
        $this->importDoubaoFixture();

        $rows = app(DouyinReferenceGatherer::class)->gather($this->brand);

        // One Douyin video citation in the fixture (the example.com
        // citation is not a Douyin URL).
        $this->assertCount(1, $rows);
        $this->assertSame('https://www.iesdouyin.com/share/video/7123456789012345678/', $rows[0]['canonical_url']);
        $this->assertSame('url:0123456789abcdef0123', $rows[0]['source_id']);
        $this->assertSame('20261013T120000Z--account-0--prompt-01--a1b2c3d4', $rows[0]['observation_id']);
    }

    public function test_gatherer_url_rule_matches_the_python_tool(): void
    {
        $gatherer = app(DouyinReferenceGatherer::class);

        $this->assertTrue($gatherer->isDouyinVideoUrl('https://www.douyin.com/video/123/'));
        $this->assertTrue($gatherer->isDouyinVideoUrl('https://www.iesdouyin.com/share/video/123'));
        $this->assertTrue($gatherer->isDouyinVideoUrl('https://douyin.com/video/123/'));
        $this->assertFalse($gatherer->isDouyinVideoUrl('http://www.douyin.com/video/123/'));
        $this->assertFalse($gatherer->isDouyinVideoUrl('https://www.douyin.com/user/123'));
        $this->assertFalse($gatherer->isDouyinVideoUrl('https://www.example.com/video/123/'));
        $this->assertFalse($gatherer->isDouyinVideoUrl('https://www.douyin.com/video/abc/'));
        $this->assertFalse($gatherer->isDouyinVideoUrl('not a url'));
    }

    public function test_dry_run_reports_without_collecting_or_importing(): void
    {
        $this->importDoubaoFixture();

        $this->artisan('geovis:enrich-douyin', [
            '--brand-id' => $this->brand->id,
            '--dry-run' => true,
        ])->assertSuccessful()
            ->expectsOutputToContain('would collect up to 1 of 1 Douyin videos');

        $this->assertSame(0, PlatformPost::query()->count());
    }

    public function test_dry_run_with_references_file_counts_collectable_rows(): void
    {
        $this->artisan('geovis:enrich-douyin', [
            '--brand-id' => $this->brand->id,
            '--references' => base_path('tests/Fixtures/doubao-extraction/references.jsonl'),
            '--dry-run' => true,
        ])->assertSuccessful()
            // The file has 2 rows but only 1 is a Douyin video URL.
            ->expectsOutputToContain('would collect up to 1 of 1 Douyin videos');

        $this->assertSame(0, PlatformPost::query()->count());
    }

    public function test_skip_collect_imports_existing_snapshots(): void
    {
        $this->importDoubaoFixture();

        $dir = sys_get_temp_dir().'/geovis-enrich-test-'.uniqid();
        File::makeDirectory($dir, 0755, true);
        File::copy(base_path('tests/Fixtures/douyin-snapshots.jsonl'), $dir.'/snapshots.jsonl');

        try {
            $this->artisan('geovis:enrich-douyin', [
                '--brand-id' => $this->brand->id,
                '--skip-collect' => true,
                '--output-dir' => $dir,
            ])->assertSuccessful()
                ->expectsOutputToContain('created 2, skipped 0, failed 0, linked 1');
        } finally {
            File::deleteDirectory($dir);
        }

        $this->assertSame(2, PlatformPost::query()->count());
    }

    public function test_enrich_fails_without_douyin_citations(): void
    {
        $this->artisan('geovis:enrich-douyin', [
            '--brand-id' => $this->brand->id,
        ])->assertFailed();

        $this->assertSame(0, PlatformPost::query()->count());
    }

    public function test_skip_collect_fails_without_snapshots(): void
    {
        $dir = sys_get_temp_dir().'/geovis-enrich-test-'.uniqid();
        File::makeDirectory($dir, 0755, true);

        try {
            $this->artisan('geovis:enrich-douyin', [
                '--brand-id' => $this->brand->id,
                '--skip-collect' => true,
                '--output-dir' => $dir,
            ])->assertFailed();
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
