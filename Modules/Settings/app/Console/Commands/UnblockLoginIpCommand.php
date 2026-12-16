<?php

namespace Modules\Settings\Console\Commands;

use App\Support\LoginBlocklist;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Escape hatch when the admin's own IP was blocked: nobody can open Login Security then, so this works from the server. */
class UnblockLoginIpCommand extends Command
{
    protected $signature = 'login:unblock {ip? : The IP to unblock} {--all : Unblock every blocked IP} {--list : List the blocked IPs and stop}';

    protected $description = 'Lift a permanent login block (Login Security) from the command line';

    public function handle(): int
    {
        $blocked = DB::table('blocked_ips')->orderBy('blocked_at')->get(['ip', 'attempts', 'blocked_at', 'reason']);
        if ($this->option('list') || (! $this->argument('ip') && ! $this->option('all'))) {
            $blocked->isEmpty() ? $this->info('No blocked IPs.') : $this->table(['IP', 'Attempts', 'Blocked at', 'Reason'], $blocked->map(fn ($r) => (array) $r)->all());

            return self::SUCCESS;
        }
        $ips = $this->option('all') ? $blocked->pluck('ip')->all() : [(string) $this->argument('ip')];
        foreach ($ips as $ip) {
            LoginBlocklist::unblock($ip, 'artisan');
            $this->info("Unblocked {$ip}");
        }

        return self::SUCCESS;
    }
}
