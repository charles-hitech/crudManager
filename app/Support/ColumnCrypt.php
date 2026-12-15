<?php

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Modules\Settings\Models\AppSetting;

/**
 * Column encryption chosen in Settings > Data Protection.
 *
 * A registered column (`app_settings.encrypted_columns` = JSON {table: [columns]}) is stored as `enc:v1:<payload>` (Laravel
 * encryption, APP_KEY). Reading ALWAYS decrypts (a value without the prefix is plain text and is returned as is), so a
 * column that is only partly converted, or switched off again, never breaks a screen.
 *
 * Encrypted text cannot be searched or indexed (every encryption has a random IV), so each encrypted column gets
 * indexed "blind index" hash columns next to it: `<col>_bidx` = HMAC of the whole value (exact match), plus
 * `<col>_bidx_dom` for an email's domain and `<col>_bidx_l4` for a phone's last 4 digits. A search hashes what the user
 * typed and compares hashes, so it uses an index and never decrypts rows.
 */
final class ColumnCrypt
{
    public const PREFIX = 'enc:v1:';

    public const SETTING_KEY = 'encrypted_columns';

    /** Longest value that is encrypted (a cell is never this long; keeps one row from exploding). */
    private const MAX_LEN = 60000;

    /**
     * Columns Settings offers out of the box: table => column => kind (email | phone | text).
     * The kind decides which extra hash columns exist. Login / credential columns are not here on purpose.
     */
    public const CATALOG = [
    ];

    /** kind => hash column suffixes ('' = the exact-match index). */
    private const SUFFIXES = ['email' => ['', '_dom'], 'phone' => ['', '_l4'], 'text' => ['']];

    /** @var array<string,list<string>>|null registry of the request (null = not loaded) */
    private static ?array $registry = null;

    /** @var array<string,bool> */
    private static array $columnMemo = [];

    // ---------------------------------------------------------------- registry

    /** @return array<string,list<string>> table => encrypted columns */
    public static function registry(): array
    {
        if (self::$registry === null) {
            $out = [];
            try {
                $raw = json_decode((string) AppSetting::get(self::SETTING_KEY, ''), true);
            } catch (\Throwable) {
                $raw = null; // no database yet (first install): nothing is encrypted
            }
            foreach ((array) $raw as $table => $cols) {
                $cols = array_values(array_filter((array) $cols, fn ($c) => is_string($c) && preg_match('/^[A-Za-z0-9_]+$/', $c)));
                if ($cols && is_string($table) && preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    $out[$table] = $cols;
                }
            }
            self::$registry = $out;
        }

        return self::$registry;
    }

    /** Tests / the Settings save: replace the registry of this request. */
    public static function useRegistry(?array $registry): void
    {
        self::$registry = $registry;
        self::$columnMemo = [];
    }

    public static function isEncrypted(string $table, string $column): bool
    {
        return in_array($column, self::registry()[$table] ?? [], true);
    }

    /** Columns of a table that may hold ciphertext (registered now, or in the catalog: they may still be encrypted from before). */
    public static function knownColumns(string $table): array
    {
        return array_values(array_unique(array_merge(array_keys(self::CATALOG[$table] ?? []), self::registry()[$table] ?? [])));
    }

    public static function kindOf(string $table, string $column): string
    {
        $k = self::CATALOG[$table][$column] ?? null;
        if ($k) {
            return $k;
        }
        $n = strtolower($column);

        return str_contains($n, 'email') ? 'email' : (preg_match('/(phone|mobile|fax)/', $n) ? 'phone' : 'text');
    }

    /** @return list<string> names of the hash columns of a column, exact-match one first */
    public static function hashColumns(string $table, string $column): array
    {
        return array_map(fn ($s) => $column.'_bidx'.$s, self::SUFFIXES[self::kindOf($table, $column)]);
    }

    // ---------------------------------------------------------------- crypto

    public static function isCipher(mixed $v): bool
    {
        return is_string($v) && str_starts_with($v, self::PREFIX);
    }

    /** Encrypt a plain value (idempotent; '' and null stay as they are). */
    public static function encrypt(?string $plain): ?string
    {
        if ($plain === null || $plain === '' || self::isCipher($plain)) {
            return $plain;
        }

        return self::PREFIX.Crypt::encryptString(mb_substr($plain, 0, self::MAX_LEN));
    }

    /** Plain text of a stored value. Plain values pass through; a payload that cannot be decrypted (wrong APP_KEY) gives ''. */
    public static function decrypt(mixed $stored): mixed
    {
        if (! self::isCipher($stored)) {
            return $stored;
        }
        try {
            return Crypt::decryptString(substr($stored, strlen(self::PREFIX)));
        } catch (DecryptException) {
            Log::error('ColumnCrypt: cannot decrypt a stored value - wrong APP_KEY, or the value was changed.');

            return '';
        }
    }

    // ---------------------------------------------------------------- blind index

    private static function hmacKey(): string
    {
        return hash('sha256', 'column-bidx|'.config('app.key'), true);
    }

    private static function normalize(string $kind, string $v): string
    {
        $v = mb_strtolower(trim($v));

        return $kind === 'phone' ? (string) preg_replace('/\D+/', '', $v) : $v;
    }

    private static function digest(string $s): string
    {
        return hash_hmac('sha256', $s, self::hmacKey());
    }

