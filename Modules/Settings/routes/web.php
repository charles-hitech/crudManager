<?php

use Illuminate\Support\Facades\Route;
use Modules\Settings\Http\Controllers\AppSettingsController;
use Modules\Settings\Http\Controllers\CronController;
use Modules\Settings\Http\Controllers\CrudBuilderController;
use Modules\Settings\Http\Controllers\DataProtectionController;
use Modules\Settings\Http\Controllers\CrudRecordController;
use Modules\Settings\Http\Controllers\DashboardWidgetsController;
use Modules\Settings\Http\Controllers\LaravelLogController;
use Modules\Settings\Http\Controllers\MigrateController;
use Modules\Settings\Http\Controllers\ProcessKillController;
use Modules\Settings\Http\Controllers\SchemaChangeController;
use Modules\Settings\Http\Controllers\SecurityScanController;
use Modules\Settings\Http\Controllers\SchemaToolsController;
use Modules\Settings\Http\Controllers\SchemaPageController;
use Modules\Settings\Http\Controllers\SettingsController;
use Modules\Settings\Http\Controllers\SystemMonitorController;
use Modules\Settings\Http\Controllers\WorkflowController;

// /settings has no page of its own any more: the first tab (General) opens.
Route::middleware('auth')->get('/settings', fn () => redirect('/settings/general'));

// Cron Jobs tab — menu key "settings-cron" (managed in Menu Manager).
Route::middleware(['auth', 'menu:settings-cron,read'])->group(function () {
    Route::get('/settings/cron', [CronController::class, 'index']);
    Route::post('/settings/cron', [CronController::class, 'save'])->middleware('menu:settings-cron,write');
    Route::post('/settings/cron/key', [CronController::class, 'saveKey'])->middleware(['menu:settings-cron,write', 'master.pin']);
    Route::post('/settings/cron/jobs', [CronController::class, 'store'])->middleware('menu:settings-cron,write');
    Route::delete('/settings/cron/jobs/{key}', [CronController::class, 'destroy'])->middleware(['menu:settings-cron,write', 'master.pin']);
});

// Workflow page (cron job status + errors) — menu key "workflow".
Route::middleware(['auth', 'menu:workflow,read'])->group(function () {
    Route::get('/workflow', [WorkflowController::class, 'index']);
    Route::post('/workflow/{key}/reset', [WorkflowController::class, 'reset'])->middleware('menu:workflow,write');
});

// Dashboard Widgets page — menu key "settings-dashboard".
Route::middleware(['auth', 'menu:settings-dashboard,read'])->group(function () {
    Route::get('/settings/dashboard-widgets', [DashboardWidgetsController::class, 'index']);
    Route::post('/settings/dashboard-widgets', [DashboardWidgetsController::class, 'save'])->middleware('menu:settings-dashboard,write');
    Route::post('/settings/dashboard-widgets/custom', [DashboardWidgetsController::class, 'storeCustom'])->middleware('menu:settings-dashboard,write');
    Route::put('/settings/dashboard-widgets/custom/{id}', [DashboardWidgetsController::class, 'updateCustom'])->middleware('menu:settings-dashboard,write');
    Route::delete('/settings/dashboard-widgets/custom/{id}', [DashboardWidgetsController::class, 'destroyCustom'])->middleware('menu:settings-dashboard,write');
    Route::post('/settings/dashboard-widgets/style', [DashboardWidgetsController::class, 'saveStyle'])->middleware('menu:settings-dashboard,write');
    Route::post('/settings/dashboard-widgets/reset', [DashboardWidgetsController::class, 'reset'])->middleware('menu:settings-dashboard,write');
});

// Socket tab (live updates): super admin only, menu key "settings-socket" (managed in Menu Manager).
Route::middleware(['auth', 'menu:settings-socket,read'])->group(function () {
    Route::get('/settings/socket', [\Modules\Settings\Http\Controllers\SocketController::class, 'index']);
    Route::post('/settings/reverb', [\Modules\Settings\Http\Controllers\ReverbSettingsController::class, 'save'])->middleware('menu:settings-socket,write');
    Route::post('/settings/reverb/companies', [\Modules\Settings\Http\Controllers\ReverbSettingsController::class, 'companies'])->middleware('menu:settings-socket,write');
    Route::post('/settings/reverb/status', [\Modules\Settings\Http\Controllers\ReverbSettingsController::class, 'status'])->middleware('menu:settings-socket,write');
    Route::post('/settings/reverb/test', [\Modules\Settings\Http\Controllers\ReverbSettingsController::class, 'test'])->middleware('menu:settings-socket,write');
    Route::post('/settings/reverb/{action}', [\Modules\Settings\Http\Controllers\ReverbSettingsController::class, 'control'])->whereIn('action', ['start', 'stop', 'restart'])->middleware(['menu:settings-socket,write', 'throttle:app-sensitive']);
});

