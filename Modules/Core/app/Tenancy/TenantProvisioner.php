<?php

namespace Modules\Core\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Company\Models\Company;
use Modules\Company\Services\CurrentCompany;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Creates and checks a company's own database. Used by the tenant:* commands and the Companies page.
 *
 * Nothing here switches a company onto its database: that is activate(), and it refuses while the
 * company still has rows in the shared database (they would disappear from the app).
 */
class TenantProvisioner
{
    /** Throws unless the name is safe to use as a database identifier and is not the central database. */
    public function assertName(Company $company): string
    {
        $name = (string) $company->db_name;
        if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            throw new \RuntimeException('Database name must be 1-64 letters, digits or underscores.');
        }
        if (strcasecmp($name, (string) DB::connection()->getDatabaseName()) === 0) {
            throw new \RuntimeException('A company database cannot be the shared (central) database.');
        }

        return $name;
    }

    /** Database server reachable with this company's host/user/password (no database selected). */
    private function server(Company $company): Connection
    {
        TenantManager::configure($company, false);

        return DB::connection(TenantManager::CONNECTION);
    }

    /** The company's own database selected on the tenant connection (not made active). */
    private function database(Company $company): Connection
    {
        TenantManager::configure($company);

        return DB::connection(TenantManager::CONNECTION);
    }

    public function databaseExists(Company $company): bool
    {
        $name = $this->assertName($company);
        $row = $this->server($company)->selectOne('select schema_name as n from information_schema.schemata where schema_name = ?', [$name]);

        return $row !== null;
    }

    /** Tenant tables found in the company's database. */
    public function existingTables(Company $company): array
    {
        $rows = $this->database($company)->select('select table_name as n from information_schema.tables where table_schema = ?', [$company->db_name]);

        return array_values(array_intersect(config('tenancy.tables'), array_map(fn ($r) => $r->n, $rows)));
    }

    /** Setup work (create / move / activate) is only for companies multi-tenancy was enabled for. */
    public function assertEligible(Company $company): void
    {
        if (! $company->tenancy_enabled) {
            throw new \RuntimeException("Multi-tenancy is not enabled for {$company->name}. Enable it in Settings > General or in the company's Edit screen.");
        }
    }

    /**
     * Create the database (if missing), load the baseline schema into it when it has no tenant tables yet,
     * then run the tenant migrations. Safe to run again.
     *
     * @return string[] what was done, for display
     */
    public function create(Company $company): array
    {
        $this->assertEligible($company);
        $name = $this->assertName($company);
        $steps = [];

        $server = $this->server($company);
        if ($this->databaseExists($company)) {
            $steps[] = "Database {$name} already exists.";
        } else {
            $server->statement("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $steps[] = "Database {$name} created.";
        }

        if (! $this->existingTables($company)) {
            $n = $this->loadBaseline($company);
            $steps[] = "Loaded {$n} tables.";
        } else {
            $steps[] = 'Tables already present, baseline skipped.';
        }

        $steps[] = trim($this->migrate($company)) ?: 'Tenant migrations: nothing to run.';

        $company->forceFill(['db_created_at' => $company->db_created_at ?? now()])->save();

        return $steps;
    }

    /** Run database/schema/tenant-baseline.sql against the company's database. Returns the table count. */
    public function loadBaseline(Company $company): int
    {
        $file = config('tenancy.baseline');
        if (! is_file($file)) {
            throw new \RuntimeException('Baseline schema is missing. Run: php artisan tenant:dump-schema');
        }

        $conn = $this->database($company);
        $conn->unprepared('SET FOREIGN_KEY_CHECKS=0');
        $count = 0;
        foreach (explode(config('tenancy.statement_separator'), File::get($file)) as $sql) {
            // Skip empty chunks and the header comment.
            if (trim(preg_replace('/^--.*$/m', '', $sql)) !== '') {
                $conn->unprepared($sql);
                $count++;
            }
        }
        $conn->unprepared('SET FOREIGN_KEY_CHECKS=1');

        return $count;
    }

    /** Run the tenant migrations (database/migrations/tenant) on the company's database. */
    public function migrate(Company $company): string
    {
        $this->database($company);

        $out = new BufferedOutput;
        Artisan::call('migrate', [
            '--database' => TenantManager::CONNECTION,
            '--path' => config('tenancy.migrations_path'),
            '--force' => true,
        ], $out);

        return $out->fetch();
    }

    /** @return array{ok: bool, message: string, tables: int} */
    public function test(Company $company): array
    {
        try {
            $this->assertName($company);
            if (! $this->databaseExists($company)) {
                return ['ok' => false, 'message' => "Database {$company->db_name} does not exist yet.", 'tables' => 0];
            }
            $tables = count($this->existingTables($company));
            $total = count(config('tenancy.tables'));

            return $tables === $total
                ? ['ok' => true, 'message' => "Connected. All {$total} tables present.", 'tables' => $tables]
                : ['ok' => false, 'message' => "Connected, but only {$tables} of {$total} tables exist. Run migrations / create again.", 'tables' => $tables];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'tables' => 0];
        }
    }

    /** Rows this company still has in the shared database, per tenant table (only tables with rows). */
    public function centralRows(Company $company): array
    {
        $found = [];
        foreach (config('tenancy.tables') as $table) {
            $n = DB::connection()->table($table)->where('company_id', $company->id)->count();
            if ($n > 0) {
                $found[$table] = $n;
            }
        }

        return $found;
    }

    /**
     * Start using the company's own database. Refused while it is not created / complete, or while the company
     * still has data in the shared database (unless $force: that data stays behind and disappears from the app).
     */
    public function activate(Company $company, bool $force = false): void
    {
        $this->assertEligible($company);
        $test = $this->test($company);
        if (! $test['ok']) {
            throw new \RuntimeException('Cannot activate: '.$test['message']);
        }

        // Rows left in the shared database are fine once they have been copied and verified (tenant:move-data).
        $rows = $this->centralRows($company);
        if ($rows && ! $company->db_data_moved_at && ! $force) {
            $list = collect($rows)->map(fn ($n, $t) => "{$t} ({$n})")->implode(', ');
            throw new \RuntimeException("Cannot activate: this company still has data in the shared database: {$list}. Move it first (tenant:move-data), or force.");
        }

        $company->forceFill(['db_ready' => true])->save();
    }

    /** Row counts of the tenant tables in the company's own database (tables with rows only). */
    public function tenantRows(Company $company): array
    {
        $conn = $this->database($company);
        $found = [];
        foreach (config('tenancy.tables') as $table) {
            $n = $conn->table($table)->where('company_id', $company->id)->count();
            if ($n > 0) {
                $found[$table] = $n;
            }
        }

        return $found;
    }

    /** True while the company (or every company) is in maintenance: no web writes, no cron, so nothing changes mid-copy. */
    public function isDown(Company $company): bool
    {
        return app(CurrentCompany::class)->isDown((int) $company->id);
    }

    /**
     * Copy this company's rows (company_id = its id, soft-deleted included, ids kept) from the shared database into
     * its own, then verify row counts and highest ids match. All or nothing: one transaction, rolled back on any
     * mismatch. The shared rows are NOT deleted (see purgeCentral). Needs the company to be down for maintenance.
     *
     * @param  bool  $fresh  empty the company's tenant tables first (a repeat run, or after going back to shared)
     * @param  bool  $skipDownCheck  copy even though the company is live (rows written meanwhile may be missed)
     * @return array<string,int> rows copied per table (tables with rows only)
     */
    public function moveData(Company $company, bool $fresh = false, bool $skipDownCheck = false, ?callable $progress = null): array
    {
        $this->assertEligible($company);
        $test = $this->test($company);
        if (! $test['ok']) {
            throw new \RuntimeException('Cannot move data: '.$test['message']);
        }
        if ($company->db_ready) {
            throw new \RuntimeException('This company already uses its own database. Go back to the shared database first if you really want to copy again.');
        }
        if (! $skipDownCheck && ! $this->isDown($company)) {
            throw new \RuntimeException('Put the company down for maintenance first (Companies page) so nothing changes while data is copied.');
        }

        $tenant = $this->database($company);
        $existing = $this->tenantRows($company);
        if ($existing && ! $fresh) {
            throw new \RuntimeException('The company database already has data ('.implode(', ', array_keys($existing)).'). Use --fresh to empty it and copy again.');
        }

        $central = DB::connection();
        $copied = [];
        $company->forceFill(['db_data_moved_at' => null])->save();

        $tenant->transaction(function () use ($company, $tenant, $central, $fresh, $progress, &$copied) {
            $tenant->unprepared('SET FOREIGN_KEY_CHECKS=0');
            try {
                if ($fresh) {
                    foreach (array_reverse(config('tenancy.tables')) as $table) {
                        $tenant->table($table)->delete();
                    }
                }

                foreach (config('tenancy.tables') as $table) {
                    $n = 0;
                    $central->table($table)->where('company_id', $company->id)->orderBy('id')->chunkById(500, function ($rows) use ($tenant, $table, &$n) {
                        $tenant->table($table)->insert($rows->map(fn ($r) => (array) $r)->all());
                        $n += $rows->count();
                    });
                    if ($n > 0) {
                        $copied[$table] = $n;
                    }
                    if ($progress) {
                        $progress($table, $n);
                    }
                }

                // Verify before committing: same count and same highest id in every table.
                foreach (config('tenancy.tables') as $table) {
                    $a = $central->table($table)->where('company_id', $company->id)->selectRaw('count(*) as n, max(id) as m')->first();
                    $b = $tenant->table($table)->where('company_id', $company->id)->selectRaw('count(*) as n, max(id) as m')->first();
                    if ((int) $a->n !== (int) $b->n || (int) $a->m !== (int) $b->m) {
                        throw new \RuntimeException("Verification failed for {$table}: shared {$a->n} rows (max id {$a->m}), company database {$b->n} rows (max id {$b->m}). Nothing was changed.");
                    }
                }
            } finally {
                $tenant->unprepared('SET FOREIGN_KEY_CHECKS=1');
            }
        });

        $company->forceFill(['db_data_moved_at' => now()])->save();

        return $copied;
    }

    /**
     * Delete this company's rows from the shared database once they live in its own database. Only when the company
     * uses its own database, the copy was verified, and every table still matches. Irreversible: back up first.
     *
     * @return array<string,int> rows deleted per table
     */
    public function purgeCentral(Company $company): array
    {
        if (! $company->db_ready || ! $company->db_data_moved_at) {
            throw new \RuntimeException('Refused: the company must be using its own database with a verified data move first.');
        }

        $tenant = $this->database($company);
        $central = DB::connection();
        foreach (config('tenancy.tables') as $table) {
            $a = (int) $central->table($table)->where('company_id', $company->id)->count();
            $b = (int) $tenant->table($table)->where('company_id', $company->id)->count();
            if ($b < $a) {
                throw new \RuntimeException("Refused: {$table} has {$a} rows in the shared database but only {$b} in the company database.");
            }
        }

        $deleted = [];
        $central->transaction(function () use ($central, $company, &$deleted) {
            foreach (array_reverse(config('tenancy.tables')) as $table) {
                $n = $central->table($table)->where('company_id', $company->id)->delete();
                if ($n > 0) {
                    $deleted[$table] = $n;
                }
            }
        });

        return $deleted;
    }

    /**
     * The reverse of moveData: copy the company's own database rows back into the shared database, then stop using
     * the own database. The company's rows in the shared database are REPLACED by the copy (they are older, from
     * before the move). All or nothing: one transaction on the shared database, rolled back on any mismatch. The
     * company's own database is left untouched, so nothing is lost. Needs the company to be down for maintenance.
     *
     * @return array<string,int> rows copied per table (tables with rows only)
     */
    public function moveBack(Company $company, bool $skipDownCheck = false, ?callable $progress = null): array
    {
        $this->assertEligible($company);
        $test = $this->test($company);
        if (! $test['ok']) {
            throw new \RuntimeException('Cannot move data back: '.$test['message']);
        }
        if (! $skipDownCheck && ! $this->isDown($company)) {
            throw new \RuntimeException('Put the company down for maintenance first (Companies page) so nothing changes while data is copied.');
        }

        $tenant = $this->database($company);
        $central = DB::connection();
        $copied = [];

        $central->transaction(function () use ($company, $tenant, $central, $progress, &$copied) {
            $central->unprepared('SET FOREIGN_KEY_CHECKS=0');
            try {
                foreach (array_reverse(config('tenancy.tables')) as $table) {
                    $central->table($table)->where('company_id', $company->id)->delete();
                }

                foreach (config('tenancy.tables') as $table) {
                    $n = 0;
                    $tenant->table($table)->where('company_id', $company->id)->orderBy('id')->chunkById(500, function ($rows) use ($central, $table, &$n) {
                        $central->table($table)->insert($rows->map(fn ($r) => (array) $r)->all());
                        $n += $rows->count();
                    });
                    if ($n > 0) {
                        $copied[$table] = $n;
                    }
                    if ($progress) {
                        $progress($table, $n);
                    }
                }

                foreach (config('tenancy.tables') as $table) {
                    $a = $tenant->table($table)->where('company_id', $company->id)->selectRaw('count(*) as n, max(id) as m')->first();
                    $b = $central->table($table)->where('company_id', $company->id)->selectRaw('count(*) as n, max(id) as m')->first();
                    if ((int) $a->n !== (int) $b->n || (int) $a->m !== (int) $b->m) {
                        throw new \RuntimeException("Verification failed for {$table}: company database {$a->n} rows (max id {$a->m}), shared {$b->n} rows (max id {$b->m}). Nothing was changed.");
                    }
                }
            } finally {
                $central->unprepared('SET FOREIGN_KEY_CHECKS=1');
            }
        });

        // The shared copy is now the live one; a later move to the own database must copy again (--fresh).
        $company->forceFill(['db_ready' => false, 'db_data_moved_at' => null])->save();

        return $copied;
    }

    /** Go back to the shared database (the company's own database is left untouched). */
    public function deactivate(Company $company): void
    {
        $company->forceFill(['db_ready' => false])->save();
    }

    /** 'none' (not created), 'created' (exists, not in use), 'ready' (in use). */
    public function status(Company $company): string
    {
        return $company->db_ready ? 'ready' : ($company->db_created_at ? 'created' : 'none');
    }
}
