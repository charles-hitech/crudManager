<?php

namespace Modules\Dashboard\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireMasterPin;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Services\ActivityLogger;
use Modules\Core\Services\ModeManager;
use Modules\Core\Support\CompanyDB;
use Modules\Dashboard\Support\AgentActions;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\AppSetting;

/**
 * Crud Manager Agent actions in two steps, both decided on the server (see AgentActions):
 *   propose: matches the phrase to a declared action and checks permissions. Reads are answered here; anything that
 *            changes data only returns a one-time token + a plain summary. Nothing has changed yet.
 *   confirm: re-checks the permission, verifies the user's master PIN (RequireMasterPin: 5 tries, then locked) and runs
 *            exactly what was proposed. The token is single use and tied to the user, company, mode and parameters.
 * A refusal is always a fixed relay text (AgentActions::RELAY), never AI text.
 */
class AgentActionController extends Controller
{
    private const TOKEN_TTL = 120;

    private function enabled(): void
    {
        abort_unless(AppSetting::voiceAgentEnabled(), 404);
    }

    private function menuField(string $key, string $col, string $fallback): string
    {
        try {
            return (string) (DB::table('menu_items')->where('menu_key', $key)->whereNull('deleted_at')->value($col) ?? $fallback);
        } catch (\Throwable) {
            return $fallback; // a lookup failure must not turn a refusal into an error page
        }
    }

    private function menuLabel(string $key): string
    {
        return $this->menuField($key, 'label', $key);
    }

    private function menuRoute(string $key): string
    {
        return $this->menuField($key, 'route', '/');
    }

    private function refuse(string $reason, string $menuKey, string $mode = '', string $phrase = '', ?int $userId = null)
    {
        try {
            app(ActivityLogger::class)->info("Crud Manager Agent refused an action ({$reason}) on {$menuKey}", 'agent', ['user_id' => $userId, 'phrase' => mb_substr($phrase, 0, 80)]);
        } catch (\Throwable) {
            // logging must never break the reply
        }
        $label = $this->menuLabel($menuKey);

        return response()->json([
            'ok' => false, 'kind' => 'relay', 'reason' => $reason,
            'text' => AgentActions::relay($reason, $label, $mode),
            'open' => ['label' => $label, 'route' => $this->menuRoute($menuKey)],
        ]);
    }

