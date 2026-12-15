<?php

namespace Modules\Core\Console\Commands;

use Modules\Core\Tenancy\TenantProvisioner;

class TenantPurgeCentralCommand extends TenantCommand
{
    protected $signature = 'tenant:purge-central {company : Company id or slug} {--force : Do not ask for confirmation}';

    protected $description = 'Delete a company\'s rows from the shared database after they were moved to its own database (irreversible)';

    public function handle(TenantProvisioner $tenants): int
    {
        $company = $this->company($this->argument('company'));
        if (! $company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        $rows = $tenants->centralRows($company);
        if (! $rows) {
            $this->info('Nothing to delete: the shared database has no rows for this company.');

            return self::SUCCESS;
        }

        $this->warn("This permanently deletes {$company->name}'s rows from the SHARED database:");
        foreach ($rows as $table => $n) {
            $this->line(sprintf('  %-36s %d rows', $table, $n));
        }
        $this->line('Make sure you have a database backup.');

        if (! $this->option('force') && ! $this->confirm('Delete them now?', false)) {
            $this->line('Cancelled.');

            return self::SUCCESS;
        }

        try {
            $deleted = $tenants->purgeCentral($company);
            $this->info('Deleted '.array_sum($deleted).' rows from the shared database.');
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
