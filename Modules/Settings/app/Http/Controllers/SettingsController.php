<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Modules\Core\Services\ModeManager;

/** Renders the Settings page; each tab (General, Email, Cron, Socket, Notifications, AI) has its own controller for the data it shows. */
class SettingsController extends Controller
{
    public function index(Request $request, ModeManager $modeManager, string $tab = 'general')
    {
        return Inertia::render('Settings::Index', AppSettingsController::props() + [
            'tab' => $tab,
            'pageTitle' => 'Settings',
            'canWriteGeneral' => Gate::allows('menu-write', 'settings-general'),
            'canWriteEmail' => Gate::allows('menu-write', 'settings-general'),
            'userEmail' => $request->user()?->email,
            'canWrite' => Gate::allows('menu-write', 'settings-cron'),
        ]);
    }
}
