<?php

use Illuminate\Support\Facades\Route;
use Modules\MenuManagement\Http\Controllers\MenuManagementController;

Route::middleware(['auth', 'menu:menu-manager,read'])->group(function () {
    Route::get('/menu-manager', [MenuManagementController::class, 'index']);
    Route::post('/menu-manager/save', [MenuManagementController::class, 'save'])->middleware('menu:menu-manager,write');
    Route::delete('/menu-manager/{key}', [MenuManagementController::class, 'destroy'])->where('key', '[a-z0-9-]+')->middleware(['menu:menu-manager,write', 'master.pin']);
});
