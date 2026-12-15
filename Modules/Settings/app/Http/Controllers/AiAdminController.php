<?php

namespace Modules\Settings\Http\Controllers;

use App\Http\Middleware\RequireMasterPin;
use App\Support\Llm\AgentLanguages;
use App\Support\Llm\LlmChain;
use App\Support\Llm\LlmProviders;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Support\CompanyDB;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SchemaAudit;

/**
 * Settings > AI Assistant tab (super admin only, menu key "settings-ai"): the AI services that answer the questions the
 * SyncCare Agent cannot match, in priority order, for the company you are working in. When a service hits its free limit
 * (or refuses its key) the next one answers, see App\Support\Llm\LlmChain. Keys are stored encrypted and never sent back.
 * Every change is written to the Activity Log (category "ai") without any key.
 */
class AiAdminController extends Controller
{
    public const MAX_SERVICES = 5;

    public function index()
    {
        $c = AppSetting::aiConfig();

        return Inertia::render('Settings::Index', [
            'tab' => 'ai',
            'pageTitle' => 'Settings',
            'ai' => [
                'canWrite' => Gate::allows('menu-write', 'settings-ai'),
                'company_name' => app(CurrentCompany::class)->current()?->name,
                'enabled' => $c['enabled'], 'daily_limit' => $c['daily_limit'], 'max_services' => self::MAX_SERVICES,
                'language' => $c['language'],
                'languages' => collect(AppSetting::aiLanguageRows())->map(fn ($l, $code) => ['code' => $code] + $l)->values(),
                'max_custom' => AgentLanguages::MAX_CUSTOM,
                'services' => self::publicServices(), 'providers' => LlmProviders::all(),
            ],
        ]);
    }

    /** Live state of every saved service (ready, or resting until a time), polled by the tab. */
    public function status()
    {
        return response()->json(['services' => self::publicServices()]);
    }

    /** @return list<array{provider: string, model: string, enabled: bool, has_key: bool, state: string, until: ?int, code: ?string}> never any key */
    private static function publicServices(): array
    {
        $cid = (int) (CompanyDB::id() ?? 0);

        return array_map(fn ($e) => [
            'provider' => $e['provider'], 'model' => $e['model'], 'enabled' => $e['enabled'], 'has_key' => $e['key_enc'] !== '',
        ] + LlmChain::status($cid, $e['provider']), AppSetting::aiStoredChain());
    }