// General Setting tab — menu key "settings-general".
Route::middleware(['auth', 'menu:settings-general,read'])->group(function () {
    Route::get('/settings/general', [AppSettingsController::class, 'general']);
    Route::post('/settings/general', [AppSettingsController::class, 'saveGeneral'])->middleware(['menu:settings-general,write', 'master.pin']);
    Route::post('/settings/general/reset', [AppSettingsController::class, 'resetGeneral'])->middleware(['menu:settings-general,write', 'master.pin']);
});

// Login Security menu (super admin only, MenuAccessService::SUPER_ONLY): every unauthorized attempt, the IP blacklist, block / unblock.
Route::middleware(['auth', 'menu:login-security,read'])->group(function () {
    Route::get('/settings/login-security', [\Modules\Settings\Http\Controllers\LoginSecurityController::class, 'index']);
    Route::middleware(['menu:login-security,write', 'throttle:app-sensitive'])->group(function () {
        Route::post('/settings/login-security/policy', [\Modules\Settings\Http\Controllers\LoginSecurityController::class, 'savePolicy'])->middleware('master.pin');
        Route::post('/settings/blocked-ips', [\Modules\Settings\Http\Controllers\BlockedIpController::class, 'store']);
        Route::delete('/settings/blocked-ips', [\Modules\Settings\Http\Controllers\BlockedIpController::class, 'destroy'])->middleware('master.pin');
        Route::post('/settings/trusted-ips', [\Modules\Settings\Http\Controllers\BlockedIpController::class, 'trust'])->middleware('master.pin');
        Route::delete('/settings/trusted-ips', [\Modules\Settings\Http\Controllers\BlockedIpController::class, 'untrust']);
    });
});

// Email settings sit beside the application settings on the General tab (menu key "settings-general").
Route::middleware(['auth', 'menu:settings-general,read'])->group(function () {
    Route::get('/settings/email', fn () => redirect('/settings/general'));
    Route::post('/settings/email', [AppSettingsController::class, 'saveEmail'])->middleware(['menu:settings-general,write', 'master.pin']);
    Route::post('/settings/email/reset', [AppSettingsController::class, 'resetEmail'])->middleware(['menu:settings-general,write', 'master.pin']);
    Route::post('/settings/email/test', [AppSettingsController::class, 'testEmail'])->middleware('menu:settings-general,write');
    Route::post('/settings/alert/test', [AppSettingsController::class, 'testAlert'])->middleware('menu:settings-general,write');
});

// AI Assistant tab: super admin only, menu key "settings-ai" (managed in Menu Manager). Saved for the company you are working in.
Route::middleware(['auth', 'menu:settings-ai,read'])->group(function () {
    Route::get('/settings/ai', [\Modules\Settings\Http\Controllers\AiAdminController::class, 'index']);
    Route::get('/settings/ai/status', [\Modules\Settings\Http\Controllers\AiAdminController::class, 'status']);
    Route::middleware(['menu:settings-ai,write', 'throttle:app-sensitive'])->group(function () {
        Route::post('/settings/ai', [\Modules\Settings\Http\Controllers\AiAdminController::class, 'save']);
        Route::post('/settings/ai/test', [\Modules\Settings\Http\Controllers\AiAdminController::class, 'test']);
        Route::post('/settings/ai/models', [\Modules\Settings\Http\Controllers\AiAdminController::class, 'models']);
    });
});

