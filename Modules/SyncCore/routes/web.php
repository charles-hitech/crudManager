<?php

use Illuminate\Support\Facades\Route;
use Modules\SyncCore\Http\Controllers\LogsController;

Route::middleware('auth')->group(function () {
    Route::get('/logs', [LogsController::class, 'index'])->middleware('menu:logs,read')->name('logs.index');
});