    /**
     * Hash column => hash for one plain value. Empty value: every hash is null.
     *
     * @return array<string,?string>
     */
    public static function hashes(string $table, string $column, ?string $plain): array
    {
        $kind = self::kindOf($table, $column);
        $out = [];
        foreach (self::SUFFIXES[$kind] as $suffix) {
            $out[$column.'_bidx'.$suffix] = null;
        }
        $n = $plain === null ? '' : self::normalize($kind, $plain);
        if ($n === '') {
            return $out;
        }
        $out[$column.'_bidx'] = self::digest($n);
        if ($kind === 'email' && ($at = strrpos($n, '@')) !== false && strlen($n) > $at + 1) {
            $out[$column.'_bidx_dom'] = self::digest('dom|'.substr($n, $at + 1));
        }
        if ($kind === 'phone' && strlen($n) >= 4) {
            $out[$column.'_bidx_l4'] = self::digest('l4|'.substr($n, -4));
        }

        return $out;
    }

    /**
     * What a search box input means for an encrypted column: [hash column, hash], or null when it cannot be searched.
     *   email: "name@host" = exact, "@host" = every address at that host.  phone: 4 digits = last 4 digits, more = exact.
     *   other text: exact (case-insensitive).
     *
     * @return array{0:string,1:string}|null
     */
    public static function searchHash(string $table, string $column, string $input): ?array
    {
        $kind = self::kindOf($table, $column);
        $n = self::normalize($kind, $input);
        if ($n === '') {
            return null;
        }
        if ($kind === 'email' && str_starts_with($n, '@') && strlen($n) > 1) {
            return [$column.'_bidx_dom', self::digest('dom|'.substr($n, 1))];
        }
        if ($kind === 'phone' && strlen($n) === 4) {
            return [$column.'_bidx_l4', self::digest('l4|'.$n)];
        }

        return [$column.'_bidx', self::digest($n)];
    }

    /** A value with most of it hidden, for showing "what is in there" without exposing it: r***@gmail.com, *** 5678, S***. */
    public static function mask(string $kind, string $plain): string
    {
        $plain = trim($plain);
        if ($plain === '') {
            return '';
        }
        if ($kind === 'email' && ($at = strrpos($plain, '@')) !== false) {
            return mb_substr($plain, 0, 1).'***'.substr($plain, $at);
        }
        if ($kind === 'phone') {
            $d = preg_replace('/\D+/', '', $plain);

            return '*** '.substr((string) $d, -4);
        }

        return mb_substr($plain, 0, 1).'***';
    }

    // ---------------------------------------------------------------- rows

    public static function columnExists(Connection $db, string $table, string $column): bool
    {
        $k = $db->getDatabaseName().'.'.$table.'.'.$column;

        return self::$columnMemo[$k] ??= $db->getSchemaBuilder()->hasColumn($table, $column);
    }

    /**
     * Make a column able to hold ciphertext and search it: TEXT type (its old non-unique index is dropped, the hash
     * columns carry the search now) plus the indexed `<col>_bidx*` hash columns. Idempotent. Refuses a column that is
     * part of a UNIQUE index (hashes cannot enforce that).
     *
     * @throws \RuntimeException
     */
    public static function prepareColumn(Connection $db, string $table, string $column): void
    {
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column)) {
            throw new \RuntimeException("Column $table.$column does not exist.");
        }
        foreach ($db->select('SHOW INDEX FROM `'.$table.'` WHERE Column_name = ?', [$column]) as $idx) {
            if ((int) $idx->Non_unique === 0) {
                throw new \RuntimeException("$table.$column is part of a unique index ({$idx->Key_name}), so it cannot be encrypted.");
            }
        }
        foreach ($db->select('SHOW INDEX FROM `'.$table.'` WHERE Column_name = ?', [$column]) as $idx) {
            $db->statement('ALTER TABLE `'.$table.'` DROP INDEX `'.$idx->Key_name.'`');
        }
        $type = strtolower((string) ($db->selectOne('SELECT DATA_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->t ?? ''));
        if (! in_array($type, ['text', 'mediumtext', 'longtext'], true)) {
            $db->statement('ALTER TABLE `'.$table.'` MODIFY `'.$column.'` TEXT NULL');
        }
        foreach (self::hashColumns($table, $column) as $hash) {
            if (! $schema->hasColumn($table, $hash)) {
                $schema->table($table, fn ($t) => $t->string($hash, 64)->nullable()->index('idx_'.substr(md5($table), 0, 8).'_'.substr($hash, 0, 40)));
            }
        }
        self::forgetColumns();
    }
    /** Forget the "does this column exist" answers (after the schema was changed). */
    public static function forgetColumns(): void
    {
        self::$columnMemo = [];
    }

    /** A raw row (stdClass / array from a query builder) with every known encrypted column decrypted. */
    public static function decryptRow(string $table, array $row): array
    {
        foreach (self::knownColumns($table) as $c) {
            if (array_key_exists($c, $row)) {
                $row[$c] = self::decrypt($row[$c]);
            }
        }

        return $row;
    }

    /**
     * Values about to be written to a table: the registered columns get encrypted and their hash columns filled
     * (hash columns the table does not have are left out).
     *
     * @param  array<string,mixed>  $data  column => plain value
     */
    public static function encryptForWrite(Connection $db, string $table, array $data): array
    {
        foreach (self::registry()[$table] ?? [] as $c) {
            if (! array_key_exists($c, $data) || ($data[$c] !== null && ! is_scalar($data[$c]))) {
                continue;
            }
            $plain = self::decrypt($data[$c] === null ? null : (string) $data[$c]); // an already-encrypted value is not hashed twice
            foreach (self::hashes($table, $c, $plain) as $h => $v) {
                if (self::columnExists($db, $table, $h)) {
                    $data[$h] = $v;
                }
            }
            $data[$c] = self::encrypt($plain === null ? null : (string) $plain);
        }

        return $data;
    }
}
