<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Modules\Core\Services\ModeManager;

/**
 * Settings page shell. The Integration Setting tab (ERPLY + Shopify connections) was removed together with those
 * modules; /settings now opens the General tab.
 */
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
            'settings' => (object) [],
            'canWrite' => Gate::allows('menu-write', 'settings'),
        ]);
    }
}
