<?php

namespace Modules\Core\Console\Commands;

use Modules\Core\Tenancy\TenantProvisioner;

class TenantMoveBackCommand extends TenantCommand
{
    protected $signature = 'tenant:move-back {company : Company id or slug}
        {--skip-down-check : Copy even though the company is not down for maintenance (not recommended)}';

    protected $description = 'Copy a company\'s own-database rows back into the shared database (replacing its older shared rows) and stop using the own database';

    public function handle(TenantProvisioner $tenants): int
    {
        $company = $this->company($this->argument('company'));
        if (! $company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        $this->info("Moving #{$company->id} {$company->name} from {$company->db_name} back to the shared database ...");
        try {
            $copied = $tenants->moveBack(
                $company,
                (bool) $this->option('skip-down-check'),
                fn ($table, $n) => $n > 0 ? $this->line(sprintf('  %-36s %d rows', $table, $n)) : null,
            );
            $this->info('Copied and verified: '.array_sum($copied).' rows in '.count($copied).' tables. The company now uses the shared database; its own database was left untouched.');
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
