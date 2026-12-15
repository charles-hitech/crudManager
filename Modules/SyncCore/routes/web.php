<?php

use Illuminate\Support\Facades\Route;
use Modules\SyncCore\Http\Controllers\LogsController;

// The ERPLY sync pages (Sync History, Sync Records) and the cron URL routes were removed with the ERPLY module.
Route::middleware('auth')->group(function () {
    Route::get('/logs', [LogsController::class, 'index'])->middleware('menu:logs,read')->name('logs.index');
});