// Notifications tab (push): super admin only, menu key "settings-push" (managed in Menu Manager).
Route::middleware(['auth', 'menu:settings-push,read'])->group(function () {
    Route::get('/settings/push', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'index']);
    Route::get('/settings/push/broadcasts', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'broadcasts']);
    Route::middleware(['menu:settings-push,write', 'throttle:app-sensitive'])->group(function () {
        Route::post('/settings/push', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'save']);
        Route::post('/settings/push/sounds', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'storeSound']);
        Route::delete('/settings/push/sounds/{id}', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'destroySound'])->where('id', '[A-Za-z0-9_]+');
        Route::post('/settings/push/generate', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'generate']);
        Route::post('/settings/push/fcm', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'saveFcm']);
        Route::delete('/settings/push/fcm', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'removeFcm']);
        Route::post('/settings/push/fcm/check', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'checkFcm']);
        Route::post('/settings/push/test', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'test']);
        Route::post('/settings/push/send', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'send']);
        Route::post('/settings/push/devices', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'addDevice']);
        Route::delete('/settings/push/devices/{id}', [\Modules\Settings\Http\Controllers\PushAdminController::class, 'destroyDevice'])->whereNumber('id');
    });
});
// Bell inbox: every signed-in user reads and clears only their own notifications.
Route::middleware(['auth', 'throttle:app-monitor'])->group(function () {
    Route::get('/notifications/all', [\Modules\Settings\Http\Controllers\NotificationInboxController::class, 'page']);
    Route::get('/notifications', [\Modules\Settings\Http\Controllers\NotificationInboxController::class, 'index']);
    Route::post('/notifications/clear', [\Modules\Settings\Http\Controllers\NotificationInboxController::class, 'clear']);
    Route::post('/notifications/read', [\Modules\Settings\Http\Controllers\NotificationInboxController::class, 'read']);
});
// "My devices": any signed-in user with an allowed role manages only their own devices.
Route::middleware(['auth', 'throttle:app-general'])->group(function () {
    Route::get('/push/config', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'config']);
    Route::post('/push/subscribe', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'subscribe']);
    Route::post('/push/unsubscribe', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'unsubscribe']);
    Route::post('/push/signed-out', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'signedOut']);
    Route::patch('/push/devices/{id}', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'rename'])->whereNumber('id');
    Route::post('/push/test', [\Modules\Settings\Http\Controllers\PushDeviceController::class, 'test']);
});

// Security as its own menu (same page as the System Monitor tab) - menu key "security" (MenuAccessService::SUPER_ONLY).
Route::middleware(['auth', 'menu:security,read'])->get('/settings/security', [SystemMonitorController::class, 'security']);

// System Monitor (super admin only, view-only) — menu key "system-monitor" (MenuAccessService::SUPER_ONLY).
Route::middleware(['auth', 'menu:system-monitor,read'])->group(function () {
    Route::get('/settings/system-monitor', [SystemMonitorController::class, 'index']);
    Route::get('/settings/system-monitor/server', [SystemMonitorController::class, 'server']);
    Route::get('/settings/system-monitor/database', [SystemMonitorController::class, 'database']);
    Route::get('/settings/system-monitor/cron', [SystemMonitorController::class, 'cron']);
    Route::get('/settings/system-monitor/security', [SystemMonitorController::class, 'security']);
    Route::get('/settings/system-monitor/live', [SystemMonitorController::class, 'live'])->middleware('throttle:app-monitor');
    Route::get('/settings/system-monitor/processes', [SystemMonitorController::class, 'processes'])->middleware('throttle:app-monitor');
});

// Database Manage (sidebar menu "database-manage", super admin only): opens Migrations & schema directly.
Route::middleware(['auth', 'menu:database-manage,write'])->group(function () {
    Route::get('/settings/database-manage', [SchemaPageController::class, 'index']);
});

