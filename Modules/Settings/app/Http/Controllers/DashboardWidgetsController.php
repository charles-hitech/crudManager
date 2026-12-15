<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Core\Services\ModeManager;
use Modules\Dashboard\Support\DashboardWidgets;
use Modules\Dashboard\Support\WidgetSources;

/** Settings -> Dashboard Widgets: choose which dashboard blocks show, and in what order. */
class DashboardWidgetsController extends Controller
{
    public function index(ModeManager $modeManager)
    {
        return Inertia::render('Settings::DashboardWidgets/Index', [
            'pageTitle' => 'Dashboard Widgets',
            'widgets' => DashboardWidgets::config(),
            'groups' => DashboardWidgets::GROUPS,
            'sources' => WidgetSources::meta($modeManager->getActiveMode()),
            'icons' => WidgetSources::ICONS,
            'tones' => WidgetSources::TONES,
            'canWrite' => Gate::allows('menu-write', 'settings-dashboard'),
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'widgets' => ['required', 'array'],
            'widgets.*.id' => ['required', 'string', Rule::in(DashboardWidgets::ids())],
            'widgets.*.enabled' => ['required', 'boolean'],
        ]);
        DashboardWidgets::save($data['widgets']);

        return back()->with('flash_message', 'Dashboard widgets saved.')->with('flash_type', 'success');
    }

    public function storeCustom(Request $request)
    {
        $def = WidgetSources::sanitize($request->all());
        $defs = DashboardWidgets::customDefs();
        $id = 'custom_'.Str::lower(Str::random(8));
        $defs[$id] = ['id' => $id] + $def;
        DashboardWidgets::saveCustomDefs($defs);

        return back()->with('flash_message', 'Widget added.')->with('flash_type', 'success');
    }

    public function updateCustom(Request $request, string $id)
    {
        $defs = DashboardWidgets::customDefs();
        abort_unless(isset($defs[$id]), 404);
        $defs[$id] = ['id' => $id] + WidgetSources::sanitize($request->all());
        DashboardWidgets::saveCustomDefs($defs);

        return back()->with('flash_message', 'Widget updated.')->with('flash_type', 'success');
    }

    public function destroyCustom(string $id)
    {
        $defs = DashboardWidgets::customDefs();
        abort_unless(isset($defs[$id]), 404);
        unset($defs[$id]);
        DashboardWidgets::saveCustomDefs($defs);

        return back()->with('flash_message', 'Widget deleted.')->with('flash_type', 'success');
    }

    public function reset()
    {
        DashboardWidgets::reset();

        return back()->with('flash_message', 'Dashboard widgets reset to default.')->with('flash_type', 'success');
    }
}
