<?php

namespace Modules\Core\Console\Commands;

use Illuminate\Console\Command;
use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantManager;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Shared company lookup for the tenant:* commands. */
abstract class TenantCommand extends Command
{
    /** Every tenant:* command except dump-schema stops while the multi-tenancy switch (Settings > General) is off. */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! TenantManager::enabled()) {
            $this->error('Multi-tenancy is turned off (Settings > General). Turn it on first.');

            return self::FAILURE;
        }

        return (int) $this->laravel->call([$this, 'handle']);
    }

    protected function company(string|int $idOrSlug): ?Company
    {
        return is_numeric($idOrSlug)
            ? Company::find((int) $idOrSlug)
            : Company::where('slug', (string) $idOrSlug)->first();
    }
}
