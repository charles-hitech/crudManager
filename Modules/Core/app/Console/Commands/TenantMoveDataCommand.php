<?php

namespace Modules\Core\Console\Commands;

use Modules\Core\Tenancy\TenantProvisioner;

class TenantMoveDataCommand extends TenantCommand
{
    protected $signature = 'tenant:move-data {company : Company id or slug}
        {--fresh : Empty the company database first, then copy again}
        {--activate : Start using the company database after a verified copy}
        {--skip-down-check : Copy even though the company is not down for maintenance (not recommended)}';

    protected $description = 'Copy a company\'s rows from the shared database into its own database and verify them (shared rows are kept)';

    public function handle(TenantProvisioner $tenants): int
    {
        $company = $this->company($this->argument('company'));
        if (! $company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        $this->info("Moving #{$company->id} {$company->name} into {$company->db_name} ...");
        try {
            $copied = $tenants->moveData(
                $company,
                (bool) $this->option('fresh'),
                (bool) $this->option('skip-down-check'),
                fn ($table, $n) => $n > 0 ? $this->line(sprintf('  %-36s %d rows', $table, $n)) : null,
            );
            $this->info('Copied and verified: '.array_sum($copied).' rows in '.count($copied).' tables. Shared rows were kept.');

            if ($this->option('activate')) {
                $tenants->activate($company->refresh());
                $this->info('The company now uses its own database.');
            } else {
                $this->line('Next: php artisan tenant:activate '.$company->id);
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
