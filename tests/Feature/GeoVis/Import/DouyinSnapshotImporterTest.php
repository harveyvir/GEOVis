<?php

namespace Tests\Feature\GeoVis\Import;

use App\Models\Brand;
use App\Models\Citation;
use App\Models\PlatformPost;
use App\Services\Import\DouyinSnapshotImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `geovis:import-douyin`: Douyin snapshot import.
 *
 * Fixture (tests/Fixtures/douyin-snapshots.jsonl): two videos — one
 * matching a citation from the Doubao extraction fixture (linked), one
 * in `challenge` state with no metadata (unlinked).
 */
class DouyinSnapshotImporterTest extends TestCase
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

    private function snapshotsFile(): string
    {
        return base_path('tests/Fixtures/douyin-snapshots.jsonl');
    }

    public function test_import_links_to_citation_and_preserves_displayed_counts(): void
    {
        $this->importDoubaoFixture();

        $this->artisan('geovis:import-douyin', [
            '--file' => $this->snapshotsFile(),
        ])->assertSuccessful()
            ->expectsOutputToContain('videos created: 2')
            ->expectsOutputToContain('linked to citations: 1');

        $this->assertSame(2, PlatformPost::query()->count());

        $post = PlatformPost::query()->where('video_id', '7123456789012345678')->firstOrFail();
        $this->assertSame('douyin', $post->platform);
        $this->assertSame('https://www.iesdouyin.com/share/video/7123456789012345678/', $post->url);
        $this->assertSame('扫地机器人选购指南', $post->title);
        $this->assertSame('这期视频聊聊扫地机器人怎么选。', $post->description);
        $this->assertSame('家居小能手', $post->author_name);
        // Counts stay the displayed DOM strings (with 万 suffixes).
        $this->assertSame('12.3万', $post->author_followers);
        $this->assertSame('45.6万', $post->author_likes_received);
        $this->assertSame('1.2万', $post->likes);
        $this->assertSame('345', $post->comments);
        $this->assertSame('2.1万', $post->favorites);
        $this->assertSame('890', $post->shares);
        $this->assertSame('partial', $post->state);
        $this->assertSame('2026-10-19 08:00:00', $post->captured_at->format('Y-m-d H:i:s'));
        $this->assertSame(['url:0123456789abcdef0123'], $post->metadata_json['source_ids']);

        // Linked to the citation that referenced this video.
        $citation = Citation::query()->where('url', $post->url)->firstOrFail();
        $this->assertSame($citation->id, $post->citation_id);
        $this->assertSame($citation->id, $post->citation->id);

        // The challenged video imports unlinked, with null metadata.
        $challenged = PlatformPost::query()->where('video_id', '7987654321098765432')->firstOrFail();
        $this->assertNull($challenged->citation_id);
        $this->assertSame('challenge', $challenged->state);
        $this->assertNull($challenged->title);
        $this->assertNull($challenged->author_followers);
        $this->assertSame('challenge_visible', $challenged->metadata_json['meta_data']['error']);
    }

    public function test_import_without_citations_leaves_posts_unlinked(): void
    {
        $this->artisan('geovis:import-douyin', [
            '--file' => $this->snapshotsFile(),
        ])->assertSuccessful()
            ->expectsOutputToContain('linked to citations: 0');

        $this->assertSame(2, PlatformPost::query()->count());
        $this->assertSame(0, PlatformPost::query()->whereNotNull('citation_id')->count());
    }

    public function test_reimport_is_idempotent(): void
    {
        $args = ['--file' => $this->snapshotsFile()];

        $this->artisan('geovis:import-douyin', $args)->assertSuccessful();
        $this->artisan('geovis:import-douyin', $args)
            ->assertSuccessful()
            ->expectsOutputToContain('videos skipped (already imported): 2');

        $this->assertSame(2, PlatformPost::query()->count());
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->importDoubaoFixture();

        $this->artisan('geovis:import-douyin', [
            '--file' => $this->snapshotsFile(),
            '--dry-run' => true,
        ])->assertSuccessful()
            ->expectsOutputToContain('videos created: 2')
            ->expectsOutputToContain('linked to citations: 1');

        $this->assertSame(0, PlatformPost::query()->count());
    }

    public function test_successful_recapture_recovers_a_previously_failed_video_in_place(): void
    {
        $this->importDoubaoFixture();
        $post = PlatformPost::query()->create([
            'video_id' => '7123456789012345678', 'url' => 'https://www.iesdouyin.com/share/video/7123456789012345678/',
            'state' => 'failed', 'metadata_json' => ['meta_data' => ['error' => 'ERR_CONNECTION_RESET']],
        ]);
        $counts = app(DouyinSnapshotImporter::class)->import($this->snapshotsFile());
        $this->assertSame(1, $counts['updated']);
        $this->assertSame(1, $counts['created']);
        $post->refresh();
        $this->assertSame('partial', $post->state);
        $this->assertSame('扫地机器人选购指南', $post->title);
        $this->assertSame('1.2万', $post->likes);
        $this->assertNotNull($post->citation_id);
        $this->assertNull($post->metadata_json['meta_data']['error']);
        $this->assertSame(2, PlatformPost::query()->count());
        $again = app(DouyinSnapshotImporter::class)->import($this->snapshotsFile());
        $this->assertSame(0, $again['updated']);
        $this->assertSame(2, $again['skipped']);
    }

    public function test_recapture_dry_run_reports_recovery_without_updating_the_video(): void
    {
        $post = PlatformPost::query()->create([
            'video_id' => '7123456789012345678', 'url' => 'https://www.iesdouyin.com/share/video/7123456789012345678/', 'state' => 'failed',
        ]);
        $counts = app(DouyinSnapshotImporter::class)->import($this->snapshotsFile(), true);
        $this->assertSame(1, $counts['updated']);
        $this->assertSame('failed', $post->fresh()->state);
        $this->assertSame(1, PlatformPost::query()->count());
    }

    public function test_failed_retry_does_not_overwrite_a_successful_capture(): void
    {
        app(DouyinSnapshotImporter::class)->import($this->snapshotsFile());
        $row = json_decode(file($this->snapshotsFile())[0], true);
        $row['state'] = 'failed';
        $row['title'] = null;
        $row['description'] = null;
        $file = tempnam(sys_get_temp_dir(), 'geovis-snapshot-');
        file_put_contents($file, json_encode($row)."\n");
        try {
            $counts = app(DouyinSnapshotImporter::class)->import($file);
            $this->assertSame(1, $counts['skipped']);
            $post = PlatformPost::query()->where('video_id', $row['video_id'])->firstOrFail();
            $this->assertSame('partial', $post->state);
            $this->assertSame('扫地机器人选购指南', $post->title);
        } finally {
            unlink($file);
        }
    }

    public function test_missing_file_fails(): void
    {
        $this->artisan('geovis:import-douyin', [
            '--file' => base_path('tests/Fixtures/does-not-exist.jsonl'),
        ])->assertFailed();

        $this->assertSame(0, PlatformPost::query()->count());
    }
}
