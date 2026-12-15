<?php

use Illuminate\Support\Facades\Route;
use Modules\Company\Http\Controllers\CompanyController;

Route::middleware('auth')->post('/company/switch', [CompanyController::class, 'switch']);
Route::middleware('auth')->post('/company/accent', [CompanyController::class, 'accent']);

Route::middleware(['auth', 'menu:companies,read'])->group(function () {
    Route::get('/companies', [CompanyController::class, 'index']);
    Route::post('/companies/store', [CompanyController::class, 'store'])->middleware('menu:companies,write');
    Route::post('/companies/update', [CompanyController::class, 'update'])->middleware('menu:companies,write');
    Route::post('/companies/toggle', [CompanyController::class, 'toggle'])->middleware(['menu:companies,write', 'master.pin']);
    // Company database (create / test / migrate / activate): super admin only, throttled.
    // Hidden unless config('tenancy.visible') (TENANCY_VISIBLE=true).
    if (config('tenancy.visible')) {
        Route::post('/companies/database', [CompanyController::class, 'database'])->middleware(['menu:companies,write', 'throttle:app-sensitive', 'master.pin:action=test']);
    }
    // Maintenance (super admin + master password); throttled so the PIN cannot be guessed here.
    Route::middleware(['menu:companies,write', 'throttle:app-sensitive', 'master.pin'])->group(function () {
        Route::post('/companies/toggle-down', [CompanyController::class, 'toggleDown']);
        Route::post('/companies/update-down', [CompanyController::class, 'updateDown']);
        Route::post('/companies/system-down', [CompanyController::class, 'systemDown']);
        Route::post('/companies/system-update-down', [CompanyController::class, 'systemUpdateDown']);
    });
    Route::post('/companies/delete', [CompanyController::class, 'destroy'])->middleware(['menu:companies,write', 'master.pin']);
    Route::post('/companies/restore', [CompanyController::class, 'restore'])->middleware('menu:companies,write');
});
