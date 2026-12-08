<?php

namespace App\Providers;

use App\Models\Brand;
use App\Services\GeoVis\PromptBank\PromptGeneratorInterface;
use App\Services\GeoVis\PromptBank\TemplatePromptGenerator;
use App\Services\GeoVis\ProviderSettings;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // P4: the default prompt generator is template-based (no LLM,
        // no network, no API keys). An LLM-backed generator plugs in
        // here later by rebinding this interface — PromptBankService's
        // stage 4 applies unchanged.
        $this->app->bind(PromptGeneratorInterface::class, TemplatePromptGenerator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Provider tokens: environment first, accounts-panel values as
        // fallback (see ProviderSettings). The merge reads env() at
        // boot, which works only because GEOVis never runs
        // `config:cache` — see the assumption documented there.
        ProviderSettings::mergeIntoConfig();

        // Keep navigation aligned with the current page and remember the
        // selection across pages without a brand parameter (e.g. Accounts).
        View::composer('layouts.navigation', function ($view): void {
            $brands = Brand::query()->orderBy('id')->get(['id', 'name']);
            $brand = request()->route('brand');
            if (! $brand instanceof Brand) {
                $brandId = request()->routeIs('dashboard') ? request()->query('brand') : null;
                $brandId ??= request()->hasSession() ? request()->session()->get('dashboard.brand_id') : null;
                $brand = $brands->firstWhere('id', $brandId) ?? $brands->first();
            }
            if ($brand instanceof Brand && request()->hasSession()) {
                request()->session()->put('dashboard.brand_id', $brand->id);
            }
            $view->with(['navBrand' => $brand, 'navBrands' => $brands]);
        });
    }
}
