<?php

namespace Modules\Dashboard\Support;

use App\Models\User;
use App\Support\CronJobs;
use Modules\MenuManagement\Services\MenuAccessService;
use Modules\Settings\Models\AppSetting;

/**
 * What the Crud Manager Agent may DO, besides answering. Nothing here is learned or guessed: an action exists only when it is
 * declared in actions(). The AI service (if on) never picks or runs one.
 *
 *   verb 'read'  : looks one record up, replies from a fixed template and offers "Open <menu>" filtered to that record.
 *                  Needs read access to the menu, no PIN.
 *   any other    : add / update / delete / status. Runs only when the Master allows it: the user may use a master
 *                  PIN, has write access to the menu and types the right PIN at confirm (AgentActionController).
 *                  Otherwise nothing runs and a fixed relay message (RELAY) is returned.
 *
 * To teach the agent a new menu action, add one entry to actions(). tests/Feature/AgentActionsTest.php checks the shape.
 */
final class AgentActions
{
    /** Fixed texts for "not allowed". {menu} is the menu label. Same wording every time, never written by an AI. */
    public const RELAY = [
        'unknown' => 'The agent cannot do this. Please use {menu} directly.',
        'no_read' => 'You do not have permission to view {menu}. Ask an administrator for access.',
        'no_write' => 'You do not have permission to change {menu}. You can open it to view only.',
        'no_pin' => 'This action needs Master approval. Ask a super admin to enable and set your Master PIN, or do it from {menu} yourself.',
        'not_found' => 'Nothing was found for that in {mode} mode. Check the spelling, or open {menu} and search.',
    ];

    /** Things the agent never does, even with the right PIN: if a phrase names one, it is refused with the "unknown" relay. */
    public const NEVER = ['password', 'master pin', 'api key', 'secret', 'token', 'migrate', 'migration', 'restore', 'kill process', 'delete company', 'drop table', 'truncate'];

    /** @return array<string, array<string, mixed>> */
    public static function actions(): array
    {
        return [
            'cron.toggle' => [
                'menu' => 'settings-cron',
                'verb' => 'status',
                'risk' => 'high',
                'aliases' => ['cron', 'cron job', 'cron jobs', 'job', 'jobs', 'scheduled job', 'schedule', 'turn off', 'turn on', 'switch off', 'switch on', 'disable', 'enable'],
                'parse' => [self::class, 'parseCronToggle'],
                'summary' => fn (array $p): string => ($p['on'] ? 'Turn ON' : 'Turn OFF').' the cron job "'.$p['label'].'"'.($p['group'] !== '' ? ' ('.$p['group'].')' : ''),
                'run' => [self::class, 'runCronToggle'],
            ],
        ];
    }

    /** First matching action for a phrase: ['id', 'action', 'params'], or null. A NEVER word anywhere blocks everything. */
    public static function match(string $phrase): ?array
    {
        $q = ' '.trim(preg_replace('/[^a-z0-9#]+/', ' ', strtolower($phrase))).' ';
        foreach (self::NEVER as $word) {
            if (str_contains($q, ' '.$word.' ') || str_contains($q, ' '.$word)) {
                return null;
            }
        }
        $best = null;
        $bestLen = 0;
        foreach (self::actions() as $id => $a) {
            $params = ($a['parse'])($phrase);
            if ($params === null) {
                continue;
            }
            foreach ($a['aliases'] as $alias) {
                $len = strlen($alias);
                if ($len > $bestLen && str_contains($q, ' '.$alias.' ')) {
                    $best = ['id' => $id, 'action' => $a, 'params' => $params];
                    $bestLen = $len;
                }
            }
        }

        return $best;
    }

    // ---- generic "search in <menu>" (read-only redirect) ----------------------------------------------------------

    /**
     * Menus whose list page reads ?search=. The agent only opens the page with the filter: it never reads the rows
     * itself, so no personal data goes through the agent. tests/Feature/AgentMenuCoverageTest.php checks each page.
     */
    public const SEARCHABLE = [];

    /** "find ram in customers", "search for 10234 in orders menu" -> ['query' => ..., 'menuText' => ...]; null otherwise. */
    public static function searchIntent(string $phrase): ?array
    {
        $p = trim(preg_replace('/\s+/', ' ', $phrase));
        foreach (self::NEVER as $word) {
            if (stripos($p, $word) !== false) {
                return null;
            }
        }
        if (preg_match('/\b(?:search|find|look\s*up|lookup|filter|khoj|khojnu)\s+(?:for\s+)?(.+?)\s+(?:in|on|from|inside|under|within)\s+(?:the\s+)?(.+?)(?:\s+(?:menu|page|tab))?\s*$/iu', $p, $m)) {
            [$q, $menu] = [$m[1], $m[2]];
        } elseif (preg_match('/\b(?:search|find|filter)\s+(?:the\s+)?(.+?)\s+(?:menu|page|tab)?\s*for\s+(.+)$/iu', $p, $m)) {
            [$menu, $q] = [$m[1], $m[2]];
        } else {
            return null;
        }
        // Only plain search text: letters, digits and a few separators, so nothing odd ends up in the address.
        $q = trim(preg_replace('/[^\p{L}\p{N} @._#\-]+/u', ' ', $q));
        $q = trim(preg_replace('/\s+/', ' ', $q));

        return mb_strlen($q) >= 2 && mb_strlen($q) <= 60 ? ['query' => $q, 'menuText' => strtolower(trim($menu))] : null;
    }

