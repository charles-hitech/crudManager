<?php

namespace Modules\Dashboard\Support;

use App\Support\CronJobs;
use App\Support\RequestLimits;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\SecurityStore;

/**
 * "How does it work" answers for the SyncCare Agent: a short explanation, numbered steps, where to change it,
 * and the CURRENT state of the matching settings.
 *
 * Privacy: live rows only carry on/off flags, counts and public numbers. Keys, passwords, PINs, tokens, hosts and
 * e-mail addresses are never read here (see tests/Feature/AgentGuideTest.php).
 */
class AgentGuide
{
    /** Topic order is also the fallback order when a phrase only names an area ("security", "features"). */
    private const TOPICS = [
        'security' => [
            'title' => 'Security settings',
            'summary' => 'Security is layered: login limits, two-factor, a master PIN for dangerous actions, an optional IP allow-list, encrypted columns and a file-tamper scan.',
            'steps' => [
                'A super admin decides per company which protections users may use (two-factor, master PIN, IP restriction).',
                'Each user turns them on in their own Profile > Security box; two-factor can also be made mandatory.',
                'Dangerous actions (migrations, deleting cron jobs, password changes) ask for the master PIN and are rate limited.',
                'Data Protection encrypts chosen database columns; the Security scan watches key files for changes.',
            ],
            'menu' => ['security', 'Security', '/settings/system-monitor/security'],
            'aliases' => ['security', 'security setting', 'security settings', 'secure'],
        ],
        'two_factor' => [
            'title' => 'Two-factor login',
            'summary' => 'Two-factor adds a one-time code after the password so a stolen password alone cannot log in.',
            'steps' => [
                'A super admin allows two-factor for the company (Settings > General).',
                'Optionally they make it required, so users without it are asked to set it up at next login.',
                'The user scans the QR code in Profile > Security with an authenticator app.',
                'At login, after the password, the app code is checked; the check is rate limited.',
            ],
            'menu' => ['settings-general', 'General Setting', '/settings'],
            'aliases' => ['two factor', '2fa', 'two step', 'authenticator', 'otp'],
        ],
        'master_pin' => [
            'title' => 'Master PIN',
            'summary' => 'The master PIN is a second confirmation for dangerous actions, even for a logged-in admin.',
            'steps' => [
                'A super admin allows the master PIN for the company (Settings > General).',
                'Each user sets their own PIN in Profile > Security; it is stored hashed, never readable.',
                'Actions like deleting a cron job, killing a database process or running migrations ask for the PIN first.',
                'Repeated wrong PINs are throttled.',
            ],
            'menu' => ['settings-general', 'General Setting', '/settings'],
            'aliases' => ['master pin', 'pin', 'confirm pin', 'secret pin'],
        ],
        'ip_restriction' => [
            'title' => 'IP restriction',
            'summary' => 'IP restriction lets a user log in only from approved IP addresses.',
            'steps' => [
                'A super admin allows IP restriction for the company (Settings > General).',
                'A list of allowed IPs is saved on the user in User Management.',
                'On every request the visitor IP is compared with that list; others are refused.',
            ],
            'menu' => ['settings-general', 'General Setting', '/settings'],
            'aliases' => ['ip restriction', 'ip whitelist', 'ip allow', 'allowed ip', 'whitelist'],
        ],
        'login_limits' => [
            'title' => 'Login and request limits',
            'summary' => 'Every request type has a per-minute limit per IP, so guessing passwords or hammering the server is blocked.',
            'steps' => [
                'Four groups exist: login / 2FA, sensitive actions, system monitor polling and general requests.',
                'A super admin sets each number in Settings > General (limits are between 1 and 1000 a minute).',
                'Over the limit, the server answers "too many requests" until the minute passes.',
            ],
            'menu' => ['settings-general', 'General Setting', '/settings'],
            'aliases' => ['rate limit', 'rate limits', 'throttle', 'login limit', 'request limit', 'login security', 'brute force'],
        ],
        'data_protection' => [
            'title' => 'Data Protection (encryption)',
            'summary' => 'Data Protection finds columns that hold personal or secret data and lets you encrypt them in the database.',
            'steps' => [
                'Rescan lists columns that look sensitive (emails, phones, tokens, and so on).',
                'You tick the columns to encrypt; real values are only shown after a master-PIN reveal.',
                'Save encrypts existing rows and keeps new rows encrypted.',
                'A banner warns when new risky columns appear while monitoring is on.',
            ],
            'menu' => ['settings-data-protection', 'Data Protection', '/settings/data-protection'],
            'aliases' => ['data protection', 'encryption', 'encrypt', 'encrypted columns', 'privacy'],
        ],
        'security_scan' => [
            'title' => 'Security scan',
            'summary' => 'The security scan fingerprints important project files and tells you when one changes unexpectedly.',
            'steps' => [
                'Run a scan: every tracked file gets a hash.',
                'Accept a clean scan as the baseline (needs a recent scan).',
                'Later scans compare against the baseline; changed, new or missing files are listed as findings.',
                'You can ignore a finding you trust, or accept it into the baseline.',
            ],
            'menu' => ['security', 'Security', '/settings/system-monitor/security'],
            'aliases' => ['security scan', 'scan', 'tamper', 'baseline', 'file scan', 'malware'],
        ],
        'backup' => [
            'title' => 'Database backup',
            'summary' => 'Backups export the company database to a file, optionally compressed and copied to a remote server, with old copies removed automatically.',
            'steps' => [
                'Pick what to include in Database Manage > Backup.',
                'Run a backup now, or let the scheduled job do it.',
                'If remote backup is on, the file is also uploaded to the configured server.',
                'Old backups are pruned by "keep count" and "keep days".',
            ],
            'menu' => ['database-manage', 'Database Manage', '/settings/database-manage'],
            'aliases' => ['backup', 'backups', 'db backup', 'database backup', 'restore'],
        ],
        'features' => [
            'title' => 'Project feature settings',
            'summary' => 'Features are switched on or off per company: live updates, the voice agent, e-mail, dashboard refresh and push notifications.',
            'steps' => [
                'Live updates (Socket) push changes to open pages; when off, pages poll instead.',
                'The voice agent (this assistant) is shown or hidden per company.',
                'E-mail sending needs the mail group enabled; the dashboard can auto refresh.',
                'Each switch is saved per company, so one company can differ from another.',
            ],
            'menu' => ['settings-general', 'General Setting', '/settings'],
            'aliases' => ['feature', 'features', 'feature setting', 'feature settings', 'project feature', 'general setting', 'general settings', 'settings', 'realtime', 'socket', 'live update', 'voice agent'],
        ],
        'cron' => [
            'title' => 'Cron jobs',
            'summary' => 'Cron jobs run housekeeping tasks (log clearing, backups, security scans) on a schedule without anyone clicking.',
            'steps' => [
                'The server runs one scheduler every minute.',
                'Each job has its own schedule and an on/off switch (Settings > Cron Jobs).',
                'A job is off when its switch is off.',
                'Results and errors show in Workflow.',
            ],
            'menu' => ['settings-cron', 'Cron Jobs', '/settings/cron'],
            'aliases' => ['cron', 'cron job', 'cron jobs', 'scheduler', 'schedule', 'scheduled'],
        ],
    ];

