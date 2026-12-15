<?php

namespace Modules\Settings\Services;

/**
 * Decides whether a typed query may run in the "SQL query" tool: ONE plain SELECT, nothing that writes, reads files, sleeps
 * or touches the protected tables. Pure text analysis (no database), so it can be tested without one. The runner adds a second
 * line of defence (read-only transaction, wrapper, time limit); this is the first.
 */
final class SqlQueryGuard
{
    public const MAX_LENGTH = 5000;

    /** Tables nobody may read or delete from here (logins, secrets, access rules, framework internals). */
    public const PROTECTED = ['users', 'migrations', 'roles', 'permissions', 'companies', 'menu_items', 'modes', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];

    private const SCHEMAS = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    /** @return list<string> */
    public static function protectedTables(): array
    {
        return array_values(array_unique(array_merge(self::PROTECTED, CrudSchemaMapper::BLOCKED_TABLES)));
    }

    public static function isProtected(string $table): bool
    {
        $t = strtolower($table);

        return in_array($t, self::protectedTables(), true) || str_starts_with($t, 'oauth_');
    }

    /**
     * @return array{sql:string, table:?string, why:?string} sql = the cleaned statement to run; table = the one table it reads
     *                                                       when the rows could be deleted (else null, `why` says what stops it)
     *
     * @throws SchemaChangeException
     */
    public static function check(string $sql, ?string $database = null): array
    {
        $clean = trim(SqlCreateTableParser::stripComments($sql));
        $clean = rtrim($clean, "; \t\r\n");
        if ($clean === '') {
            throw new SchemaChangeException('sql', 'Type a SELECT query.');
        }
        if (strlen($clean) > self::MAX_LENGTH) {
            throw new SchemaChangeException('sql', 'The query is too long (max '.self::MAX_LENGTH.' characters).');
        }
        // What the SQL says outside quotes: string contents blanked out so words inside 'text' do not count.
        $bare = (string) preg_replace_callback("/'(?:[^'\\\\]|\\\\.|'')*'|\"(?:[^\"\\\\]|\\\\.|\"\")*\"/s", fn ($m) => $m[0][0].$m[0][0], $clean);

        if (str_contains($bare, ';')) {
            throw new SchemaChangeException('sql', 'Only one statement at a time (remove the extra ";").');
        }
        if (! preg_match('/^SELECT\b/i', $bare)) {
            throw new SchemaChangeException('sql', 'Only SELECT queries are allowed here.');
        }
        foreach ([
            '/\bINTO\b/i' => 'INTO is not allowed.',
            '/\b(OUTFILE|DUMPFILE|LOAD_FILE|LOAD\s+DATA)\b/i' => 'Reading or writing files is not allowed.',
            '/\b(SLEEP|BENCHMARK|GET_LOCK|RELEASE_LOCK|IS_FREE_LOCK|MASTER_POS_WAIT)\s*\(/i' => 'This function is not allowed.',
            '/\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i' => 'Locking reads are not allowed.',
            '/@@|\bUSER\s*\(\s*\)|\bCURRENT_USER\b|\bDATABASE\s*\(\s*\)\s*\./i' => 'Server variables are not allowed.',
            '/\b(INSERT|UPDATE|DELETE|REPLACE|DROP|ALTER|TRUNCATE|CREATE|GRANT|REVOKE|CALL|EXECUTE|PREPARE|HANDLER)\b(?!\s*\()/i' => 'Only reading is allowed: this looks like a statement that changes data or structure.',
        ] as $re => $msg) {
            if (preg_match($re, $bare)) {
                throw new SchemaChangeException('sql', $msg);
            }
        }

        // Every identifier (plain or `quoted`): a protected table or a system schema anywhere in the text is refused.
        preg_match_all('/`([^`]+)`|\b([A-Za-z_][A-Za-z0-9_$]*)\b/', $bare, $ids);
        foreach (array_merge($ids[1], $ids[2]) as $id) {
            $id = strtolower((string) $id);
            if ($id === '') {
                continue;
            }
            if (in_array($id, self::SCHEMAS, true)) {
                throw new SchemaChangeException('sql', "The system schema \"$id\" cannot be queried here.");
            }
            if (self::isProtected($id)) {
                throw new SchemaChangeException('sql', "The table \"$id\" is protected (logins, secrets or access rules) and cannot be queried here.");
            }
        }
        // db.table: only this database.
        if ($database !== null && preg_match_all('/\b(?:FROM|JOIN)\s+(`[^`]+`|\w+)\s*\.\s*(?:`[^`]+`|\w+)/i', $bare, $q)) {
            foreach ($q[1] as $schema) {
                if (strcasecmp(trim($schema, '`'), $database) !== 0) {
                    throw new SchemaChangeException('sql', 'Only tables of this database can be queried.');
                }
            }
        }

        [$table, $why] = self::singleTable($bare);

        return ['sql' => $clean, 'table' => $table, 'why' => $why];
    }

    /**
     * Rows can be deleted only when the result is plain rows of ONE table: `SELECT ... FROM t [alias] [WHERE ...] [ORDER BY ...] [LIMIT ...]`.
     *
     * @return array{0:?string,1:?string} [table, reason it is not deletable]
     */
    private static function singleTable(string $bare): array
    {
        if (preg_match('/\b(JOIN|UNION|INTERSECT|EXCEPT|GROUP\s+BY|HAVING|DISTINCT|WINDOW|OVER\s*\()\b/i', $bare)) {
            return [null, 'Results of joins, unions, groups or DISTINCT are not table rows, so they cannot be deleted.'];
        }
        if (preg_match('/\(\s*SELECT\b/i', $bare)) {
            return [null, 'A query with a sub-select cannot be deleted from.'];
        }
        if (preg_match('/\b(COUNT|SUM|AVG|MIN|MAX|GROUP_CONCAT)\s*\(/i', $bare)) {
            return [null, 'A query with totals (COUNT, SUM, ...) is not table rows, so it cannot be deleted.'];
        }
        if (! preg_match('/^SELECT\s+.+?\s+FROM\s+(`[^`]+`|[A-Za-z_]\w*)(?:\s+(?:AS\s+)?(?!WHERE\b|ORDER\b|LIMIT\b)(?:`[^`]+`|[A-Za-z_]\w*))?\s*(?:WHERE\b.*?)?(?:ORDER\s+BY\b.*?)?(?:LIMIT\b[\d\s,]*(?:OFFSET\s+\d+)?)?\s*$/is', $bare, $m)) {
            return [null, 'Only "SELECT ... FROM one_table [WHERE ...]" results can be deleted.'];
        }
        if (preg_match('/\bFROM\b[^(]*,/i', preg_replace('/\bWHERE\b.*$/is', '', $bare) ?? $bare)) {
            return [null, 'Only one table can be in FROM for deleting.'];
        }

        return [strtolower(trim($m[1], '`')), null];
    }
}
