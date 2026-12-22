<?php

use Illuminate\Support\Facades\Route;
use Modules\Dashboard\Http\Controllers\AgentActionController;
use Modules\Dashboard\Http\Controllers\AnalyticsController;
use Modules\Dashboard\Http\Controllers\DashboardController;
use Modules\Dashboard\Http\Controllers\VoiceController;

Route::middleware(['auth', 'menu:dashboard,read'])->get('/', [DashboardController::class, 'index'])->name('dashboard');

Route::middleware(['auth', 'menu:analytics,read'])->group(function () {
    Route::get('/analytics', [AnalyticsController::class, 'index'])->name('analytics');
    Route::get('/analytics/export', [AnalyticsController::class, 'export'])->name('analytics.export');
});

// Crud Manager Agent (footer widget) data. Shown or hidden per company in Companies > Edit (checked in the controller),
// limited to 60 requests a minute, and each report needs the same menu permission as the page it summarises.
Route::middleware(['auth', 'throttle:app-general'])->prefix('voice')->name('voice.')->group(function () {
    // One menu's activity summary: the controller checks read access to that exact menu.
    Route::get('/menu', [VoiceController::class, 'menu'])->name('menu');
    // Questions the agent cannot match, answered by the company's own AI service (Settings > General > AI assistant). 10 a minute per user.
    Route::post('/ask', [VoiceController::class, 'ask'])->middleware('throttle:10,1')->name('ask');
    // Agent actions: propose (read answers / write proposals) and confirm (Master PIN, runs it). Permissions and PIN are checked in the controller.
    Route::post('/action/propose', [AgentActionController::class, 'propose'])->middleware('throttle:60,1')->name('action.propose');
    Route::post('/action/confirm', [AgentActionController::class, 'confirm'])->middleware('throttle:10,1')->name('action.confirm');
    Route::middleware('menu:dashboard,read')->group(function () {
        Route::get('/status', [VoiceController::class, 'status'])->name('status');
        Route::get('/overview', [VoiceController::class, 'overview'])->name('overview');
    });
    // Cron jobs (active / off / why): the Workflow page's menu.
    Route::get('/cron', [VoiceController::class, 'cron'])->middleware('menu:workflow,read')->name('cron');
    // How a setting / process works plus its live on/off state (no secrets): readable with the Settings menu.
    Route::get('/guide', [VoiceController::class, 'guide'])->middleware('menu:settings,read')->name('guide');
    // Security scan and System Monitor summaries: super admin only (checked in the controller, like those pages).
    Route::get('/security', [VoiceController::class, 'security'])->middleware('menu:security,read')->name('security');
    Route::get('/monitor', [VoiceController::class, 'monitor'])->middleware('menu:system-monitor,read')->name('monitor');
    Route::get('/database', [VoiceController::class, 'database'])->middleware('menu:database-manage,read')->name('database');
    Route::get('/protection', [VoiceController::class, 'protection'])->middleware('menu:security,read')->name('protection');
    Route::get('/attacks', [VoiceController::class, 'attacks'])->middleware('menu:security,read')->name('attacks');
    Route::middleware('menu:analytics,read')->group(function () {
        Route::get('/daily', [VoiceController::class, 'daily'])->name('daily');
        Route::get('/companies', [VoiceController::class, 'companies'])->name('companies');
        Route::get('/analytics', [VoiceController::class, 'analytics'])->name('analytics');
    });
});
