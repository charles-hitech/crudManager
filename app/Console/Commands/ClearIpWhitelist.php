<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Core\Services\ActivityLogger;

/**
 * Escape hatch for the sign-in IP whitelist: when a user (usually the super admin) is locked out because the IP they
 * are on is not on their list, an admin with server access clears it here.
 */
class ClearIpWhitelist extends Command
{
    protected $signature = 'users:clear-ip-whitelist {login? : Username or email of the user} {--all : Clear the whitelist of every user}';

    protected $description = 'Remove the sign-in IP whitelist of one user (or of all users) so they can sign in from anywhere again';

    public function handle(): int
    {
        if ($this->option('all')) {
            $count = User::withTrashed()->whereNotNull('allowed_ips')->update(['allowed_ips' => null]);
            $this->info("IP whitelist cleared for {$count} user(s).");
            app(ActivityLogger::class)->warning("IP whitelist cleared for all users ({$count}) from the command line", 'auth');

            return self::SUCCESS;
        }

        $login = mb_strtolower(trim((string) $this->argument('login')));
        if ($login === '') {
            $this->error('Give a username or email, or use --all.');

            return self::FAILURE;
        }

        $user = User::withTrashed()->where(str_contains($login, '@') ? 'email' : 'username', $login)->first();
        if (! $user) {
            $this->error("No user found for \"{$login}\".");

            return self::FAILURE;
        }

        $user->forceFill(['allowed_ips' => null])->saveQuietly();
        $this->info("IP whitelist cleared for {$user->username}.");
        app(ActivityLogger::class)->warning("IP whitelist of \"{$user->username}\" cleared from the command line", 'auth');

        return self::SUCCESS;
    }
}