    /** @return array<string, array> */
    public static function topics(): array
    {
        return self::TOPICS;
    }

    public static function resolve(?string $slug): string
    {
        return array_key_exists((string) $slug, self::TOPICS) ? (string) $slug : 'security';
    }

    /** Topic for a spoken / typed phrase: the longest alias found in it wins; none found -> null. */
    public static function topicFor(?string $phrase): ?string
    {
        $q = ' '.trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $phrase))).' ';
        $best = null;
        $len = 0;
        foreach (self::TOPICS as $slug => $t) {
            foreach (array_merge([$slug], $t['aliases']) as $alias) {
                $a = ' '.trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower($alias))).' ';
                if (strlen($a) > $len && str_contains($q, $a)) {
                    $best = $slug;
                    $len = strlen($a);
                }
            }
        }

        return $best;
    }

    /** @return array{topic:string,title:string,summary:string,steps:list<string>,open:array{key:string,label:string,route:string},rows:list<array{k:string,v:string,tone:string}>} */
    public function build(string $slug): array
    {
        $slug = self::resolve($slug);
        $t = self::TOPICS[$slug];

        return [
            'topic' => $slug,
            'title' => $t['title'],
            'summary' => $t['summary'],
            'steps' => $t['steps'],
            'open' => ['key' => $t['menu'][0], 'label' => $t['menu'][1], 'route' => $t['menu'][2]],
            'rows' => $this->status($slug),
        ];
    }

    private static function flag(string $label, bool $on, string $onText = 'On', string $offText = 'Off', bool $warnWhenOff = false): array
    {
        return ['k' => $label, 'v' => $on ? $onText : $offText, 'tone' => $on ? 'ok' : ($warnWhenOff ? 'warn' : '')];
    }

    /** Live state for a topic: flags, counts and public numbers only. */
    private function status(string $slug): array
    {
        $rules = fn () => [
            self::flag('Two-factor allowed', AppSetting::ruleOn('allow_two_factor')),
            self::flag('Two-factor required', AppSetting::get('require_two_factor') === '1', 'Required', 'Optional'),
            self::flag('Master PIN allowed', AppSetting::ruleOn('allow_master_pin')),
            self::flag('IP restriction allowed', AppSetting::ruleOn('allow_ip_restriction')),
        ];
        $limits = function () {
            $rows = [];
            foreach (RequestLimits::GROUPS as $limiter => [, , $label]) {
                $rows[] = ['k' => $label, 'v' => RequestLimits::limit($limiter).' / minute', 'tone' => ''];
            }

            return $rows;
        };
        $baseline = function () {
            try {
                $state = SecurityStore::baseline()['state'];
                $scanned = SecurityStore::last() !== null;
            } catch (\Throwable) {
                return [];
            }

            return [
                ['k' => 'Baseline', 'v' => $state === 'ok' ? 'Saved' : ($state === 'tampered' ? 'Baseline file was changed' : 'Not saved yet'), 'tone' => $state === 'ok' ? 'ok' : 'warn'],
                ['k' => 'Last scan', 'v' => $scanned ? 'Done' : 'Never run', 'tone' => $scanned ? '' : 'warn'],
            ];
        };

        return match ($slug) {
            'security' => [...$rules(), self::flag('Data Protection monitoring', AppSetting::dataProtectionEnabled()), ...$baseline()],
            'two_factor' => array_slice($rules(), 0, 2),
            'master_pin' => [$rules()[2]],
            'ip_restriction' => [$rules()[3]],
            'login_limits' => $limits(),
            'data_protection' => [self::flag('Monitoring', AppSetting::dataProtectionEnabled(), 'On', 'Off', true)],
            'security_scan' => $baseline(),
            'backup' => [
                self::flag('Remote copy', AppSetting::get('backup_remote_enabled') === '1', 'On', 'Off'),
                ['k' => 'Keep count', 'v' => AppSetting::get('backup_keep_count') ?? 'default', 'tone' => ''],
                ['k' => 'Keep days', 'v' => AppSetting::get('backup_keep_days') ?? 'default', 'tone' => ''],
            ],
            'features' => [
                self::flag('Live updates (Socket)', AppSetting::realtimeEnabled(), 'On', AppSetting::realtimeAvailable() ? 'Off' : 'Not set up on this server'),
                self::flag('Voice agent', AppSetting::voiceAgentEnabled()),
                self::flag('E-mail sending', AppSetting::get('mail_enabled') === '1'),
                self::flag('Dashboard auto refresh', AppSetting::get('dashboard_auto_refresh') === '1'),
            ],
            'cron' => $this->cronRows(),
            default => [],
        };
    }

    private function cronRows(): array
    {
        try {
            $jobs = CronJobs::statusList();
        } catch (\Throwable) {
            return [];
        }
        $off = count(array_filter($jobs, fn ($j) => ! $j['active']));

        return [['k' => 'Cron jobs', 'v' => (count($jobs) - $off).' active · '.$off.' off', 'tone' => $off ? 'warn' : 'ok']];
    }
}