    /**
     * Save this company's AI assistant: the ordered services (top = tried first) and the company-wide switch and daily cap.
     * A blank key keeps the stored one of that service.
     */
    public function save(Request $request)
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'daily_limit' => ['required', 'integer', 'min:1', 'max:5000'],
            'language' => ['nullable', 'string', 'max:3'],
            'languages' => ['nullable', 'array', 'max:'.(count(AgentLanguages::all()) + AgentLanguages::MAX_CUSTOM)],
            'languages.*.code' => ['required', 'string', 'max:3'],
            'languages.*.name' => ['nullable', 'string', 'max:40'],
            'languages.*.native' => ['nullable', 'string', 'max:40'],
            'languages.*.tag' => ['nullable', 'string', 'max:10'],
            'languages.*.custom' => ['nullable', 'boolean'],
            'languages.*.enabled' => ['nullable', 'boolean'],
            'services' => ['nullable', 'array', 'max:'.self::MAX_SERVICES],
            'services.*.provider' => ['required', 'distinct', Rule::in(array_keys(LlmProviders::all()))],
            'services.*.model' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9._:\/-]*$/'],
            'services.*.api_key' => ['nullable', 'string', 'max:400'],
            'services.*.remove_key' => ['nullable', 'boolean'],
            'services.*.enabled' => ['nullable', 'boolean'],
        ]);

        $stored = collect(AppSetting::aiStoredChain())->keyBy('provider');
        $list = [];
        $keyChanged = [];
        foreach ($data['services'] ?? [] as $s) {
            $p = $s['provider'];
            $keyEnc = $stored[$p]['key_enc'] ?? '';
            $new = trim((string) ($s['api_key'] ?? ''));
            if ($new !== '') {
                $keyEnc = AppSetting::encrypt($new);
                $keyChanged[] = $p;
            } elseif (! empty($s['remove_key'])) {
                $keyEnc = '';
                $keyChanged[] = $p;
            }
            $list[] = ['provider' => $p, 'model' => trim((string) ($s['model'] ?? '')), 'key_enc' => $keyEnc, 'enabled' => array_key_exists('enabled', $s) ? (bool) $s['enabled'] : true];
        }
        // Deleting a service, removing a saved key and switching a service (or the whole assistant) on or off need the master password.
        // Order, model, daily limit, adding a service and replacing a key do not. Checked here, so the browser cannot skip it.
        $sensitive = self::sensitiveChanges(AppSetting::aiStoredChain(), $list, AppSetting::aiConfig()['enabled'], $request->boolean('enabled'));
        if ($sensitive && ($denied = RequireMasterPin::verify($request))) {
            SchemaAudit::record($request, 'ai', 'pin_failed', 'AI assistant not changed: master password missing or wrong ('.implode(', ', $sensitive).')', [], ActivityLogger::WARNING);

            return $denied;
        }
        $usable = array_filter($list, fn ($e) => $e['enabled'] && $e['key_enc'] !== '');
        if ($request->boolean('enabled') && ! $usable) {
            return back()->withErrors(['services' => 'Add at least one service that is switched on and has an API key before turning the AI assistant on.']);
        }

        // Languages: built-ins can be switched off, custom ones added or deleted. Nothing sent = keep what is saved.
        $langSave = [];
        if (array_key_exists('languages', $data)) {
            $rows = collect($data['languages'] ?? []);
            $customIn = $rows->filter(fn ($l) => ! empty($l['custom']))->values()->all();
            $custom = AgentLanguages::cleanCustom($customIn);
            if (count($custom) !== count($customIn)) {
                return back()->withErrors(['languages' => 'A custom language is not valid. Use a 2-3 letter code (not already used), a name with letters only, and a speech tag like ne-NP.']);
            }
            $hidden = $rows->filter(fn ($l) => array_key_exists('enabled', $l) && ! $l['enabled'])->pluck('code')->map(fn ($c) => (string) $c)->values()->all();
            $langSave = ['ai_lang_custom' => json_encode($custom), 'ai_lang_hidden' => json_encode($hidden)];
            $offered = AgentLanguages::enabled($hidden, $custom);
        } else {
            $offered = AppSetting::aiLanguages();
        }
        $defaultLang = (string) ($data['language'] ?? AgentLanguages::DEFAULT);
        if (! isset($offered[$defaultLang])) {
            return back()->withErrors(['language' => 'The default language must be one of the languages that are switched on.']);
        }

        AppSetting::setMany([
            'ai_enabled' => $request->boolean('enabled') ? '1' : '0',
            'ai_daily_limit' => (string) $data['daily_limit'],
            'ai_language' => $defaultLang,
            'ai_providers' => json_encode($list),
        ] + $langSave);
        // Whatever the admin just edited gets a fresh chance at once (new key, new model, switched back on).
        $cid = (int) (CompanyDB::id() ?? 0);
        foreach ($list as $e) {
            LlmChain::clear($cid, $e['provider']);
        }
        SchemaAudit::record($request, 'ai', 'settings_saved', 'AI assistant settings saved', [
            'enabled' => $request->boolean('enabled') ? 'yes' : 'no', 'language' => $defaultLang, 'languages_on' => implode(',', array_keys($offered)), 'order' => implode(' > ', array_column($list, 'provider')), 'keys_changed' => implode(',', $keyChanged),
        ], ActivityLogger::WARNING);

        return back()->with('flash_message', 'AI assistant saved for this company.')->with('flash_type', 'success');
    }

    /**
     * What this save does that needs the master password: deleted services, removed keys, services switched on / off,
     * and the whole assistant switched on / off. Empty = nothing sensitive.
     *
     * @param  list<array{provider: string, model: string, key_enc: string, enabled: bool}>  $stored
     * @param  list<array{provider: string, model: string, key_enc: string, enabled: bool}>  $new
     * @return list<string>
     */
    public static function sensitiveChanges(array $stored, array $new, bool $wasEnabled, bool $nowEnabled): array
    {
        $out = [];
        $newBy = collect($new)->keyBy('provider');
        foreach ($stored as $old) {
            $p = $old['provider'];
            $cur = $newBy[$p] ?? null;
            if ($cur === null) {
                $out[] = 'deleted '.$p;

                continue;
            }
            if ($old['key_enc'] !== '' && $cur['key_enc'] === '') {
                $out[] = 'key removed from '.$p;
            }
            if ($old['enabled'] !== $cur['enabled']) {
                $out[] = $p.($cur['enabled'] ? ' switched on' : ' switched off');
            }
        }
        if ($wasEnabled !== $nowEnabled) {
            $out[] = 'assistant '.($nowEnabled ? 'switched on' : 'switched off');
        }

        return $out;
    }

    /** Asks one saved service a short question so the admin sees at once whether its key and model work. */
    public function test(Request $request)
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(array_keys(LlmProviders::all()))],
            'model' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9._:\/-]*$/'], // the model typed in the form (may not be saved yet)
        ]);
        $entry = collect(AppSetting::aiConfig()['chain'])->firstWhere('provider', $data['provider']);
        $provider = LlmProviders::get($data['provider']);
        if (! $provider || ! $entry || $entry['key'] === '') {
            return response()->json(['ok' => false, 'message' => 'Save an API key for this service first, then test.']);
        }
        // Test what is in the form: the saved key with the model shown on screen (blank = the service's default), so a new model can be checked before saving.
        $typed = array_key_exists('model', $data) ? trim((string) $data['model']) : $entry['model'];
        $model = $typed !== '' ? $typed : LlmProviders::defaultModel($data['provider']);
        $r = $provider->chat($entry['key'], $model, 'Reply with the single word: ready.', [['role' => 'user', 'content' => 'Are you working?']], 20);
        if ($r['ok']) {
            LlmChain::clear((int) (CompanyDB::id() ?? 0), $data['provider']);
        }

        // A wrong model name is the most common slip: say which name was tried so it can be fixed (a model name is not a secret).
        $message = 'Connected: the AI answered (model "'.$model.'").';
        if (! $r['ok']) {
            $message = $r['error'].' (model "'.$model.'")'.(($r['detail'] ?? '') !== '' ? ' The service says: '.$r['detail'] : '');
            if (($r['code'] ?? '') === 'model') {
                $message .= ' Use "Load models" and pick another name, then Save and Test again.';
            }
        }

        return response()->json(['ok' => $r['ok'], 'message' => $message]);
    }

    /** The models the saved key can use, so the admin picks a real name. */
    public function models(Request $request)
    {
        $data = $request->validate(['provider' => ['required', Rule::in(array_keys(LlmProviders::all()))]]);
        $entry = collect(AppSetting::aiConfig()['chain'])->firstWhere('provider', $data['provider']);
        $provider = LlmProviders::get($data['provider']);
        if (! $provider || ! $entry || $entry['key'] === '') {
            return response()->json(['ok' => false, 'models' => [], 'error' => 'Save an API key for this service first.']);
        }

        return response()->json($provider->models($entry['key']));
    }
}
