<?php

namespace Tests\Feature\GeoVis\Dashboard;

use App\Models\Brand;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AnalysisFixtureSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Provider tokens on the accounts page: keys and model ids saved in
 * the app (encrypted at rest, never rendered back) instead of editing
 * `.env`. Environment always wins over anything saved here.
 *
 * The local `.env` sets all six provider env vars, so the tests clear
 * them in setUp and restore them in tearDown.
 */
class ProviderTokensTest extends TestCase
{
    use RefreshDatabase;

    private const ENV_VARS = [
        'OPENAI_API_KEY',
        'GEOVIS_GPT_MODEL',
        'DEEPSEEK_API_KEY',
        'GEOVIS_DEEPSEEK_MODEL',
        'DOUBAO_ARK_API_KEY',
        'GEOVIS_DOUBAO_MODEL',
    ];

    /** @var array<string, array{getenv: string|false, server: mixed, env: mixed, has_server: bool, has_env: bool}> */
    private array $savedEnv = [];

    private Brand $brand;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(AnalysisFixtureSeeder::class);
        $this->brand = Brand::query()->where('name', 'Lumina Air')->firstOrFail();

        $this->actingAs(User::factory()->create());

        foreach (self::ENV_VARS as $key) {
            $this->setEnvVar($key, null);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $saved) {
            if ($saved['getenv'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$saved['getenv']}");
            }

            if ($saved['has_server']) {
                $_SERVER[$key] = $saved['server'];
            } else {
                unset($_SERVER[$key]);
            }

            if ($saved['has_env']) {
                $_ENV[$key] = $saved['env'];
            } else {
                unset($_ENV[$key]);
            }
        }

        parent::tearDown();
    }

    public function test_accounts_page_shows_token_section(): void
    {
        $response = $this->get(route('dashboard.accounts'));

        $response->assertOk();
        $response->assertSee('Provider tokens');
        $response->assertSee('Not set');
        $response->assertSee('Default');
        $response->assertSee('Save tokens');
    }

    public function test_post_saves_encrypted_values(): void
    {
        $response = $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => 'sk-test-123', 'model' => 'gpt-5-test'],
            ],
        ]);

        $response->assertRedirect(route('dashboard.accounts'));
        $response->assertSessionHas('status', 'Provider tokens saved.');

        // Decrypts back to plaintext through the model...
        $this->assertSame('sk-test-123', Setting::get('providers.gpt.api_key'));
        $this->assertSame('gpt-5-test', Setting::get('providers.gpt.model'));

        // ...but the raw row is ciphertext, not the key.
        $raw = DB::table('settings')->where('key', 'providers.gpt.api_key')->value('value');
        $this->assertNotSame('sk-test-123', $raw);
        $this->assertStringNotContainsString('sk-test-123', (string) $raw);

        $this->get(route('dashboard.accounts'))
            ->assertOk()
            ->assertSee('Saved in app')
            ->assertDontSee('sk-test-123');
    }

    public function test_empty_key_keeps_existing_value(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-test-123');

        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => '', 'model' => 'gpt-5'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertSame('sk-test-123', Setting::get('providers.gpt.api_key'));
    }

    public function test_clear_removes_stored_key(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-test-123');

        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => '', 'clear_api_key' => '1'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertNull(Setting::get('providers.gpt.api_key'));
        $this->get(route('dashboard.accounts'))->assertSee('Not set');
    }

    public function test_clear_with_new_key_saves_the_new_key(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-old');

        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => 'sk-new', 'clear_api_key' => '1'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertSame('sk-new', Setting::get('providers.gpt.api_key'));
    }

    public function test_env_key_is_not_overwritten_by_the_form(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-stored');
        $this->setEnvVar('OPENAI_API_KEY', 'sk-env');

        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => 'sk-form', 'model' => 'gpt-5'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertSame('sk-stored', Setting::get('providers.gpt.api_key'));
        $this->get(route('dashboard.accounts'))
            ->assertOk()
            ->assertSee('Environment')
            ->assertDontSee('sk-form');
    }

    public function test_model_cleared_falls_back_to_default(): void
    {
        Setting::set('providers.gpt.model', 'gpt-5-test');

        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => '', 'model' => ''],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertNull(Setting::get('providers.gpt.model'));
        $this->get(route('dashboard.accounts'))
            ->assertOk()
            ->assertSee('Default');
    }

    public function test_model_unchanged_writes_nothing(): void
    {
        // Submitting the prefilled default must not create a stored
        // copy of it (the badge would flip Default -> Saved in app
        // for the same value).
        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => '', 'model' => 'gpt-5'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertNull(Setting::get('providers.gpt.model'));
    }

    public function test_unknown_providers_are_ignored(): void
    {
        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'bogus' => ['api_key' => 'sk-x', 'model' => 'm-x'],
            ],
        ])->assertRedirect(route('dashboard.accounts'));

        $this->assertNull(Setting::get('providers.bogus.api_key'));
        $this->assertSame(0, DB::table('settings')->count());
    }

    public function test_key_too_long_is_rejected(): void
    {
        $this->post(route('dashboard.accounts.tokens.store'), [
            'tokens' => [
                'gpt' => ['api_key' => str_repeat('x', 501)],
            ],
        ])->assertSessionHasErrors('tokens.gpt.api_key');

        $this->assertNull(Setting::get('providers.gpt.api_key'));
    }

    private function setEnvVar(string $key, ?string $value): void
    {
        if (! array_key_exists($key, $this->savedEnv)) {
            $this->savedEnv[$key] = [
                'getenv' => getenv($key),
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
                'has_server' => array_key_exists($key, $_SERVER),
                'has_env' => array_key_exists($key, $_ENV),
            ];
        }

        if ($value === null) {
            putenv($key);
            unset($_SERVER[$key], $_ENV[$key]);
        } else {
            putenv("{$key}={$value}");
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
        }
    }
}
