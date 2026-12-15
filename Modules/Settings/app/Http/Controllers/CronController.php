<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use App\Support\CronJobs;
use Cron\CronExpression;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Core\Services\ActivityLogger;
use Modules\Settings\Models\AppSetting;

/** Settings -> Cron Jobs: edit built-in schedules, add/remove custom ones (command or URL), custom intervals. */
class CronController extends Controller
{
    public function index()
    {
        return Inertia::render('Settings::Index', [
            'tab' => 'cron',
            'pageTitle' => 'Settings',
            'cron' => CronJobs::props(Gate::allows('menu-write', 'settings-cron')),
            'canWrite' => Gate::allows('menu-write', 'settings-cron'),
        ]);
    }

    /** Save enabled / interval / cron expression for every job (and name / URL of custom jobs). */
    public function save(Request $request)
    {
        $request->validate(['jobs' => ['required', 'array']]);

        $values = [];
        $errors = [];
        $defs = CronJobs::customDefs();

        // Final name of every job as submitted: built-ins keep theirs, custom jobs may be renamed.
        $final = [];
        foreach (CronJobs::jobs() as $j) {
            $sub = ! empty($j['custom']) ? trim((string) $request->input('jobs.'.$j['key'].'.label', '')) : '';
            $final[$j['key']] = $sub !== '' ? $sub : $j['label'];
        }
        $counts = array_count_values(array_map('mb_strtolower', $final));

        foreach (CronJobs::jobs() as $job) {
            $row = $request->input('jobs.'.$job['key']);
            if (! is_array($row)) {
                continue;
            }
            $minutes = (int) ($row['minutes'] ?? $job['minutes']);
            if (! CronJobs::validMinutes($minutes)) {
                $errors["jobs.{$job['key']}.minutes"] = $job['label'].': use 1-59 minutes, or whole hours (60, 120 ... 1440).';
            }
            $expr = trim((string) ($row['expr'] ?? ''));
            if ($expr !== '' && ! CronExpression::isValidExpression($expr)) {
                $errors["jobs.{$job['key']}.expr"] = $job['label'].': invalid cron expression.';
            }
            $seconds = (int) ($row['seconds'] ?? 0);
            if ($seconds !== 0 && ! in_array($seconds, config('cron_jobs.seconds'), true)) {
                $errors["jobs.{$job['key']}.seconds"] = $job['label'].': seconds must be one of '.implode(', ', config('cron_jobs.seconds')).'.';
            }
            $values["cron_{$job['key']}_enabled"] = ! empty($row['enabled']) ? '1' : '0';
            $values["cron_{$job['key']}_seconds"] = (string) $seconds;
            $values["cron_{$job['key']}_minutes"] = (string) $minutes;
            $values["cron_{$job['key']}_expr"] = $expr;

            if (empty($job['custom'])) {
                continue;
            }

            $label = $final[$job['key']];
            if (($counts[mb_strtolower($label)] ?? 0) > 1) {
                $errors["jobs.{$job['key']}.label"] = "A cron job named \"{$label}\" already exists. Use a unique name.";
            }

            $url = trim((string) ($row['url'] ?? $job['url'] ?? ''));
            if (($job['type'] ?? '') === 'url' && ! preg_match('#^https?://\S+$#i', $url)) {
                $errors["jobs.{$job['key']}.url"] = $label.': enter a full http(s) URL.';
            }

            foreach ($defs as &$d) {
                if ($d['key'] === $job['key']) {
                    $d['label'] = Str::limit($label, 80, '');
                    $d['group'] = CronJobs::cleanGroup($row['group'] ?? $d['group'] ?? null);
                    if (($d['type'] ?? '') === 'url') {
                        $d['url'] = $url;
                        $d['send_key'] = ! empty($row['send_key']);
                    }
                }
            }
            unset($d);
        }

        if ($errors) {
            return back()->withErrors($errors);
        }

        // Switching a job on or off needs the master password; changing only intervals/names does not.
        $switched = collect(CronJobs::jobs())->contains(
            fn ($j) => isset($values["cron_{$j['key']}_enabled"]) && ($values["cron_{$j['key']}_enabled"] === '1') !== CronJobs::enabled($j)
        );
        if ($switched && ($denied = RequireMasterPin::verify($request))) {
            return $denied;
        }

        AppSetting::setMany($values);
        CronJobs::saveCustomDefs($defs);

        return back()->with('flash_message', 'Cron schedule saved.')->with('flash_type', 'success');
    }

