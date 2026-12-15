<?php

use Illuminate\Support\Facades\Route;
use Modules\ModeManagement\Http\Controllers\ModeManagementController;

Route::middleware(['auth', 'menu:mode-switch,read'])->group(function () {
    Route::get('/mode', [ModeManagementController::class, 'index']);
    Route::post('/mode/switch', [ModeManagementController::class, 'switchMode'])->middleware(['menu:mode-switch,write', 'throttle:app-sensitive']);
    Route::post('/mode/toggle-cron', [ModeManagementController::class, 'toggleCron'])->middleware('menu:mode-switch,write');
    Route::post('/mode/reset', [ModeManagementController::class, 'reset'])->middleware(['menu:mode-switch,write', 'throttle:app-sensitive']);
});
