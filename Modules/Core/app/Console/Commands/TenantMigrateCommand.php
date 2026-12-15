<?php

namespace Modules\Core\Console\Commands;

use Modules\Company\Models\Company;
use Modules\Core\Tenancy\TenantProvisioner;

class TenantMigrateCommand extends TenantCommand
{
    protected $signature = 'tenant:migrate {--company= : Company id or slug (default: every company whose database was created)}';

    protected $description = 'Run tenant migrations (database/migrations/tenant) on company databases';

    public function handle(TenantProvisioner $tenants): int
    {
        $companies = $this->option('company')
            ? collect([$this->company($this->option('company'))])->filter()
            : Company::whereNotNull('db_created_at')->orderBy('id')->get();

        if ($companies->isEmpty()) {
            $this->warn('No company databases to migrate.');

            return self::SUCCESS;
        }

        $failed = false;
        foreach ($companies as $company) {
            $this->info("#{$company->id} {$company->name} ({$company->db_name})");
            try {
                $this->line(trim($tenants->migrate($company)) ?: 'Nothing to migrate.');
            } catch (\Throwable $e) {
                $failed = true;
                $this->error($e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
