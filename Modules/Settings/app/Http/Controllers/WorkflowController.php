<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\CronJobs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

/** Workflow: status of every cron job (last run, last error, error count). */
class WorkflowController extends Controller
{
    public function index(Request $request)
    {
        return Inertia::render('Settings::Workflow/Index', [
            'pageTitle' => 'Workflow',
            'jobs' => CronJobs::props(false)['jobs'],
            'errorsOnly' => $request->boolean('errors'),
            'alertAfter' => CronJobs::ALERT_AFTER,
            'canWrite' => Gate::allows('menu-write', 'workflow'),
        ]);
    }

    public function reset(string $key)
    {
        abort_unless(collect(CronJobs::jobs())->contains('key', $key), 404);
        CronJobs::resetErrors($key);

        return back()->with('flash_message', 'Error count cleared.')->with('flash_type', 'success');
    }
}
