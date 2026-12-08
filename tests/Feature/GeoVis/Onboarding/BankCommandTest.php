<?php

namespace Tests\Feature\GeoVis\Onboarding;

use App\Models\Brand;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The review loop as commands: export → edit the JSON (delete 2
 * prompts, edit 1) → import → the bank reflects the edits as a new
 * version; the old version is untouched. Plus activate + error paths.
 */
class BankCommandTest extends TestCase
{
    use RefreshDatabase;

    private function brandWithBank(): Brand
    {
        $brand = Brand::query()->create(['name' => 'NovaHome', 'language' => 'en']);
        foreach (['Smart Lighting', 'Home Security'] as $topic) {
            $brand->topics()->create(['name' => $topic, 'intent' => 'discovery']);
        }
        app(PromptBankService::class)->generateBank($brand->fresh());
        app(PromptBankService::class)->activate($brand->fresh(), 'v1');

        return $brand->fresh();
    }

    private function tempFile(): string
    {
        return sys_get_temp_dir().'/geovis-bank-'.uniqid().'.json';
    }

    public function test_review_loop_export_edit_import(): void
    {
        $brand = $this->brandWithBank();
        $this->assertSame(80, $brand->prompts()->count());
        $file = $this->tempFile();

        $this->artisan('geovis:bank', [
            'action' => 'export',
            '--brand' => 'NovaHome',
            '--file' => $file,
        ])->assertSuccessful();
        $this->assertFileExists($file);

        $review = json_decode((string) file_get_contents($file), true);
        $this->assertSame('v1', $review['bank_version']);
        $this->assertCount(80, $review['prompts']);
        $deletedText = $review['prompts'][0]['text'];
        $editedText = 'Is NovaHome Smart Lighting the best choice for a family home?';

        // The review: delete 2 prompts, edit 1.
        array_splice($review['prompts'], 0, 2);
        $review['prompts'][0]['text'] = $editedText;
        file_put_contents($file, json_encode($review, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        try {
            $this->artisan('geovis:bank', [
                'action' => 'import',
                '--brand' => (string) $brand->id,
                '--file' => $file,
            ])->assertSuccessful();
        } finally {
            @unlink($file);
        }

        // New version reflects the edits; the old version is untouched.
        $this->assertSame('v2', $brand->fresh()->active_bank_version);
        $this->assertSame(80, $brand->prompts()->where('bank_version', 'v1')->count());
        $this->assertSame(78, $brand->prompts()->where('bank_version', 'v2')->count());
        $this->assertTrue(
            $brand->prompts()->where('bank_version', 'v1')->where('canonical_text', $deletedText)->exists(),
            'v1 must still contain the deleted prompt',
        );
        $this->assertFalse(
            $brand->prompts()->where('bank_version', 'v2')->where('canonical_text', $deletedText)->exists(),
            'v2 must not contain the deleted prompt',
        );
        $this->assertTrue(
            $brand->prompts()->where('bank_version', 'v2')->where('canonical_text', $editedText)->exists(),
            'v2 must contain the edited prompt',
        );
    }

    public function test_import_without_activate_leaves_the_active_version(): void
    {
        $brand = $this->brandWithBank();
        $file = $this->tempFile();
        $this->artisan('geovis:bank', [
            'action' => 'export', '--brand' => 'NovaHome', '--file' => $file,
        ])->assertSuccessful();

        try {
            $this->artisan('geovis:bank', [
                'action' => 'import',
                '--brand' => 'NovaHome',
                '--file' => $file,
                '--no-activate' => true,
            ])->assertSuccessful();
        } finally {
            @unlink($file);
        }

        $this->assertSame('v1', $brand->fresh()->active_bank_version);
        $this->assertSame(80, $brand->prompts()->where('bank_version', 'v2')->count());
    }

    public function test_activate_switches_the_active_version(): void
    {
        $brand = $this->brandWithBank();
        app(PromptBankService::class)->generateBank($brand->fresh());

        $this->artisan('geovis:bank', [
            'action' => 'activate',
            '--brand' => 'NovaHome',
            '--bank-version' => 'v2',
        ])->assertSuccessful();

        $this->assertSame('v2', $brand->fresh()->active_bank_version);
    }

    public function test_activate_rejects_an_unknown_version(): void
    {
        $this->brandWithBank();

        $this->artisan('geovis:bank', [
            'action' => 'activate',
            '--brand' => 'NovaHome',
            '--bank-version' => 'v9',
        ])->assertFailed();
    }

    public function test_export_defaults_to_the_active_version(): void
    {
        $brand = $this->brandWithBank();
        app(PromptBankService::class)->generateBank($brand->fresh());
        $file = $this->tempFile();

        try {
            $this->artisan('geovis:bank', [
                'action' => 'export', '--brand' => 'NovaHome', '--file' => $file,
            ])->assertSuccessful();
            $exported = json_decode((string) file_get_contents($file), true);
        } finally {
            @unlink($file);
        }

        // v2 exists but is not active — export still writes v1.
        $this->assertSame('v1', $exported['bank_version']);
    }

    public function test_unknown_action_and_missing_brand_fail(): void
    {
        $this->artisan('geovis:bank', ['action' => 'frobnicate'])->assertFailed();
        $this->artisan('geovis:bank', ['action' => 'export'])->assertFailed();
        $this->artisan('geovis:bank', [
            'action' => 'export', '--brand' => 'No Such Brand', '--file' => $this->tempFile(),
        ])->assertFailed();
    }

    public function test_import_rejects_a_missing_file(): void
    {
        $this->brandWithBank();

        $this->artisan('geovis:bank', [
            'action' => 'import',
            '--brand' => 'NovaHome',
            '--file' => '/tmp/geovis-does-not-exist.json',
        ])->assertFailed();
    }
}
