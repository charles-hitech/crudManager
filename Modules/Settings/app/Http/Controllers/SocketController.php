<?php

namespace Modules\Settings\Http\Controllers;

use App\Support\ReverbSettings;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Modules\Company\Models\Company;
use Modules\Settings\Models\AppSetting;

/**
 * Settings > Socket tab (super admin only, menu key "settings-socket"): the live updates server, its connection
 * and the company-wise on/off switches. Saving / start / stop live in ReverbSettingsController.
 */
class SocketController extends Controller
{
    public function index()
    {
        return Inertia::render('Settings::Index', [
            'tab' => 'socket',
            'pageTitle' => 'Settings',
            'socket' => [
                'form' => ReverbSettings::form(),
                'available' => AppSetting::realtimeAvailable(),
                'canWrite' => Gate::allows('menu-write', 'settings-socket'),
                // Every company with its own switch (on unless the per-company key is '0').
                'companies' => Company::query()->orderBy('name')->get(['id', 'name', 'is_active'])
                    ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'is_active' => (bool) $c->is_active, 'enabled' => AppSetting::companyValue($c->id, 'reverb_enabled') !== '0'])
                    ->values()->all(),
            ],
        ]);
    }
}
