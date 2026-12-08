<?php

namespace Tests\Unit\GeoVis;

use App\Models\Setting;
use App\Services\GeoVis\ProviderSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Provider token precedence: environment wins, the accounts panel is
 * the fallback, the config-file default is the last resort.
 *
 * The local `.env` sets all six provider env vars, so every test
 * clears them in setUp and restores them in tearDown — otherwise the
 * "env absent" cases would silently read the developer's keys.
 */
class ProviderSettingsTest extends TestCase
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

    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_env_key_wins_over_stored(): void
    {
        $this->setEnvVar('OPENAI_API_KEY', 'sk-env');
        Setting::set('providers.gpt.api_key', 'sk-stored');
        // Boot already put the env value in config (config/geovis.php
        // calls env()); the merge must not overwrite it with the
        // stored value.
        config(['geovis.providers.gpt.api_key' => 'sk-env']);

        ProviderSettings::mergeIntoConfig();

        $this->assertSame('sk-env', config('geovis.providers.gpt.api_key'));
    }

    public function test_stored_key_used_when_env_absent(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-stored');
        $this->resetProviderConfig();

        ProviderSettings::mergeIntoConfig();

        $this->assertSame('sk-stored', config('geovis.providers.gpt.api_key'));
    }

    public function test_stored_model_used_when_env_model_absent(): void
    {
        Setting::set('providers.gpt.model', 'gpt-5-stored');
        $this->resetProviderConfig();

        ProviderSettings::mergeIntoConfig();

        $this->assertSame('gpt-5-stored', config('geovis.providers.gpt.model'));
    }

    public function test_env_model_wins_over_stored(): void
    {
        $this->setEnvVar('GEOVIS_DOUBAO_MODEL', 'ark-env-model');
        Setting::set('providers.doubao.model', 'ark-stored-model');
        // As above: boot already put the env value in config.
        config(['geovis.providers.doubao.model' => 'ark-env-model']);

        ProviderSettings::mergeIntoConfig();

        $this->assertSame('ark-env-model', config('geovis.providers.doubao.model'));
    }

    public function test_merge_skips_when_settings_table_missing(): void
    {
        Setting::set('providers.gpt.api_key', 'sk-stored');
        $this->resetProviderConfig();

        Schema::dropIfExists('settings');

        // Must not throw — fresh installs boot (and migrate) before
        // the table exists.
        ProviderSettings::mergeIntoConfig();

        $this->assertNull(config('geovis.providers.gpt.api_key'));

        // Restore the table for the rest of the suite.
        Schema::create('settings', static function ($table): void {
            $table->id();
            $table->string('key', 120)->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }

    public function test_sources(): void
    {
        $this->setEnvVar('OPENAI_API_KEY', 'sk-env');
        $this->assertSame('environment', ProviderSettings::source('gpt', 'api_key'));

        $this->setEnvVar('OPENAI_API_KEY', null);
        Setting::set('providers.gpt.api_key', 'sk-stored');
        $this->assertSame('app', ProviderSettings::source('gpt', 'api_key'));

        $this->assertSame('default', ProviderSettings::source('gpt', 'model'));
        $this->assertSame('not_set', ProviderSettings::source('doubao', 'model'));
        $this->assertSame('not_set', ProviderSettings::source('deepseek', 'api_key'));
    }

    public function test_effective_model(): void
    {
        $this->assertSame('gpt-5', ProviderSettings::effectiveModel('gpt'));
        $this->assertSame('', ProviderSettings::effectiveModel('doubao'));

        Setting::set('providers.gpt.model', 'gpt-5-stored');
        $this->assertSame('gpt-5-stored', ProviderSettings::effectiveModel('gpt'));

        $this->setEnvVar('GEOVIS_GPT_MODEL', 'gpt-5-env');
        $this->assertSame('gpt-5-env', ProviderSettings::effectiveModel('gpt'));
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

    private function resetProviderConfig(): void
    {
        config([
            'geovis.providers.gpt.api_key' => null,
            'geovis.providers.gpt.model' => 'gpt-5',
            'geovis.providers.deepseek.api_key' => null,
            'geovis.providers.deepseek.model' => 'deepseek-flash',
            'geovis.providers.doubao.api_key' => null,
            'geovis.providers.doubao.model' => '',
        ]);
    }
}
