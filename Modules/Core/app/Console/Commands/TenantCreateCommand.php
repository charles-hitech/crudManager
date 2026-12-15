<?php

namespace Modules\Core\Console\Commands;

use Modules\Core\Tenancy\TenantProvisioner;

class TenantCreateCommand extends TenantCommand
{
    protected $signature = 'tenant:create {company : Company id or slug} {--activate : Start using the database right away (only when the company has no data in the shared database)}';

    protected $description = 'Create a company\'s own database, load its tables and run tenant migrations';

    public function handle(TenantProvisioner $tenants): int
    {
        $company = $this->company($this->argument('company'));
        if (! $company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }
        if (! $company->db_name) {
            $this->error('This company has no database name yet. Set one on the Companies page.');

            return self::FAILURE;
        }

        try {
            foreach ($tenants->create($company) as $line) {
                $this->line($line);
            }
            if ($this->option('activate')) {
                $tenants->activate($company);
                $this->info('Activated: the company now uses its own database.');
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
