<?php

namespace Modules\Core\Console\Commands;

use Modules\Core\Tenancy\TenantProvisioner;

class TenantActivateCommand extends TenantCommand
{
    protected $signature = 'tenant:activate {company : Company id or slug} {--off : Go back to the shared database} {--force : Activate even though data is still in the shared database}';

    protected $description = 'Start (or stop) using a company\'s own database';

    public function handle(TenantProvisioner $tenants): int
    {
        $company = $this->company($this->argument('company'));
        if (! $company) {
            $this->error('Company not found.');

            return self::FAILURE;
        }

        try {
            if ($this->option('off')) {
                $tenants->deactivate($company);
                $this->info('Now using the shared database.');
            } else {
                $tenants->activate($company, (bool) $this->option('force'));
                $this->info('Now using the company\'s own database.');
            }
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