    /** Add a custom job: a whitelisted sync command, or a full URL to call, plus its own schedule. */
    public function store(Request $request)
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'group' => ['nullable', 'string', 'max:40'],
            'type' => ['required', Rule::in(['command', 'url'])],
            'command' => ['required_if:type,command', 'nullable', Rule::in(array_keys(CronJobs::allowedCommands()))],
            'url' => ['required_if:type,url', 'nullable', 'url:http,https', 'max:500'],
            'send_key' => ['nullable', 'boolean'],
            'minutes' => ['required', 'integer', function ($attr, $v, $fail) {
                if (! CronJobs::validMinutes((int) $v)) {
                    $fail('Use 1-59 minutes, or whole hours (60, 120 ... 1440).');
                }
            }],
            'expr' => ['nullable', 'string', 'max:100', function ($attr, $v, $fail) {
                if (trim((string) $v) !== '' && ! CronExpression::isValidExpression(trim($v))) {
                    $fail('Invalid cron expression.');
                }
            }],
            'seconds' => ['nullable', 'integer', Rule::in(array_merge([0], config('cron_jobs.seconds')))],
        ]);

        $label = trim($data['label']);
        if (CronJobs::labelTaken($label)) {
            return back()->withErrors(['label' => "A cron job named \"{$label}\" already exists. Use a unique name."]);
        }

        $def = ['key' => 'custom_'.Str::lower(Str::random(6)), 'label' => $label, 'group' => CronJobs::cleanGroup($data['group'] ?? null), 'type' => $data['type']];
        if ($data['type'] === 'url') {
            $def['url'] = trim($data['url']);
            $def['send_key'] = (bool) ($data['send_key'] ?? false);
        } else {
            $def['command'] = $data['command'];
        }

        $defs = CronJobs::customDefs();
        $defs[] = $def;
        CronJobs::saveCustomDefs($defs);
        // A new job always starts OFF. Switching it on is a separate step that asks for the master password.
        AppSetting::setMany([
            "cron_{$def['key']}_enabled" => '0',
            "cron_{$def['key']}_minutes" => (string) $data['minutes'],
            "cron_{$def['key']}_seconds" => (string) ((int) ($data['seconds'] ?? 0)),
            "cron_{$def['key']}_expr" => trim((string) ($data['expr'] ?? '')),
        ]);

        return back()->with('flash_message', 'Cron job added (switched off). Turn it on with its switch; that asks for your master password.')->with('flash_type', 'success');
    }

    /** Set (or clear, to fall back to .env) the key that protects the cron URLs. */
    public function saveKey(Request $request)
    {
        $data = $request->validate(['access_key' => ['nullable', 'string', 'min:16', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/']]);
        $key = trim((string) ($data['access_key'] ?? ''));

        // Each company has its own key; the same key on two companies would run URL crons for the wrong one.
        if ($key !== '') {
            $owner = CronJobs::companyForKey($key);
            if ($owner && $owner !== AppSetting::companyId()) {
                return back()->withErrors(['access_key' => 'This key is already used by another company. Generate a different one.']);
            }
        }

        try {
            AppSetting::setMany(['cron_access_key' => $key === '' ? null : AppSetting::encrypt($key)]);
            // Read it back the way the app will use it: a key that cannot be read later is never reported as saved.
            if ($key !== '' && AppSetting::getSecret('cron_access_key') !== $key) {
                throw new \RuntimeException('the saved key could not be read back (check APP_KEY and the app_settings table)');
            }
        } catch (\Throwable $e) {
            app(ActivityLogger::class)->error('Cron access key save failed: '.$e->getMessage(), 'cron');

            return back()->withErrors(['access_key' => 'Key could not be saved: '.$e->getMessage()]);
        }

        return back()->with('flash_message', $key === '' ? 'Cron access key cleared (using .env value, if any).' : 'Cron access key saved. Update your URL crons with the new key.')->with('flash_type', 'success');
    }

    public function destroy(string $key)
    {
        $defs = array_filter(CronJobs::customDefs(), fn ($d) => $d['key'] !== $key);
        CronJobs::saveCustomDefs($defs);
        AppSetting::setMany(["cron_{$key}_enabled" => '0']);

        return back()->with('flash_message', 'Cron job removed.')->with('flash_type', 'success');
    }
}
