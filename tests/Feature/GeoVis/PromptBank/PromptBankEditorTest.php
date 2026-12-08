<?php

namespace Tests\Feature\GeoVis\PromptBank;

use App\Models\Brand;
use App\Models\ProbeRun;
use App\Models\Prompt;
use App\Models\User;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * The prompt-bank editor UI: add / edit / delete one prompt, bulk
 * import (file or pasted JSON), export of the active bank.
 *
 * The fixture brand (Lumina Air) carries 12 prompts that ALL have
 * runs — they are the frozen cases. Run-free prompts come from
 * `addManual()` in the test.
 */
class PromptBankEditorTest extends TestCase
{
    use RefreshDatabase;

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());
    }

    private function fixturePrompt(): Prompt
    {
        return $this->brand->prompts()->orderBy('id')->firstOrFail();
    }

    private function addManualPrompt(string $text, array $options = []): Prompt
    {
        return app(PromptBankService::class)->addManual($this->brand, $text, $options);
    }

    private function otherBrandWithPrompt(): Prompt
    {
        $other = Brand::query()->create([
            'name' => 'Other Brand',
            'website_url' => 'https://other.example.com',
            'language' => 'en',
        ]);

        return app(PromptBankService::class)->addManual($other, 'Is Other Brand any good?');
    }

    // --- Store ---------------------------------------------------

    public function test_store_adds_a_prompt_to_the_bank(): void
    {
        $topic = $this->brand->topics()->create(['name' => 'Air Quality', 'intent' => 'discovery']);

        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => 'Which air purifier is best for pet owners?',
            'intent' => 'comparison',
            'tier' => 'core',
            'language' => 'en',
            'topic_id' => $topic->id,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');

        $prompt = $this->brand->prompts()
            ->where('canonical_text', 'Which air purifier is best for pet owners?')
            ->firstOrFail();
        $this->assertSame('comparison', $prompt->intent_class);
        $this->assertSame('core', $prompt->tier);
        $this->assertSame('en', $prompt->language);
        $this->assertSame($topic->id, $prompt->topic_id);
    }

    public function test_editor_offers_and_accepts_brand_language_when_config_is_english_only(): void
    {
        config(['geovis.prompt_bank.languages' => ['en']]);
        $this->brand->update(['language' => 'zh-CN']);

        $page = $this->get(route('dashboard.prompts', $this->brand));
        $page->assertOk();
        // Brand language first, then the configured language.
        $page->assertSeeInOrder(['value="zh-CN"', 'value="en"'], false);

        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => '哪款空气净化器适合养宠物的家庭？',
            'intent' => 'comparison',
            'tier' => 'core',
            'language' => 'zh-CN',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertDatabaseHas('prompts', [
            'brand_id' => $this->brand->id,
            'canonical_text' => '哪款空气净化器适合养宠物的家庭？',
            'language' => 'zh-CN',
        ]);
    }

    public function test_store_rejects_invalid_input(): void
    {
        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => '',
            'intent' => 'bogus',
            'tier' => 'bogus',
            'language' => 'fr',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['text', 'intent', 'tier', 'language']);
        $this->assertSame(12, $this->brand->prompts()->count());
    }

    public function test_store_rejects_text_over_the_character_limit(): void
    {
        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => str_repeat('x', 2001),
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['text']);
    }

    public function test_store_rejects_a_topic_from_another_brand(): void
    {
        $other = Brand::query()->create([
            'name' => 'Other Brand',
            'website_url' => 'https://other.example.com',
            'language' => 'en',
        ]);
        $foreignTopic = $other->topics()->create(['name' => 'Foreign', 'intent' => 'discovery']);

        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => 'A prompt with a foreign topic',
            'topic_id' => $foreignTopic->id,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['topic_id']);
    }

    public function test_store_rejects_a_duplicate_prompt(): void
    {
        $first = $this->addManualPrompt('Which air purifier is best for pet owners?');
        // Dedup is per active version — activate it so the second add
        // is checked against the same version (a brand with no active
        // version gets a fresh version per add).
        app(PromptBankService::class)->activate($this->brand, $first->bank_version);

        $response = $this->post(route('dashboard.prompts.store', $this->brand), [
            'text' => '  Which air purifier is best for pet owners? ',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['text']);
        $this->assertSame(1, $this->brand->prompts()
            ->where('canonical_text', 'Which air purifier is best for pet owners?')->count());
    }

    public function test_bulk_delete_removes_selected_unused_prompts_only(): void
    {
        $first = $this->addManualPrompt('First removable question');
        $second = $this->addManualPrompt('Second removable question');
        $keep = $this->addManualPrompt('Keep this question');
        $this->get(route('dashboard.prompts', $this->brand))->assertOk()
            ->assertSee('Select all removable prompts')->assertSee('Remove selected');

        $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode([$first->uuid, $second->uuid])])
            ->assertSessionHasNoErrors()->assertSessionHas('status', '2 prompts deleted.');
        $this->assertDatabaseMissing('prompts', ['id' => $first->id]);
        $this->assertDatabaseMissing('prompts', ['id' => $second->id]);
        $this->assertDatabaseHas('prompts', ['id' => $keep->id]);
        $this->assertDatabaseHas('prompts', ['id' => $this->fixturePrompt()->id]);
    }

    public function test_bulk_delete_rejects_a_mixed_selection_with_saved_runs_atomically(): void
    {
        $unused = $this->addManualPrompt('Keep me if another selection is frozen');
        $used = $this->fixturePrompt();
        $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode([$unused->uuid, $used->uuid])])
            ->assertSessionHasErrors('prompt_ids');
        $this->assertDatabaseHas('prompts', ['id' => $unused->id]);
        $this->assertDatabaseHas('prompts', ['id' => $used->id]);
        $this->assertTrue($used->probeRuns()->exists());
    }

    public function test_bulk_delete_rejects_other_brands_and_invalid_selections(): void
    {
        $unused = $this->addManualPrompt('My prompt');
        $foreign = $this->otherBrandWithPrompt();
        foreach ([[], [$unused->uuid, $foreign->uuid], [$unused->uuid, $unused->uuid], ['not-a-uuid']] as $selection) {
            $response = $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode($selection)]);
            $response->assertSessionHasErrors();
            $this->assertDatabaseHas('prompts', ['id' => $unused->id]);
            $this->assertDatabaseHas('prompts', ['id' => $foreign->id]);
        }
    }

    public function test_bulk_delete_keeps_at_least_one_prompt_in_the_active_bank(): void
    {
        app(PromptBankService::class)->importRows($this->brand, [
            ['text' => 'Active first prompt', 'tier' => 'core'],
            ['text' => 'Active second prompt', 'tier' => 'full'],
        ]);
        $active = $this->brand->prompts()->where('bank_version', $this->brand->fresh()->active_bank_version)->get();
        $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode($active->pluck('uuid')->all())])
            ->assertSessionHasErrors('prompt_ids');
        $this->assertSame(2, $this->brand->prompts()->where('bank_version', $this->brand->fresh()->active_bank_version)->count());
    }

    public function test_bulk_delete_requires_authentication(): void
    {
        $prompt = $this->addManualPrompt('Private prompt');
        auth()->logout();
        $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode([$prompt->uuid])])
            ->assertRedirect(route('login'));
        $this->assertDatabaseHas('prompts', ['id' => $prompt->id]);
    }

    public function test_runs_without_an_assistant_still_protect_a_prompt_from_selection(): void
    {
        $prompt = $this->addManualPrompt('Legacy prompt with a saved run');
        ProbeRun::query()->create(['prompt_id' => $prompt->id, 'provider_type' => 'legacy', 'keyword' => 'test', 'status' => 'completed']);
        $this->get(route('dashboard.prompts', $this->brand))->assertOk()->assertViewHas('stats', function (array $stats) use ($prompt): bool {
            return collect($stats['prompts'])->firstWhere('id', $prompt->uuid)['has_runs'];
        });
        $this->delete(route('dashboard.prompts.bulk-destroy', $this->brand), ['prompt_ids' => json_encode([$prompt->uuid])])
            ->assertSessionHasErrors('prompt_ids');
        $this->assertDatabaseHas('prompts', ['id' => $prompt->id]);
    }

    // --- Update --------------------------------------------------

    public function test_update_edits_a_prompt_without_runs(): void
    {
        $prompt = $this->addManualPrompt('Which air purifier is best for pet owners?');

        $response = $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
            [
                'text' => 'Which air purifier is best for pet owners with two dogs?',
                'intent' => 'use-case',
                'tier' => 'core',
                'language' => 'en',
            ],
        );

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertSame(
            'Which air purifier is best for pet owners with two dogs?',
            $prompt->fresh()->canonical_text,
        );
        $this->assertSame('use-case', $prompt->fresh()->intent_class);
        $this->assertSame('core', $prompt->fresh()->tier);
    }

    public function test_update_recomputes_branded_flag_and_entities(): void
    {
        $prompt = $this->addManualPrompt('Is Lumina Air good for allergies?');
        $this->assertTrue($prompt->fresh()->is_branded);
        $this->assertSame(['Lumina Air'], $prompt->fresh()->entities);

        $response = $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
            ['text' => 'Which air purifier is best for allergies?'],
        );

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertFalse($prompt->fresh()->is_branded);
        $this->assertNull($prompt->fresh()->entities);

        // And back the other way: naming the brand brands it again.
        $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
            ['text' => 'Is Lumina Air good for allergies?'],
        );

        $this->assertTrue($prompt->fresh()->is_branded);
        $this->assertSame(['Lumina Air'], $prompt->fresh()->entities);
    }

    public function test_update_is_blocked_when_the_prompt_has_runs(): void
    {
        $prompt = $this->fixturePrompt();
        $this->assertTrue($prompt->probeRuns()->exists());
        $original = $prompt->canonical_text;

        $response = $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
            ['text' => 'Edited text that must not land'],
        );

        $response->assertRedirect();
        $response->assertSessionHas('prompt_error');
        $this->assertSame($original, $prompt->fresh()->canonical_text);
    }

    public function test_update_rejects_a_duplicate_of_another_prompt_in_the_bank(): void
    {
        $first = $this->addManualPrompt('First prompt about air purifiers');
        // Both prompts must share a bank version for the duplicate
        // check — activate after the first add so the second lands in
        // the same version.
        app(PromptBankService::class)->activate($this->brand, $first->bank_version);
        $second = $this->addManualPrompt('Second prompt about air purifiers');

        $response = $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $second->uuid]),
            ['text' => $first->canonical_text],
        );

        $response->assertRedirect();
        $response->assertSessionHasErrors(['text']);
        $this->assertSame('Second prompt about air purifiers', $second->fresh()->canonical_text);
    }

    public function test_update_of_a_prompt_from_another_brand_is_a_404(): void
    {
        $foreign = $this->otherBrandWithPrompt();

        $response = $this->patch(
            route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $foreign->uuid]),
            ['text' => 'Edited text'],
        );

        $response->assertNotFound();
    }

    // --- Destroy -------------------------------------------------

    public function test_destroy_deletes_a_prompt_without_runs(): void
    {
        $prompt = $this->addManualPrompt('A prompt to delete');

        $response = $this->delete(
            route('dashboard.prompts.destroy', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
        );

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertFalse(Prompt::query()->where('id', $prompt->id)->exists());
    }

    public function test_destroy_is_blocked_when_the_prompt_has_runs(): void
    {
        $prompt = $this->fixturePrompt();

        $response = $this->delete(
            route('dashboard.prompts.destroy', ['brand' => $this->brand->id, 'prompt' => $prompt->uuid]),
        );

        $response->assertRedirect();
        $response->assertSessionHas('prompt_error');
        $this->assertTrue(Prompt::query()->where('id', $prompt->id)->exists());
    }

    public function test_destroy_of_a_prompt_from_another_brand_is_a_404(): void
    {
        $foreign = $this->otherBrandWithPrompt();

        $response = $this->delete(
            route('dashboard.prompts.destroy', ['brand' => $this->brand->id, 'prompt' => $foreign->uuid]),
        );

        $response->assertNotFound();
        $this->assertTrue(Prompt::query()->where('id', $foreign->id)->exists());
    }

    // --- Import --------------------------------------------------

    public function test_import_from_a_json_file_creates_and_activates_a_new_version(): void
    {
        $file = UploadedFile::fake()->createWithContent('bank.json', json_encode([
            'prompts' => [
                ['text' => 'What is the best air purifier under $300?', 'intent' => 'comparison', 'tier' => 'full', 'language' => 'en'],
                ['text' => 'Recommend a quiet air purifier for a nursery.', 'intent' => 'use-case', 'tier' => 'core', 'language' => 'en'],
            ],
        ]));

        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'import_file' => $file,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertStringContainsString('Imported bank v1', (string) session('status'));
        $this->assertStringContainsString('now active', (string) session('status'));
        $this->assertSame('v1', $this->brand->fresh()->active_bank_version);
        $this->assertSame(2, $this->brand->prompts()->where('bank_version', 'v1')->count());
        // The old version is kept.
        $this->assertSame(12, $this->brand->prompts()->where('bank_version', 'demo-1')->count());
    }

    public function test_import_from_a_csv_file(): void
    {
        $csv = "text,topic,intent,tier,language\n"
            ."What is the best air purifier under \$300?,,comparison,full,en\n"
            ."Recommend a quiet air purifier for a nursery.,,use-case,core,en\n";
        $file = UploadedFile::fake()->createWithContent('bank.csv', $csv);

        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'import_file' => $file,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertSame('v1', $this->brand->fresh()->active_bank_version);
        $this->assertSame(2, $this->brand->prompts()->where('bank_version', 'v1')->count());
    }

    public function test_import_from_pasted_json(): void
    {
        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'pasted_json' => json_encode([
                ['text' => 'What is the best air purifier under $300?', 'intent' => 'comparison'],
            ]),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $this->assertSame('v1', $this->brand->fresh()->active_bank_version);
        $this->assertSame(1, $this->brand->prompts()->where('bank_version', 'v1')->count());
    }

    public function test_import_reports_skipped_rows_in_the_flash_summary(): void
    {
        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'pasted_json' => json_encode([
                ['text' => 'A valid prompt'],
                ['text' => ''],
                ['text' => 'A prompt with a bogus intent', 'intent' => 'bogus'],
            ]),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('status');
        $status = (string) session('status');
        $this->assertStringContainsString('Skipped 2', $status);
        $this->assertStringContainsString('empty text', $status);
        $this->assertStringContainsString('unknown intent', $status);
        $this->assertSame(1, $this->brand->prompts()->where('bank_version', 'v1')->count());
    }

    public function test_import_requires_a_file_or_pasted_text(): void
    {
        $response = $this->post(route('dashboard.prompts.import', $this->brand), []);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['pasted_json']);
        $this->assertNull($this->brand->fresh()->active_bank_version);
    }

    public function test_import_rejects_invalid_pasted_json(): void
    {
        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'pasted_json' => 'this is not json {',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['pasted_json']);
    }

    public function test_import_rejects_an_unsupported_file_extension(): void
    {
        $file = UploadedFile::fake()->createWithContent('bank.txt', "text\nhello\n");

        $response = $this->post(route('dashboard.prompts.import', $this->brand), [
            'import_file' => $file,
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['import_file']);
        $this->assertNull($this->brand->fresh()->active_bank_version);
    }

    // --- Export --------------------------------------------------

    public function test_export_downloads_the_active_bank_as_json(): void
    {
        $response = $this->get(route('dashboard.prompts.export', $this->brand));

        $response->assertOk();
        $response->assertHeader('Content-Disposition', 'attachment; filename=geovis-prompt-bank-lumina-air-demo-1.json');

        $data = json_decode((string) $response->streamedContent(), true);
        $this->assertSame('demo-1', $data['bank_version']);
        $this->assertCount(12, $data['prompts']);
        $this->assertSame('How do HEPA air purifiers actually work?', $data['prompts'][0]['text']);
    }

    public function test_export_with_no_bank_redirects_with_an_error(): void
    {
        $empty = Brand::query()->create([
            'name' => 'Empty Brand',
            'website_url' => 'https://empty.example.com',
            'language' => 'en',
        ]);

        $response = $this->get(route('dashboard.prompts.export', $empty));

        $response->assertRedirect();
        $response->assertSessionHas('prompt_error');
    }

    // --- Page ----------------------------------------------------

    public function test_prompts_page_shows_the_editor_and_the_frozen_state(): void
    {
        $editable = $this->addManualPrompt('An editable prompt with no runs');

        $response = $this->get(route('dashboard.prompts', $this->brand));

        $response->assertOk();
        $response->assertSee('Add a prompt');
        $response->assertSee('Import & export');
        $response->assertSee('Import creates a NEW bank version and activates it');
        $response->assertSee('Download the active bank as JSON');
        // Fixture prompts have runs: the frozen explanation shows.
        $response->assertSee('This prompt already has runs');
        // The run-free prompt is editable: its edit form posts to its
        // update route and its text is in the table.
        $response->assertSee($editable->canonical_text);
        $response->assertSee(route('dashboard.prompts.update', ['brand' => $this->brand->id, 'prompt' => $editable->uuid]));
    }
}
