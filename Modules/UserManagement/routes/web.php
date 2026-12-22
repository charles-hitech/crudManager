<?php

use Illuminate\Support\Facades\Route;
use Modules\UserManagement\Http\Controllers\ProfileController;
use Modules\UserManagement\Http\Controllers\RoleController;
use Modules\UserManagement\Http\Controllers\UserManagementController;

Route::middleware(['auth', 'menu:users,read'])->group(function () {
    Route::get('/users', [UserManagementController::class, 'index']);
    Route::post('/users/store', [UserManagementController::class, 'store'])->middleware('menu:users,write');
    Route::post('/users/toggle', [UserManagementController::class, 'toggle'])->middleware('menu:users,write');
    Route::post('/users/delete', [UserManagementController::class, 'destroy'])->middleware('menu:users,write');
    Route::post('/users/restore', [UserManagementController::class, 'restore'])->middleware('menu:users,write');
});

// Edit/update only need login: users may always edit their own profile; the controller
// enforces 'users' write access for editing anyone else.
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::post('/profile', [ProfileController::class, 'update']);
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar']);
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('throttle:app-sensitive');
    // Anything that checks a password, PIN or code is rate limited.
    Route::middleware('throttle:app-sensitive')->group(function () {
        Route::post('/profile/password', [ProfileController::class, 'changePassword']);
        Route::post('/profile/master/reveal', [ProfileController::class, 'revealMaster']);
        Route::post('/profile/master', [ProfileController::class, 'saveMaster']);
        Route::post('/profile/two-factor/enable', [ProfileController::class, 'twoFactorEnable']);
        Route::post('/profile/two-factor/confirm', [ProfileController::class, 'twoFactorConfirm']);
        Route::post('/profile/two-factor/disable', [ProfileController::class, 'twoFactorDisable']);
        Route::post('/profile/two-factor/recovery', [ProfileController::class, 'twoFactorRecovery']);
        Route::post('/profile/allowed-ips', [ProfileController::class, 'saveAllowedIps']);
    });
    Route::post('/login-alert/confirm', [ProfileController::class, 'loginAlertConfirm'])->middleware('throttle:app-sensitive');
    Route::post('/login-alert/deny', [ProfileController::class, 'loginAlertDeny'])->middleware('throttle:app-sensitive');
    Route::post('/profile/sign-out-others', [ProfileController::class, 'signOutOthers'])->middleware('throttle:app-sensitive');
    Route::get('/profile/two-factor/setup', [ProfileController::class, 'twoFactorSetup']);
    Route::post('/profile/two-factor/cancel', [ProfileController::class, 'twoFactorCancel']);
    // Master password box (PinField): status + live check. Under /users so it works before the app is configured.
    Route::get('/users/master-pin/status', [ProfileController::class, 'pinStatus']);
    Route::post('/users/master-pin/check', [ProfileController::class, 'pinCheck'])->middleware('throttle:app-sensitive');
    Route::get('/users/edit', [UserManagementController::class, 'edit']);
    Route::get('/users/check-unique', [UserManagementController::class, 'checkUnique']);
    Route::post('/users/update', [UserManagementController::class, 'update']);
});

Route::middleware(['auth', 'menu:roles,read'])->group(function () {
    Route::get('/roles', [RoleController::class, 'index']);
    Route::get('/roles/check-name', [RoleController::class, 'checkName'])->middleware('menu:roles,write');
    Route::post('/roles/store', [RoleController::class, 'store'])->middleware('menu:roles,write');
    Route::post('/roles/update', [RoleController::class, 'update'])->middleware('menu:roles,write');
    Route::post('/roles/toggle', [RoleController::class, 'toggle'])->middleware('menu:roles,write');
    Route::post('/roles/delete', [RoleController::class, 'destroy'])->middleware('menu:roles,write');
    Route::post('/roles/restore', [RoleController::class, 'restore'])->middleware('menu:roles,write');
});