    public function propose(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $v = $request->validate(['phrase' => ['required', 'string', 'max:200'], 'pick' => ['nullable', 'string', 'max:80']]);
        $phrase = (string) $v['phrase'];
        $user = $request->user();
        $mode = $modeManager->getActiveMode();

        $hit = AgentActions::match($phrase);
        if (! $hit) {
            return $this->search($phrase, $user, $mode) ?? response()->json(['ok' => false, 'kind' => 'none']); // not an action: the agent answers as usual
        }
        $action = $hit['action'];
        if ($reason = AgentActions::denial($user, $action)) {
            return $this->refuse($reason, $action['menu'], $mode, $phrase, $user->id);
        }

        if (isset($hit['params']['noop'])) {
            return response()->json(['ok' => true, 'kind' => 'info', 'text' => $hit['params']['noop']]);
        }

        // Several jobs fit the words: the user picks one (the pick must be one of the offered keys, never free text).
        if (isset($hit['params']['choices'])) {
            $offered = $hit['params']['choices'];
            $picked = collect($offered)->firstWhere('key', $v['pick'] ?? null);
            if (! $picked) {
                return response()->json([
                    'ok' => true, 'kind' => 'choose',
                    'text' => 'Which one? '.count($offered).' cron jobs fit that name. Tap the one you mean.',
                    'choices' => array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'group' => $c['group']], $offered),
                ]);
            }
            $hit['params'] = $picked;
        }

        if ($action['verb'] === 'read') {
            $r = ($action['read'])($hit['params'], $user);
            if (! $r['found']) {
                return $this->refuse('not_found', $action['menu'], $mode, $phrase, $user->id);
            }
            // One button per place the record was found (when the record is found in several menus), each filtered to it.
            $hits = $r['hits'] ?? [['menu' => $action['menu'], 'filter' => $r['filter']]];
            $opens = [];
            foreach ($hits as $h) {
                $opens[$h['menu'].'|'.$h['filter']] = ['label' => $this->menuLabel($h['menu']), 'route' => $this->menuRoute($h['menu']).'?'.http_build_query([$action['redirect_param'] => $h['filter']])];
            }
            $opens = array_values($opens);

            return response()->json(['ok' => true, 'kind' => 'read', 'text' => $r['text'], 'open' => $opens[0], 'opens' => $opens]);
        }

        $token = Str::random(40);
        Cache::put($this->key($token), [
            'user' => $user->id, 'company' => CompanyDB::id() ?? 0, 'mode' => $mode,
            'id' => $hit['id'], 'params' => $hit['params'],
        ], self::TOKEN_TTL);

        return response()->json([
            'ok' => true, 'kind' => 'confirm', 'token' => $token, 'mode' => $mode, 'risk' => $action['risk'] ?? 'high',
            'summary' => ($action['summary'])($hit['params']).' ('.$mode.' mode)',
            'needs_pin' => true, 'expires_in' => self::TOKEN_TTL,
        ]);
    }

    /** "find ram in customers": opens that menu already filtered. Read-only: the agent never reads the rows. */
    private function search(string $phrase, $user, string $mode)
    {
        $intent = AgentActions::searchIntent($phrase);
        if (! $intent) {
            return null;
        }
        try {
            $menus = DB::table('menu_items')->where('is_active', 1)->whereNull('deleted_at')->whereIn('menu_key', AgentActions::SEARCHABLE)
                ->get(['menu_key', 'label', 'route'])->map(fn ($m) => ['key' => $m->menu_key, 'label' => $m->label, 'route' => $m->route])->all();
        } catch (\Throwable) {
            return null;
        }
        $access = app(MenuAccessService::class);
        $menu = AgentActions::resolveSearchMenu($intent['menuText'], $menus, fn ($k) => $access->canRead($user, $k));
        if (! $menu) {
            return null; // not a menu it can search (or none the user may read): the normal agent carries on
        }

        return response()->json([
            'ok' => true, 'kind' => 'read',
            'text' => 'Opening '.$menu['label'].' filtered to "'.$intent['query'].'" ('.$mode.' mode).',
            'open' => ['label' => $menu['label'], 'route' => $menu['route'].'?'.http_build_query(['search' => $intent['query']])],
        ]);
    }

    public function confirm(Request $request, ModeManager $modeManager)
    {
        $this->enabled();
        $token = (string) $request->validate(['token' => ['required', 'string', 'size:40']])['token'];
        $user = $request->user();
        $p = Cache::get($this->key($token));

        $action = is_array($p) ? (AgentActions::actions()[$p['id']] ?? null) : null;
        if (! $action || $p['user'] !== $user->id || $p['company'] !== (CompanyDB::id() ?? 0) || $p['mode'] !== $modeManager->getActiveMode()) {
            return response()->json(['ok' => false, 'kind' => 'expired', 'text' => 'This request expired. Ask the agent again.'], 410);
        }
        if ($reason = AgentActions::denial($user, $action)) {
            return $this->refuse($reason, $action['menu'], $p['mode'], '', $user->id);
        }
        // Wrong PIN: the response says so (and counts toward the lock); the token stays usable until it expires.
        if ($denied = RequireMasterPin::verify($request)) {
            return $denied;
        }

        Cache::forget($this->key($token)); // single use
        $text = ($action['run'])($p['params']);
        try {
            app(ActivityLogger::class)->info('Crud Manager Agent ran "'.$p['id'].'" ('.json_encode($p['params'], JSON_UNESCAPED_UNICODE).') for "'.$user->username.'"', 'agent', ['user_id' => $user->id]);
        } catch (\Throwable) {
            // the action already ran; a log failure must not hide that
        }

        return response()->json(['ok' => true, 'kind' => 'done', 'text' => $text, 'open' => ['label' => $this->menuLabel($action['menu']), 'route' => $this->menuRoute($action['menu'])]]);
    }

    private function key(string $token): string
    {
        return 'agent.action.'.$token;
    }
}