    /**
     * The searchable menu the text names, among the menus this user may read. $menus = rows of [key, label, route].
     * The longest label found in the text wins ("purchase orders" before "orders").
     *
     * @param  list<array{key: string, label: string, route: string}>  $menus
     */
    public static function resolveSearchMenu(string $menuText, array $menus, callable $canRead): ?array
    {
        $norm = fn (string $t): string => ' '.trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($t))).' ';
        $stem = fn (string $t): string => preg_replace('/(?<=[a-z])s /', ' ', $t); // "customers " -> "customer "
        $text = $stem($norm($menuText));
        $best = null;
        $len = 0;
        foreach ($menus as $m) {
            if (! in_array($m['key'], self::SEARCHABLE, true) || ! $canRead($m['key'])) {
                continue;
            }
            foreach ([$m['label'], str_replace('-', ' ', $m['key'])] as $name) {
                $n = $stem($norm($name));
                if (strlen($n) > $len && str_contains($text, $n)) {
                    $best = $m;
                    $len = strlen($n);
                }
            }
        }

        return $best;
    }

    /** The relay text for a reason, with the menu label (and mode) filled in. */
    public static function relay(string $reason, string $menuLabel, string $mode = ''): string
    {
        return str_replace(['{menu}', '{mode}'], [$menuLabel, $mode], self::RELAY[$reason] ?? self::RELAY['unknown']);
    }

    /**
     * Why this user may NOT run the action (a RELAY key), or null when allowed. Read needs read access; every other verb
     * needs a usable master PIN and write access.
     */
    public static function denial(User $user, array $action): ?string
    {
        $access = app(MenuAccessService::class);
        if ($action['verb'] === 'read') {
            foreach ($action['menus'] ?? [$action['menu']] as $m) {
                if ($access->canRead($user, $m)) {
                    return null;
                }
            }

            return 'no_read';
        }
        if (! $user->canUseMasterPin() || ! $user->hasMasterPin()) {
            return 'no_pin';
        }

        return $access->canWrite($user, $action['menu']) ? null : 'no_write';
    }

    // ---- cron.toggle (status, needs Master PIN) ------------------------------------------------------------------

    /** "turn off the orders pull cron" -> job + on/off. Null when no job name or no clear on/off word is in the phrase. */
    public static function parseCronToggle(string $phrase): ?array
    {
        $q = ' '.trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($phrase))).' ';
        // A question ("which cron jobs are off", "show jobs that are off") is a report, not a command.
        if (preg_match('/ (which|what|whats|list|show|why|how|any|are|is|tell|status|many) /', $q)) {
            return null;
        }
        $off = (bool) preg_match('/ (off|disable|disabled|stop|pause|deactivate) /', $q);
        $on = (bool) preg_match('/ (on|enable|enabled|start|resume|activate) /', $q);
        if ($off === $on) {
            return null;
        }
        // The words that name the job: what is left after the command words, compared with each job's name and group.
        $stop = ['turn', 'switch', 'off', 'on', 'the', 'a', 'my', 'please', 'cron', 'job', 'jobs', 'schedule', 'scheduled', 'disable', 'disabled', 'enable', 'enabled', 'stop', 'start', 'pause', 'resume', 'activate', 'deactivate', 'it', 'of', 'for', 'to'];
        $stem = fn (string $w): string => strlen($w) > 3 ? preg_replace('/s$/', '', $w) : $w;
        $tokens = array_values(array_filter(array_map($stem, array_diff(explode(' ', trim($q)), $stop)), fn ($w) => strlen($w) >= 3));
        if (! $tokens) {
            return null;
        }
        $found = [];
        foreach (CronJobs::jobs() as $j) {
            $words = array_map($stem, explode(' ', trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($j['label'].' '.$j['group'])))));
            $all = true;
            foreach ($tokens as $t) {
                if (! array_filter($words, fn ($w) => str_contains($w, $t))) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                $found[] = ['key' => $j['key'], 'label' => (string) $j['label'], 'group' => (string) $j['group'], 'on' => $on, 'now' => CronJobs::enabled($j)];
            }
        }
        if (! $found) {
            return null;
        }

        // Only jobs that would really change: turning OFF lists the ones that are on, turning ON the ones that are off.
        $change = array_values(array_filter($found, fn ($c) => $c['now'] !== $on));
        if (! $change) {
            $names = implode(', ', array_map(fn ($c) => '"'.$c['label'].'"'.($c['group'] !== '' ? ' ('.$c['group'].')' : ''), array_slice($found, 0, 5)));

            return ['noop' => (count($found) === 1 ? 'The cron job ' : 'All matching cron jobs: ').$names.(count($found) === 1 ? ' is' : ' are').' already '.($on ? 'on' : 'off').'. Nothing to change.'];
        }
        $found = array_map(fn ($c) => array_diff_key($c, ['now' => 1]), $change);

        // One job: go on. Several jobs share the name (e.g. the same word in several groups): the user picks one.
        return count($found) === 1 ? $found[0] : ['choices' => array_slice($found, 0, 8), 'on' => $on];
    }

    public static function runCronToggle(array $p): string
    {
        $job = collect(CronJobs::jobs())->firstWhere('key', $p['key']);
        if (! $job) {
            return 'That cron job no longer exists. Nothing was changed.';
        }
        if (CronJobs::enabled($job) === (bool) $p['on']) {
            return 'The cron job "'.$p['label'].'" is already '.($p['on'] ? 'on' : 'off').'. Nothing was changed.';
        }
        AppSetting::setMany(["cron_{$p['key']}_enabled" => $p['on'] ? '1' : '0']);

        return 'Done. The cron job "'.$p['label'].'" is now '.($p['on'] ? 'on' : 'off').'.';
    }
}
