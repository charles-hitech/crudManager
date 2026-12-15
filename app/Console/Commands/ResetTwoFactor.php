<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Core\Services\ActivityLogger;

/** Escape hatch: a user lost the authenticator and the recovery codes. Clears their two-factor so they can set it up again. */
class ResetTwoFactor extends Command
{
    protected $signature = 'users:reset-two-factor {login : Username or email of the user}';

    protected $description = 'Clear the two-factor setup of one user (they set it up again after the next sign-in)';

    public function handle(): int
    {
        $login = mb_strtolower(trim((string) $this->argument('login')));
        $user = $login === '' ? null : User::withTrashed()->where(str_contains($login, '@') ? 'email' : 'username', $login)->first();
        if (! $user) {
            $this->error("No user found for \"{$login}\".");

            return self::FAILURE;
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null])->saveQuietly();
        $this->info("Two-factor cleared for {$user->username}.");
        app(ActivityLogger::class)->warning("Two-factor of \"{$user->username}\" cleared from the command line", 'auth');

        return self::SUCCESS;
    }
}
