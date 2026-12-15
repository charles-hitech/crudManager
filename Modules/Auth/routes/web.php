<?php

use Illuminate\Support\Facades\Route;
use Modules\Auth\Http\Controllers\AuthController;

Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::get('/login/two-factor', [AuthController::class, 'showTwoFactor']);
Route::post('/login/two-factor', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:app-login');
Route::get('/login/accent', [AuthController::class, 'accent'])->middleware('throttle:app-login');
Route::get('/logout', [AuthController::class, 'logout']);
Route::post('/logout', [AuthController::class, 'logout']);
