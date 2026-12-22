<?php

namespace App\Console\Commands;

use App\Support\LoginBlocklist;
use Illuminate\Console\Command;
use Modules\Core\Services\ActivityLogger;

/** Lockout recovery: remove an IP from the permanent sign-in blacklist from the server. */
class UnblockLoginIp extends Command
{
    protected $signature = 'login:unblock {ip? : The IP to unblock} {--list : Show the blocked IPs}';

    protected $description = 'Remove an IP address from the permanent sign-in blacklist';

    public function handle(): int
    {
        if ($this->option('list') || ! $this->argument('ip')) {
            $rows = LoginBlocklist::blocked();
            $rows ? $this->table(['IP', 'Wrong attempts', 'Reason', 'Blocked by', 'Blocked at'], array_map(fn ($r) => [$r['ip'], $r['strikes'], $r['reason'], $r['blocked_by'], $r['blocked_at']], $rows)) : $this->info('No IP is blocked.');

            return self::SUCCESS;
        }

        $ip = (string) $this->argument('ip');
        if (! LoginBlocklist::unblock($ip, 'cli')) {
            $this->error("{$ip} is not on the list.");

            return self::FAILURE;
        }
        app(ActivityLogger::class)->warning("IP {$ip} removed from the sign-in blacklist from the command line", 'auth');
        $this->info("{$ip} unblocked.");

        return self::SUCCESS;
    }
}
