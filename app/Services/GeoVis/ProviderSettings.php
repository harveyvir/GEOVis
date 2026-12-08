<?php

namespace App\Services\GeoVis;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Provider tokens (API keys + model ids): environment first, the
 * accounts panel as fallback.
 *
 * Precedence, per provider and per field:
 * - an env var (`OPENAI_API_KEY`, `GEOVIS_GPT_MODEL`, ...) wins when
 *   set to a non-empty value — the config file already holds it;
 * - else a value saved on the accounts page (`settings` table) wins;
 * - else the config-file default stands (a model default for GPT and
 *   DeepSeek; Doubao has none, so "not set" means live probing refuses
 *   with a clear error).
 *
 * The merge runs in AppServiceProvider::boot() so every consumer — the
 * probe clients read `config('geovis.providers.*')` — sees the
 * effective value without knowing where it came from.
 *
 * This merge reads env() at boot. That works only because GEOVis never
 * runs `config:cache`: with a cached config, env() returns null
 * outside config files, and stored values would silently override env.
 * If config caching is ever introduced, this merge must move to a
 * runtime read (e.g. in the clients) instead.
 *
 * Stored values are encrypted at rest (Setting's `encrypted` cast),
 * never logged, and never rendered back to a page — the accounts form
 * shows only where a value comes from (`source()`), never the value.
 */
final class ProviderSettings
{
    /**
     * Provider id => the env vars that supply it and the config-file
     * model fallback when neither env nor a stored value does.
     */
    public const PROVIDERS = [
        'gpt' => [
            'key_env' => 'OPENAI_API_KEY',
            'model_env' => 'GEOVIS_GPT_MODEL',
            'default_model' => 'gpt-5',
        ],
        'deepseek' => [
            'key_env' => 'DEEPSEEK_API_KEY',
            'model_env' => 'GEOVIS_DEEPSEEK_MODEL',
            'default_model' => 'deepseek-flash',
        ],
        'doubao' => [
            'key_env' => 'DOUBAO_ARK_API_KEY',
            'model_env' => 'GEOVIS_DOUBAO_MODEL',
            'default_model' => '',
        ],
    ];

    /**
     * Fold stored values into config where the environment did not
     * supply one. Guarded so a missing `settings` table (fresh install,
     * before migrate) or an unreachable database never breaks
     * boot/migrate/console: env-supplied values in config stay in
     * effect and the merge simply does not run.
     */
    public static function mergeIntoConfig(): void
    {
        try {
            if (! Schema::hasTable('settings')) {
                return;
            }

            // One query for every stored provider value; hydrating the
            // rows applies the `encrypted` cast (pluck/value would
            // return the raw ciphertext).
            $stored = Setting::query()
                ->where('key', 'like', 'providers.%')
                ->get()
                ->mapWithKeys(static fn (Setting $setting): array => [$setting->key => $setting->value])
                ->all();

            foreach (self::PROVIDERS as $provider => $meta) {
                if (! self::envProvides($provider, 'api_key') && isset($stored["providers.{$provider}.api_key"])) {
                    config(["geovis.providers.{$provider}.api_key" => $stored["providers.{$provider}.api_key"]]);
                }

                if (! self::envProvides($provider, 'model') && isset($stored["providers.{$provider}.model"])) {
                    config(["geovis.providers.{$provider}.model" => $stored["providers.{$provider}.model"]]);
                }
            }
        } catch (Throwable) {
            // Settings are an operator convenience, never load-bearing.
        }
    }

    /**
     * Whether the environment supplies this field (non-empty env var).
     * Callers must pass a known provider id.
     */
    public static function envProvides(string $provider, string $field): bool
    {
        $envName = $field === 'api_key'
            ? self::PROVIDERS[$provider]['key_env']
            : self::PROVIDERS[$provider]['model_env'];

        $value = env($envName);

        return is_string($value) && trim($value) !== '';
    }

    /**
     * The effective model id: env, else stored, else the config-file
     * default. Read live (not from config) so the accounts form shows
     * the current value even within the request that saved it.
     */
    public static function effectiveModel(string $provider): string
    {
        $envValue = env(self::PROVIDERS[$provider]['model_env']);
        if (is_string($envValue) && trim($envValue) !== '') {
            return trim($envValue);
        }

        return Setting::get("providers.{$provider}.model")
            ?? self::PROVIDERS[$provider]['default_model'];
    }

    /**
     * Where the effective value comes from: 'environment' | 'app' |
     * 'default' | 'not_set'. 'default' applies only to models with a
     * config-file default (GPT, DeepSeek); Doubao has none, so it
     * reports 'not_set' instead.
     */
    public static function source(string $provider, string $field): string
    {
        if (self::envProvides($provider, $field)) {
            return 'environment';
        }

        if (Setting::get("providers.{$provider}.{$field}") !== null) {
            return 'app';
        }

        if ($field === 'model' && self::PROVIDERS[$provider]['default_model'] !== '') {
            return 'default';
        }

        return 'not_set';
    }

    public static function hasStoredKey(string $provider): bool
    {
        return Setting::get("providers.{$provider}.api_key") !== null;
    }
}
