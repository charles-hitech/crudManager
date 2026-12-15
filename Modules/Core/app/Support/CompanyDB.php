<?php

namespace Modules\Core\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Company\Services\CurrentCompany;
use Modules\Core\Tenancy\TenantManager;

/**
 * Company-aware replacement for DB::table() on company-scoped tables, which Eloquent's
 * global scope can't cover. Reads/updates/deletes are filtered to the current company;
 * use insert()/upsert helpers below so new rows carry company_id.
 */
class CompanyDB
{
    /** Tables with a deleted_at (soft delete) column; table() hides trashed rows from these. */
    public const SOFT_DELETE_TABLES = [
        'settings', 'activity_log', 'sync_log', 'sync_state', 'api_payloads',
    ];

    /** Query builder filtered to the current company (no filter when no company context exists). */
    public static function table(string $table, bool $withTrashed = false): Builder
    {
        // Company's own database when active, else the default connection (unchanged behaviour).
        $conn = DB::connection(TenantManager::connectionName());
        $q = (new CompanyQueryBuilder($conn, $conn->getQueryGrammar(), $conn->getPostProcessor()))->from($table);
        $current = app(CurrentCompany::class);

        if ($current->hasContext()) {
            $q->where(self::column($table), $current->id());
        }

        if (! $withTrashed && in_array(self::realName($table), self::SOFT_DELETE_TABLES, true)) {
            $q->whereNull(self::prefix($table).'deleted_at');
        }

        return $q;
    }

    public static function id(): ?int
    {
        $current = app(CurrentCompany::class);

        return $current->hasContext() ? $current->id() : null;
    }

    /** Add company_id to a row (or list of rows) about to be inserted. */
    public static function withCompany(array $row): array
    {
        if (array_is_list($row) && isset($row[0]) && is_array($row[0])) {
            return array_map(fn ($r) => self::withCompany($r), $row);
        }

        return array_key_exists('company_id', $row) ? $row : $row + ['company_id' => self::id()];
    }

    private static function column(string $table): string
    {
        return self::prefix($table).'company_id';
    }

    /** Alias (or table name) followed by a dot, so wheres target the aliased table. */
    private static function prefix(string $table): string
    {
        // Strip alias ("sync_log as s") so the where targets the real/aliased table.
        $parts = preg_split('/\s+as\s+/i', trim($table));

        return (count($parts) > 1 ? trim($parts[1]) : trim($parts[0])).'.';
    }

    private static function realName(string $table): string
    {
        return trim(preg_split('/\s+as\s+/i', trim($table))[0]);
    }
}
