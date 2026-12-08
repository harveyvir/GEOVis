<?php

use App\Http\Controllers\BrandController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProbeScheduleController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PromptBankController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : view('welcome');
});

Route::post('/locale', [LocaleController::class, 'update'])->name('locale.update');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/brands', [BrandController::class, 'index'])->name('brands.index');
    Route::get('/brands/create', [OnboardingController::class, 'create'])->name('brands.create');
    Route::get('/brands/{brand}/edit', [BrandController::class, 'edit'])->name('brands.edit');
    Route::patch('/brands/{brand}', [BrandController::class, 'update'])->name('brands.update');
    Route::delete('/brands/{brand}', [BrandController::class, 'destroy'])->name('brands.destroy');

    // Dashboard (P5 — GEOly-style UI over the metrics API).
    Route::get('/dashboard', [DashboardController::class, 'overview'])->name('dashboard');
    Route::get('/dashboard/accounts', [DashboardController::class, 'accounts'])->name('dashboard.accounts');
    Route::post('/dashboard/accounts/tokens', [DashboardController::class, 'storeTokens'])->name('dashboard.accounts.tokens.store');
    Route::post('/dashboard/accounts/run-agent', [DashboardController::class, 'runAgentCollection'])->name('dashboard.accounts.agent.run');
    Route::post('/dashboard/accounts/{account}/open-browser', [DashboardController::class, 'openBrowser'])->name('dashboard.accounts.open-browser');
    Route::get('/dashboard/accounts/{account}/session', [DashboardController::class, 'accountSession'])->name('dashboard.accounts.session');
    Route::get('/dashboard/brands/{brand}/answers', [DashboardController::class, 'answers'])->name('dashboard.answers');
    Route::get('/dashboard/brands/{brand}/answers/{run}', [DashboardController::class, 'answer'])->name('dashboard.answers.show');
    Route::get('/dashboard/brands/{brand}/sources', [DashboardController::class, 'sources'])->name('dashboard.sources');
    Route::get('/dashboard/brands/{brand}/gaps', [DashboardController::class, 'gaps'])->name('dashboard.gaps');
    Route::get('/dashboard/brands/{brand}/competitors', [DashboardController::class, 'competitors'])->name('dashboard.competitors');
    Route::post('/dashboard/brands/{brand}/competitors', [DashboardController::class, 'addCompetitor'])->name('dashboard.competitors.store');
    Route::post('/dashboard/brands/{brand}/competitors/{competitor}/accept', [DashboardController::class, 'acceptCompetitor'])->name('dashboard.competitors.accept');
    Route::post('/dashboard/brands/{brand}/competitors/{competitor}/remove', [DashboardController::class, 'removeCompetitor'])->name('dashboard.competitors.remove');
    Route::get('/dashboard/brands/{brand}/prompts', [DashboardController::class, 'prompts'])->name('dashboard.prompts');
    Route::post('/dashboard/brands/{brand}/prompts', [PromptBankController::class, 'store'])->name('dashboard.prompts.store');
    Route::delete('/dashboard/brands/{brand}/prompts/bulk', [PromptBankController::class, 'destroySelected'])->name('dashboard.prompts.bulk-destroy');
    Route::patch('/dashboard/brands/{brand}/prompts/{prompt}', [PromptBankController::class, 'update'])->name('dashboard.prompts.update');
    Route::delete('/dashboard/brands/{brand}/prompts/{prompt}', [PromptBankController::class, 'destroy'])->name('dashboard.prompts.destroy');
    Route::post('/dashboard/brands/{brand}/prompts/import', [PromptBankController::class, 'import'])->name('dashboard.prompts.import');
    Route::get('/dashboard/brands/{brand}/prompts/export', [PromptBankController::class, 'export'])->name('dashboard.prompts.export');
    Route::get('/dashboard/brands/{brand}/reports', [DashboardController::class, 'reports'])->name('dashboard.reports');
    Route::post('/dashboard/brands/{brand}/probe', [DashboardController::class, 'probe'])->name('dashboard.probe');
    Route::post('/dashboard/brands/{brand}/schedules', [ProbeScheduleController::class, 'store'])->name('dashboard.schedules.store');
    Route::patch('/dashboard/brands/{brand}/schedules/{schedule}', [ProbeScheduleController::class, 'toggle'])->name('dashboard.schedules.toggle');
    Route::delete('/dashboard/brands/{brand}/schedules/{schedule}', [ProbeScheduleController::class, 'destroy'])->name('dashboard.schedules.destroy');
    Route::post('/dashboard/brands/{brand}/discovery', [DashboardController::class, 'discoverCompetitors'])->name('dashboard.competitors.discover');

    // Onboarding wizard (3 steps: brand → terms/topics → bank review).
    Route::get('/onboarding', [OnboardingController::class, 'create'])->name('onboarding.create');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');
    Route::get('/onboarding/{brand}/topics', [OnboardingController::class, 'editTopics'])->name('onboarding.topics');
    Route::post('/onboarding/{brand}/topics', [OnboardingController::class, 'updateTopics'])->name('onboarding.topics.update');
    Route::get('/onboarding/{brand}/bank', [OnboardingController::class, 'showBank'])->name('onboarding.bank');
    Route::post('/onboarding/{brand}/bank', [OnboardingController::class, 'updateBank'])->name('onboarding.bank.update');
    Route::post('/onboarding/{brand}/activate', [OnboardingController::class, 'activate'])->name('onboarding.activate');
    // Resume/remove an incomplete setup (no active bank version).
    Route::post('/onboarding/{brand}/retry-fetch', [OnboardingController::class, 'retryFetch'])->name('onboarding.retry-fetch');
    Route::delete('/onboarding/{brand}', [OnboardingController::class, 'destroyIncomplete'])->name('onboarding.destroy');
});

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
