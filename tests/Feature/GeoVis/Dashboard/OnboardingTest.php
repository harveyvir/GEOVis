<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\Topic;
use App\Models\User;
use App\Services\GeoVis\BrandUnderstanding\HostResolver;
use App\Services\GeoVis\PromptBank\PromptBankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The 3-step onboarding wizard, end to end on the committed novahome
 * fixture website (no network — Http::fake + a stubbed DNS resolver,
 * the same harness `WebsiteFetcherTest` uses).
 */
class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());

        // DNS: novahome.example.com resolves to a public IP.
        $this->app->bind(HostResolver::class, function (): HostResolver {
            return new class extends HostResolver
            {
                /** @return list<string> */
                public function resolve(string $host): array
                {
                    return $host === 'novahome.example.com' ? ['93.184.216.34'] : [];
                }
            };
        });

        Http::fake([
            'https://novahome.example.com/' => Http::response($this->fixture('index'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/about' => Http::response($this->fixture('about'), 200, ['Content-Type' => 'text/html']),
            'https://novahome.example.com/products*' => Http::response($this->fixture('products'), 200, ['Content-Type' => 'text/html']),
            '*' => Http::response('', 404),
        ]);
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/website/novahome/{$name}.html"));
    }

    private function reviewBrand(): Brand
    {
        $brand = Brand::query()->create(['name' => 'Review Brand', 'language' => 'en']);
        $brand->topics()->create(['name' => 'Air quality', 'intent' => 'discovery']);
        app(PromptBankService::class)->importRows($brand, [
            ['text' => 'Which air purifier works best?', 'topic' => 'Air quality', 'tier' => 'core', 'language' => 'en'],
            ['text' => 'How do filters work?', 'topic' => 'Air quality', 'tier' => 'full', 'language' => 'en'],
        ], ['activate' => false]);

        return $brand;
    }

    private function reviewPayload(Brand $brand, array $rows, string $action = 'save'): array
    {
        return [
            'version' => app(PromptBankService::class)->latestVersion($brand),
            'prompts_json' => json_encode($rows, JSON_THROW_ON_ERROR),
            'action' => $action,
        ];
    }

    public function test_step3_saves_added_edited_and_removed_prompts_as_a_draft_snapshot(): void
    {
        $brand = $this->reviewBrand();
        $bank = app(PromptBankService::class);
        $originalIds = $brand->prompts()->pluck('id')->all();
        $rows = $bank->exportBank($brand, 'v1')['prompts'];
        $removedText = $rows[1]['text'];
        array_pop($rows);
        $rows[0]['text'] = 'Is Review Brand good for pet owners?';
        $rows[0]['intent'] = 'use-case';
        $rows[] = ['text' => 'How much does Review Brand cost?', 'topic' => null, 'intent' => 'discovery', 'tier' => 'core', 'language' => 'en', 'country' => 'US'];

        $this->post(route('onboarding.bank.update', $brand), $this->reviewPayload($brand, $rows))
            ->assertRedirect(route('onboarding.bank', $brand))
            ->assertSessionHasNoErrors();

        $this->assertNull($brand->fresh()->active_bank_version);
        $this->assertSame(2, $brand->prompts()->where('bank_version', 'v2')->count());
        $this->assertSame($originalIds, $brand->prompts()->where('bank_version', 'v1')->pluck('id')->all());
        $this->assertDatabaseHas('prompts', ['brand_id' => $brand->id, 'bank_version' => 'v1', 'canonical_text' => $removedText]);
        $this->assertDatabaseMissing('prompts', ['brand_id' => $brand->id, 'bank_version' => 'v2', 'canonical_text' => $removedText]);
        $this->assertDatabaseHas('prompts', ['brand_id' => $brand->id, 'bank_version' => 'v2', 'canonical_text' => $rows[0]['text'], 'intent_class' => 'use-case', 'is_branded' => true]);
        $this->assertDatabaseHas('prompts', ['brand_id' => $brand->id, 'bank_version' => 'v2', 'canonical_text' => $rows[1]['text'], 'tier' => 'core', 'country' => 'US']);
        $this->get(route('onboarding.bank', $brand))->assertOk()->assertSee('Save draft')->assertSee('Add prompt')->assertSee('Remove selected');
    }

    public function test_step3_saves_and_activates_the_reviewed_bank(): void
    {
        $brand = $this->reviewBrand();
        $rows = app(PromptBankService::class)->exportBank($brand, 'v1')['prompts'];
        $this->post(route('onboarding.bank.update', $brand), $this->reviewPayload($brand, [$rows[0]], 'activate'))
            ->assertRedirect(route('dashboard', ['brand' => $brand->id]))
            ->assertSessionHasNoErrors();
        $this->assertSame('v2', $brand->fresh()->active_bank_version);
        $this->assertSame(1, $brand->prompts()->where('bank_version', 'v2')->count());
    }

    public function test_step3_saving_a_draft_does_not_replace_the_active_bank(): void
    {
        $brand = $this->reviewBrand();
        $bank = app(PromptBankService::class);
        $bank->activate($brand, 'v1');
        $rows = $bank->exportBank($brand, 'v1')['prompts'];
        $this->post(route('onboarding.bank.update', $brand), $this->reviewPayload($brand, $rows))
            ->assertSessionHasNoErrors();
        $this->assertSame('v1', $brand->fresh()->active_bank_version);
        $this->assertSame('v2', $bank->latestVersion($brand));
    }

    public function test_step3_rejects_invalid_rows_without_saving_a_partial_bank(): void
    {
        $brand = $this->reviewBrand();
        $row = app(PromptBankService::class)->exportBank($brand, 'v1')['prompts'][0];
        $cases = [
            [[], 'prompts'],
            [[array_replace($row, ['text' => '   '])], 'prompts.0.text'],
            [[array_replace($row, ['text' => str_repeat('x', 2001)])], 'prompts.0.text'],
            [[array_replace($row, ['intent' => 'invalid'])], 'prompts.0.intent'],
            [[array_replace($row, ['language' => 'invalid'])], 'prompts.0.language'],
            [[array_replace($row, ['tier' => 'invalid'])], 'prompts.0.tier'],
            [[array_replace($row, ['topic' => 'Another brand topic'])], 'prompts.0.topic'],
            [[array_replace($row, ['topic_id' => 123])], 'prompts.0'],
            [[$row, array_replace($row, ['text' => strtoupper($row['text'])])], 'prompts.1.text'],
        ];
        foreach ($cases as [$rows, $error]) {
            $this->post(route('onboarding.bank.update', $brand), $this->reviewPayload($brand, $rows))
                ->assertSessionHasErrors($error);
            $this->assertSame(2, $brand->prompts()->count());
        }
        config(['geovis.prompt_bank.max_prompts' => 1]);
        $this->post(route('onboarding.bank.update', $brand), $this->reviewPayload($brand, [$row, array_replace($row, ['text' => 'Another question'])]))
            ->assertSessionHasErrors('prompts');
        $this->assertSame(2, $brand->prompts()->count());
    }

    public function test_step3_rejects_stale_versions_and_keeps_the_submitted_edits(): void
    {
        $brand = $this->reviewBrand();
        $bank = app(PromptBankService::class);
        $rows = $bank->exportBank($brand, 'v1')['prompts'];
        $payload = $this->reviewPayload($brand, $rows);
        $bank->importRows($brand, $rows, ['activate' => false]);

        $this->from(route('onboarding.bank', $brand))
            ->post(route('onboarding.bank.update', $brand), $payload)
            ->assertSessionHasErrors('version')
            ->assertSessionHasInput('prompts_json', $payload['prompts_json']);
        $this->assertSame('v2', $bank->latestVersion($brand));
    }

    public function test_step3_rejects_malformed_json(): void
    {
        $brand = $this->reviewBrand();
        $this->post(route('onboarding.bank.update', $brand), ['version' => 'v1', 'prompts_json' => '{', 'action' => 'save'])
            ->assertSessionHasErrors('prompts_json');
        $this->assertSame(2, $brand->prompts()->count());
    }

    public function test_step1_renders(): void
    {
        $response = $this->get(route('onboarding.create'));

        $response->assertOk();
        $response->assertSee('Step 1 of 3');
        $response->assertSee('Brand + website');
    }

    public function test_full_wizard_flow_onboards_a_brand(): void
    {
        // Step 1: brand + website → fetch + understand → topics derived.
        $store = $this->post(route('onboarding.store'), [
            'name' => 'NovaHome',
            'website' => 'https://novahome.example.com/',
            'keywords' => 'Garden Sensors',
            'language' => 'en',
        ]);

        $brand = Brand::query()->where('name', 'NovaHome')->firstOrFail();
        $store->assertRedirect(route('onboarding.topics', ['brand' => $brand->id]));
        $this->assertSame(['novahome.example.com'], $brand->domains);
        $this->assertContains('NovaHome', $brand->aliases ?? []);
        // 5 website seeds + 1 keyword topic.
        $this->assertSame(6, $brand->topics()->count());
        $this->assertNotNull($brand->brand_understanding_json);

        // Step 2: terms/topics review.
        $step2 = $this->get(route('onboarding.topics', ['brand' => $brand->id]));
        $step2->assertOk();
        $step2->assertSee('Step 2 of 3');
        $step2->assertSee('Smart Lighting');
        $step2->assertSee('Garden Sensors');

        // Keep all topics, rename one, add one more, edit the terms.
        $topics = $brand->topics()->orderBy('id')->get();
        $payload = [
            'terms' => "NovaHome\nNova Home",
            'topics' => [],
            'new_topics' => [
                ['name' => 'Smart Thermostats', 'intent' => 'discovery'],
            ],
        ];
        foreach ($topics as $topic) {
            $payload['topics'][$topic->id] = [
                'name' => $topic->name === 'Garden Sensors' ? 'Garden Monitoring' : $topic->name,
                'intent' => $topic->intent,
            ];
        }
        $update = $this->post(route('onboarding.topics.update', ['brand' => $brand->id]), $payload);
        $update->assertRedirect(route('onboarding.bank', ['brand' => $brand->id]));

        $brand->refresh();
        $this->assertSame(['NovaHome', 'Nova Home'], $brand->aliases);
        $this->assertSame(7, $brand->topics()->count());
        $this->assertTrue($brand->topics()->where('name', 'Garden Monitoring')->exists());
        $this->assertTrue($brand->topics()->where('name', 'Smart Thermostats')->exists());
        // A small starter bank was sampled from the reviewed topics.
        $this->assertSame(18, $brand->prompts()->where('bank_version', 'v1')->count());
        $this->assertNull($brand->active_bank_version); // not activated yet

        // Step 3: bank review.
        $step3 = $this->get(route('onboarding.bank', ['brand' => $brand->id]));
        $step3->assertOk();
        $step3->assertSee('Step 3 of 3');
        $step3->assertSee('v1');
        $firstPrompt = $brand->prompts()->orderBy('id')->firstOrFail();
        $step3->assertSee($firstPrompt->canonical_text);

        // Activate → dashboard.
        $activate = $this->post(route('onboarding.activate', ['brand' => $brand->id]), ['version' => 'v1']);
        $activate->assertRedirect(route('dashboard', ['brand' => $brand->id]));
        $this->assertSame('v1', $brand->fresh()->active_bank_version);
    }

    public function test_fetch_failure_deletes_the_half_created_brand(): void
    {
        // Http::fake() only ADDS stubs — the setUp patterns would still
        // match first — so swap in a fresh Factory, then fake every
        // request as a 404.
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 404)]);

        $response = $this->post(route('onboarding.store'), [
            'name' => 'Unreachable',
            'website' => 'https://novahome.example.com/',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors('website');
        $this->assertDatabaseMissing('brands', ['name' => 'Unreachable']);
    }

    public function test_step1_validates_input(): void
    {
        $this->post(route('onboarding.store'), ['name' => '', 'website' => 'not-a-url'])
            ->assertSessionHasErrors(['name', 'website']);

        Brand::query()->create(['name' => 'Taken', 'language' => 'en']);
        $this->post(route('onboarding.store'), ['name' => 'Taken', 'website' => 'https://novahome.example.com/'])
            ->assertSessionHasErrors('name');
    }

    public function test_step2_requires_an_understanding(): void
    {
        $brand = Brand::query()->create(['name' => 'No Understanding', 'language' => 'en']);

        $this->get(route('onboarding.topics', ['brand' => $brand->id]))
            ->assertRedirect(route('onboarding.create'));
    }

    public function test_step3_requires_a_bank(): void
    {
        $brand = Brand::query()->create([
            'name' => 'No Bank',
            'language' => 'en',
            'brand_understanding_json' => ['domains' => [], 'terms' => [], 'topic_seeds' => [], 'description' => null, 'pages_fetched' => []],
        ]);

        $this->get(route('onboarding.bank', ['brand' => $brand->id]))
            ->assertRedirect(route('onboarding.topics', ['brand' => $brand->id]));
    }

    public function test_removing_all_topics_is_refused(): void
    {
        $this->post(route('onboarding.store'), [
            'name' => 'NovaHome',
            'website' => 'https://novahome.example.com/',
        ]);
        $brand = Brand::query()->where('name', 'NovaHome')->firstOrFail();

        $payload = ['terms' => 'NovaHome', 'topics' => []];
        foreach ($brand->topics()->orderBy('id')->get() as $topic) {
            $payload['topics'][$topic->id] = ['name' => $topic->name, 'intent' => $topic->intent, 'remove' => '1'];
        }

        $response = $this->post(route('onboarding.topics.update', ['brand' => $brand->id]), $payload);

        $response->assertSessionHasErrors('topics');
        $this->assertSame(0, $brand->prompts()->count());
    }

    public function test_topic_removal_and_rename_apply(): void
    {
        $this->post(route('onboarding.store'), [
            'name' => 'NovaHome',
            'website' => 'https://novahome.example.com/',
        ]);
        $brand = Brand::query()->where('name', 'NovaHome')->firstOrFail();
        $topics = $brand->topics()->orderBy('id')->get();

        $payload = ['terms' => 'NovaHome', 'topics' => []];
        foreach ($topics as $index => $topic) {
            $payload['topics'][$topic->id] = [
                'name' => $topic->name,
                'intent' => $topic->intent,
                'remove' => $index === 0 ? '1' : null,
            ];
        }

        $this->post(route('onboarding.topics.update', ['brand' => $brand->id]), $payload)
            ->assertRedirect(route('onboarding.bank', ['brand' => $brand->id]));

        $this->assertSame(4, $brand->topics()->count());
        $this->assertFalse(Topic::query()->where('id', $topics[0]->id)->exists());
    }
}
