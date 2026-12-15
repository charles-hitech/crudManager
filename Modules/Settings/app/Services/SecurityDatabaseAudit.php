<?php

namespace Modules\Settings\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Database security audit, read-only: the privileges of the application's DB account, dangerous server settings,
 * secrets stored in plain text, administrators without two-factor login. Every query is wrapped, so a server that
 * refuses one of them (limited grants) just skips that check.
 */
final class SecurityDatabaseAudit
{
    /** Column names that normally hold a secret. */
    private const SECRET_COLUMN = '/^(?:password|passwd|secret|api_?key|api_?secret|access_?token|refresh_?token|private_?key|client_?secret|webhook_?secret|token)$/i';

    /** Tables whose secret-looking columns are expected to hold public / random values (sessions, reset tokens already hashed, etc.). */
    private const SKIP_TABLES = ['sessions', 'cache', 'cache_locks', 'jobs', 'failed_jobs', 'migrations', 'personal_access_tokens', 'password_reset_tokens'];

    /**
     * @return list<array{0:string,1:string,2:string,3:?int,4:string,5:string}> [severity, rule, path, line, message, detail]
     */
    public static function run(): array
    {
        $out = [];
        $add = function (string $sev, string $rule, string $path, string $msg, string $detail = '') use (&$out) {
            $out[] = [$sev, $rule, $path, null, $msg, $detail];
        };
        try {
            $db = DB::connection();
            $name = $db->getDatabaseName();
            $cfg = (array) config('database.connections.'.config('database.default'));
        } catch (\Throwable) {
            return [];
        }
        if (($cfg['driver'] ?? '') !== 'mysql' && ($cfg['driver'] ?? '') !== 'mariadb') {
            return [];
        }

        // --- the application's own account
        if (($cfg['password'] ?? '') === '' || ($cfg['password'] ?? null) === null) {
            $add('high', 'db_empty_password', 'database:'.$name, 'The application connects to the database without a password.');
        }
        if (strtolower((string) ($cfg['username'] ?? '')) === 'root') {
            $add('medium', 'db_root_user', 'database:'.$name, 'The application uses the database "root" account. Create a user limited to this database.');
        }
        $host = strtolower((string) ($cfg['host'] ?? ''));
        $remote = ! in_array($host, ['', 'localhost', '127.0.0.1', '::1'], true);

        $grants = self::q(fn () => $db->select('SHOW GRANTS FOR CURRENT_USER()'));
        foreach ((array) $grants as $row) {
            $g = (string) (array_values((array) $row)[0] ?? '');
            if (preg_match('/GRANT\s+ALL PRIVILEGES\s+ON\s+`?\*`?\.`?\*`?/i', $g)) {
                $add('high', 'db_grant_all', 'database:'.$name, 'The application\'s database account has ALL PRIVILEGES on every database. Give it only this database.', $g);
            } elseif (preg_match('/GRANT\s+(.+?)\s+ON\s+`?\*`?\.`?\*`?\s+TO/i', $g, $m) && preg_match('/\b(FILE|SUPER|PROCESS|SHUTDOWN|GRANT OPTION|CREATE USER)\b/i', $m[1], $p)) {
                $add('medium', 'db_grant_global', 'database:'.$name, 'The application\'s database account has a global privilege it should not need: '.strtoupper($p[1]).'.', $g);
            }
        }
        $current = (string) (self::q(fn () => $db->selectOne('SELECT CURRENT_USER() AS u'))?->u ?? '');
        if ($current !== '' && str_ends_with($current, '@%')) {
            $add('low', 'db_any_host', 'database:'.$name, 'The database account ('.$current.') may connect from any host. Restrict it to the web server address.');
        }

        // --- server settings
        $vars = [];
        foreach ((array) self::q(fn () => $db->select("SHOW VARIABLES WHERE Variable_name IN ('local_infile','secure_file_priv','sql_mode','skip_networking','have_ssl','require_secure_transport')")) as $r) {
            $r = array_change_key_case((array) $r, CASE_LOWER);
            $vars[strtolower((string) $r['variable_name'])] = (string) $r['value'];
        }
        if (in_array(strtoupper($vars['local_infile'] ?? ''), ['ON', '1'], true)) {
            $add('medium', 'db_local_infile', 'database:'.$name, 'local_infile is ON: a SQL injection could read files of the web server. Set local_infile=0.');
        }
        if (array_key_exists('secure_file_priv', $vars) && $vars['secure_file_priv'] === '') {
            $add('low', 'db_secure_file_priv', 'database:'.$name, 'secure_file_priv is empty: a user with the FILE privilege can read / write any server file. Point it to a dedicated folder or NULL.');
        }
        if (isset($vars['sql_mode']) && stripos($vars['sql_mode'], 'STRICT_') === false) {
            $add('low', 'db_sql_mode', 'database:'.$name, 'sql_mode is not strict: invalid data is silently cut or changed.');
        }
        if ($remote) {
            $cipher = (array) (self::q(fn () => $db->selectOne("SHOW SESSION STATUS LIKE 'Ssl_cipher'")) ?? []);
            $cipher = (string) (array_change_key_case($cipher, CASE_LOWER)['value'] ?? '');
            if ($cipher === '') {
                $add('medium', 'db_no_tls', 'database:'.$name, 'The connection to the remote database server ('.$host.') is not encrypted (no TLS). Passwords and data travel in clear text.');
            }
        }
        // accounts without a password (needs access to mysql.user; skipped when refused)
        $empty = self::q(fn () => $db->select("SELECT user, host FROM mysql.user WHERE (authentication_string = '' OR authentication_string IS NULL) AND plugin NOT IN ('auth_socket','unix_socket','mysql_no_login') AND account_locked = 'N' LIMIT 5"));
        foreach ((array) $empty as $r) {
            $r = (array) $r;
            $add('high', 'db_account_no_password', 'database:'.$name, 'Database account without a password: '.($r['user'] ?? '').'@'.($r['host'] ?? '').'.');
        }

        // --- secrets stored in plain text
        $cols = (array) self::q(fn () => $db->select(
            'SELECT table_name AS t, column_name AS c FROM information_schema.columns WHERE table_schema = ? AND data_type IN (\'varchar\',\'text\',\'tinytext\',\'mediumtext\',\'longtext\',\'char\') ORDER BY table_name',
            [$name]
        ));
        $found = 0;
        foreach ($cols as $c) {
            $c = array_change_key_case((array) $c, CASE_LOWER);
            $t = (string) $c['t'];
            $col = (string) $c['c'];
            if (! preg_match(self::SECRET_COLUMN, $col) || in_array(strtolower($t), self::SKIP_TABLES, true) || str_ends_with(strtolower($t), '_backup')) {
                continue;
            }
            $plain = self::plainSample($db, $t, $col);
            if ($plain > 0) {
                $found++;
                if ($found <= 15) {
                    $add('medium', 'db_plain_secret', 'database:'.$name.'.'.$t.'.'.$col, "Column {$t}.{$col} holds secrets in plain text ({$plain} of the first 25 values). Encrypt it (Data Studio > Encrypt column) or hash it.");
                }
            }
        }
        if ($found > 15) {
            $add('medium', 'db_plain_secret_more', 'database:'.$name, ($found - 15).' more columns hold plain-text secrets (only the first 15 are listed).');
        }

        // --- administrators without two-factor login
        try {
            if (Schema::hasTable('users') && Schema::hasColumn('users', 'two_factor_confirmed_at') && Schema::hasColumn('users', 'is_system_user')) {
                $q = DB::table('users')->where('is_system_user', 1)->whereNull('two_factor_confirmed_at');
                if (Schema::hasColumn('users', 'is_active')) {
                    $q->where('is_active', 1);
                }
                $n = (int) $q->count();
                if ($n > 0) {
                    $add('medium', 'admin_no_2fa', 'database:'.$name.'.users', "{$n} active system administrator(s) have no two-factor login. Turn it on for every admin account.");
                }
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    /** How many of the first 25 non-empty values are not ciphertext / hash (plain text). Reuses the SQL console's "hidden value" test. */
    private static function plainSample($db, string $table, string $col): int
    {
        $rows = self::q(fn () => $db->table($table)->whereNotNull($col)->where($col, '<>', '')->limit(25)->pluck($col));
        $plain = 0;
        foreach ((array) ($rows ? $rows->all() : []) as $v) {
            if (is_string($v) && SqlQueryRunner::show($v) !== SqlQueryRunner::HIDDEN) {
                $plain++;
            }
        }

        return $plain;
    }

    private static function q(\Closure $f): mixed
    {
        try {
            return $f();
        } catch (\Throwable) {
            return null;
        }
    }
}