// Migrations & schema page + its JSON endpoints — system super admin only, off until switched on (auto-off after 10 min).
Route::middleware(['auth', 'menu:system-monitor,write'])->group(function () {
    Route::get('/settings/system-monitor/schema', fn () => redirect('/settings/database-manage')); // old address
    Route::get('/settings/system-monitor/security/status', [SecurityScanController::class, 'status'])->middleware('throttle:app-monitor');
    Route::get('/settings/system-monitor/security/finding', [SecurityScanController::class, 'finding'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/security/scan', [SecurityScanController::class, 'scan'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/security/baseline', [SecurityScanController::class, 'baseline'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/security/ignore', [SecurityScanController::class, 'ignore'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/security/unignore', [SecurityScanController::class, 'unignore'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/status', [MigrateController::class, 'status'])->middleware('throttle:app-monitor');
    Route::get('/settings/system-monitor/migrate/pending', [MigrateController::class, 'pending'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/lock', [MigrateController::class, 'lock'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/toggle', [MigrateController::class, 'toggle'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate', [MigrateController::class, 'run'])->middleware('throttle:app-sensitive');

    // Schema change card: writes a migration file (add column / add index / drop index / widen type); the run above applies it.
    Route::get('/settings/system-monitor/migrate/schema/tables', [SchemaChangeController::class, 'tables'])->middleware('throttle:app-monitor');
    Route::get('/settings/system-monitor/migrate/schema/table', [SchemaChangeController::class, 'table'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/preview', [SchemaChangeController::class, 'preview'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema', [SchemaChangeController::class, 'store'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/github', [SchemaChangeController::class, 'github'])->middleware('throttle:app-sensitive');

    // Import a CREATE TABLE (fills the create-table form), export a table, run a SELECT, delete picked rows: super admin + migrations switch on.
    Route::get('/settings/system-monitor/migrate/schema/tools/tables', [SchemaToolsController::class, 'tables'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/import', [SchemaToolsController::class, 'import'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/query', [SchemaToolsController::class, 'query'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/schema/search/columns', [SchemaToolsController::class, 'searchColumns'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/search/run', [SchemaToolsController::class, 'searchRun'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/rows/delete', [SchemaToolsController::class, 'deleteRows'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/schema/rows/show', [SchemaToolsController::class, 'showRow'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/rows/update', [SchemaToolsController::class, 'updateRow'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/query/export', [SchemaToolsController::class, 'exportQuery'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/export', [SchemaToolsController::class, 'export'])->middleware('throttle:app-sensitive');
    // Operations tab: table options / rename / copy / truncate / delete from / drop (master PIN, audit-logged).
    Route::get('/settings/system-monitor/migrate/schema/backup', [SchemaToolsController::class, 'backupIndex'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/backup/run', [SchemaToolsController::class, 'backupRun'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/settings', [SchemaToolsController::class, 'backupSettings'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/download', [SchemaToolsController::class, 'backupDownload'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/delete', [SchemaToolsController::class, 'backupDelete'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/delete-many', [SchemaToolsController::class, 'backupDeleteMany'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/prune', [SchemaToolsController::class, 'backupPrune'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/restore/inspect', [SchemaToolsController::class, 'restoreInspect'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/restore', [SchemaToolsController::class, 'restoreRun'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/schema/backup/restore/status', [SchemaToolsController::class, 'restoreStatus'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/backup/remote/settings', [SchemaToolsController::class, 'remoteSave'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/remote/test', [SchemaToolsController::class, 'remoteTest'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/schema/backup/remote/list', [SchemaToolsController::class, 'remoteList'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/backup/remote/push', [SchemaToolsController::class, 'remotePush'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/remote/pull', [SchemaToolsController::class, 'remotePull'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/remote/delete', [SchemaToolsController::class, 'remoteDelete'])->middleware('throttle:app-sensitive');
    Route::post('/settings/system-monitor/migrate/schema/backup/export', [SchemaToolsController::class, 'backupExport'])->middleware('throttle:app-sensitive');
    Route::get('/settings/system-monitor/migrate/schema/ops/info', [SchemaToolsController::class, 'opsInfo'])->middleware('throttle:app-monitor');
    Route::get('/settings/system-monitor/migrate/schema/ops/structure', [SchemaToolsController::class, 'opsStructure'])->middleware('throttle:app-monitor');
    Route::post('/settings/system-monitor/migrate/schema/ops/{action}', [SchemaToolsController::class, 'opsRun'])->where('action', 'rename|options|copy|truncate|delete|drop|column_change|column_drop')->middleware('throttle:app-sensitive');

    // Kill a MySQL process from the Running processes table (system super admin + master PIN, audit-logged).
    Route::post('/settings/system-monitor/processes/kill', [ProcessKillController::class, 'kill'])->middleware('throttle:app-sensitive');
});

// Laravel Log page — menu key "settings-log".
Route::middleware(['auth', 'menu:settings-log,read'])->group(function () {
    Route::get('/settings/laravel-log', [LaravelLogController::class, 'index']);
    Route::post('/settings/laravel-log/clear', [LaravelLogController::class, 'clear'])->middleware('menu:settings-log,write');
    Route::post('/settings/laravel-log/test', [LaravelLogController::class, 'test'])->middleware('menu:settings-log,write');
    Route::post('/settings/laravel-log/delete', [LaravelLogController::class, 'destroyEntries'])->middleware('menu:settings-log,write');
});

// Data Studio (system super admin only) — menu key "settings-data-studio" (MenuAccessService::SUPER_ONLY).
// Builder: pick a table and shape its screen. Runtime: /settings/data/{slug} is the screen a saved widget makes.
Route::middleware(['auth', 'menu:settings-data-studio,read'])->group(function () {
    Route::get('/settings/data-studio', [CrudBuilderController::class, 'index']);
    Route::get('/settings/data-studio/columns', [CrudBuilderController::class, 'columns'])->middleware('throttle:app-monitor');
    Route::post('/settings/data-studio/conditions/preview', [CrudBuilderController::class, 'conditionPreview'])->middleware('throttle:app-monitor');
    Route::get('/settings/data-studio/check', [CrudBuilderController::class, 'check'])->middleware('throttle:app-monitor');
    Route::get('/settings/data-studio/values', [CrudBuilderController::class, 'values'])->middleware('throttle:app-monitor');
    Route::post('/settings/data-studio/encrypt', [CrudBuilderController::class, 'encrypt'])->middleware(['menu:settings-data-studio,write', 'throttle:app-sensitive', 'master.pin']);
    Route::post('/settings/data-studio', [CrudBuilderController::class, 'store'])->middleware(['menu:settings-data-studio,write', 'throttle:app-sensitive']);
    Route::put('/settings/data-studio/{id}', [CrudBuilderController::class, 'update'])->whereNumber('id')->middleware(['menu:settings-data-studio,write', 'throttle:app-sensitive']);
    Route::delete('/settings/data-studio/{id}', [CrudBuilderController::class, 'destroy'])->whereNumber('id')->middleware(['menu:settings-data-studio,write', 'throttle:app-sensitive', 'master.pin']);

    // Data Protection: which columns are stored encrypted (system super admin, same gate as the builder).
    Route::get('/settings/data-protection', [DataProtectionController::class, 'index']);
    Route::post('/settings/data-protection/rescan', [DataProtectionController::class, 'rescan'])->middleware('throttle:app-sensitive');
    Route::get('/settings/data-protection/preview', [DataProtectionController::class, 'preview'])->middleware('throttle:app-monitor');
    Route::post('/settings/data-protection', [DataProtectionController::class, 'save'])->middleware(['menu:settings-data-studio,write', 'throttle:app-sensitive', 'master.pin']);
});

// The screens a saved widget makes: menu key "data-<slug>", granted per role in Roles & Permissions.
// CrudRecordController checks read access (list / view / lookup) or write access (add, edit, delete, status) itself.
Route::middleware(['auth'])->group(function () {
    Route::get('/settings/data/{slug}', [CrudRecordController::class, 'show']);
    Route::get('/settings/data/{slug}/list', [CrudRecordController::class, 'list'])->middleware('throttle:app-monitor');
    Route::get('/settings/data/{slug}/new', [CrudRecordController::class, 'formPage']);
    Route::get('/settings/data/{slug}/view/{id}', [CrudRecordController::class, 'viewPage']);
    Route::get('/settings/data/{slug}/records/{id}/details', [CrudRecordController::class, 'details'])->middleware('throttle:app-monitor');
    Route::get('/settings/data/{slug}/edit/{id}', [CrudRecordController::class, 'formPage']);
    Route::get('/settings/data/{slug}/records/{id}', [CrudRecordController::class, 'form'])->middleware('throttle:app-monitor');
    Route::get('/settings/data/{slug}/lookup/{column}', [CrudRecordController::class, 'lookup'])->middleware('throttle:app-monitor');
    Route::group([], function () {
        Route::post('/settings/data/{slug}/records', [CrudRecordController::class, 'store']);
        Route::put('/settings/data/{slug}/records/{id}', [CrudRecordController::class, 'update']);
        Route::delete('/settings/data/{slug}/records/{id}', [CrudRecordController::class, 'destroy'])->middleware('throttle:app-sensitive');
        Route::post('/settings/data/{slug}/status', [CrudRecordController::class, 'bulkStatus'])->middleware('throttle:app-sensitive');
        Route::post('/settings/data/{slug}/delete', [CrudRecordController::class, 'bulkDelete'])->middleware(['throttle:app-sensitive', 'master.pin']);
        Route::post('/settings/data/{slug}/records/{id}/toggle', [CrudRecordController::class, 'toggle'])->middleware('throttle:app-sensitive');
    });
});
