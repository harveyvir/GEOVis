<?php

use App\Http\Controllers\Api\V1\AnalysisController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CompetitorController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\ProbeController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\TokenController;
use App\Http\Controllers\Api\V1\TopicController;
use App\Http\Middleware\ValidateProjectScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

/*
|--------------------------------------------------------------------------
| REST API v1
|--------------------------------------------------------------------------
|
| Brand-scoped, per-assistant, never blended. Auth is Sanctum: Bearer
| tokens for programmatic clients (`POST /v1/tokens` issues one), and
| the session cookie for same-origin browser calls from the dashboard
| (Sanctum's stateful middleware is prepended to the `api` group in
| `bootstrap/app.php`).
|
| Every endpoint that takes `assistant` returns 400 on a missing or
| invalid value. The optional `project` query param is validated and
| ignored in v0.1 (reserved for multi-brand later).
|
*/
Route::prefix('v1')->group(function (): void {
    Route::post('/tokens', [TokenController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('api.v1.tokens.store');

    Route::middleware(['auth:sanctum', ValidateProjectScope::class])->group(function (): void {
        Route::delete('/tokens', [TokenController::class, 'destroy'])
            ->name('api.v1.tokens.destroy');

        Route::get('/brands', [BrandController::class, 'index'])
            ->name('api.v1.brands.index');
        Route::get('/brands/{brand}', [BrandController::class, 'show'])
            ->name('api.v1.brands.show');

        Route::get('/brands/{brand}/metrics', [AnalysisController::class, 'metrics'])
            ->name('api.v1.brands.metrics');
        Route::get('/brands/{brand}/gaps', [AnalysisController::class, 'gaps'])
            ->name('api.v1.brands.gaps');
        Route::get('/brands/{brand}/sources', [AnalysisController::class, 'sources'])
            ->name('api.v1.brands.sources');
        Route::get('/brands/{brand}/prompts', [AnalysisController::class, 'prompts'])
            ->name('api.v1.brands.prompts');
        Route::get('/brands/{brand}/runs', [AnalysisController::class, 'runs'])
            ->name('api.v1.brands.runs');
        Route::get('/brands/{brand}/answers/{run}', [AnalysisController::class, 'answer'])
            ->name('api.v1.brands.answers.show');
        Route::get('/brands/{brand}/topics', [TopicController::class, 'index'])
            ->name('api.v1.brands.topics');
        Route::get('/brands/{brand}/competitors', [CompetitorController::class, 'index'])
            ->name('api.v1.brands.competitors');
        Route::post('/brands/{brand}/competitors', [CompetitorController::class, 'store'])
            ->name('api.v1.brands.competitors.store');
        Route::post('/brands/{brand}/competitors/{competitor}/accept', [CompetitorController::class, 'accept'])
            ->name('api.v1.brands.competitors.accept');
        Route::post('/brands/{brand}/competitors/{competitor}/remove', [CompetitorController::class, 'remove'])
            ->name('api.v1.brands.competitors.remove');
        Route::get('/brands/{brand}/reports', [ReportController::class, 'index'])
            ->name('api.v1.brands.reports');
        Route::get('/brands/{brand}/reports/{report}', [ReportController::class, 'show'])
            ->name('api.v1.brands.reports.show');
        Route::get('/brands/{brand}/reports/{report}/export', [ReportController::class, 'export'])
            ->name('api.v1.brands.reports.export');
        Route::get('/brands/{brand}/export', [ExportController::class, 'export'])
            ->name('api.v1.brands.export');
        Route::post('/brands/{brand}/probe', [ProbeController::class, 'store'])
            ->name('api.v1.brands.probe');
    });
});
