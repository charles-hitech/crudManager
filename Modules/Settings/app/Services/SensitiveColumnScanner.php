<?php

namespace Modules\Settings\Services;

use App\Support\ColumnCrypt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds the columns of the data tables that look like personal / financial data (by column name) and says whether the
 * values in them are still plain text. Read-only; counts come from ColumnEncryptor::overview() (shared database plus
 * every company database). The result is cached for 10 minutes: Data Protection page ("Rescan"), the top warning banner.
 */
class SensitiveColumnScanner
{
    public const CACHE_KEY = 'data-protection:scan';

    private const TTL = 600;

    private const HIGH = '/(^|_)(bank|bsb|iban|swift|cvv|cvc|tfn|ssn|dob|nric|aadhaar|passport|licen[cs]e|birth(date|day)?|national_?id)($|_)|(bank|card|account)_?(no|num|number)|tax_?(id|no|number)|credit_?card|card_?number/';

    private const MEDIUM = '/(email|phone|mobile|fax|address|street|postcode|post_code|(^|_)zip($|_))/';

    /** Names that match a pattern but are not personal data (ids, timestamps, technical fields). */
    private const SKIP = '/(_id|_at|_count|_status|_hash|_type|_error|_sig|_bidx.*)$|^(ip_address|mac_address|user_agent)$/';

    /** @return 'high'|'medium'|null */
    public static function classify(string $column): ?string
    {
        $n = strtolower($column);
        // tax_id / national_id end in _id but are the sensitive value itself, not a foreign key.
        if ((preg_match(self::SKIP, $n) && ! preg_match('/(tax|national)_?id$/', $n)) || CrudSchemaMapper::isSecretColumn($n)) {
            return null;
        }
        if (preg_match(self::HIGH, $n)) {
            return 'high';
        }

        return preg_match(self::MEDIUM, $n) ? 'medium' : null;
    }

    /** The scan, from the cache when it is fresh. */
    public static function scan(): array
    {
        return Cache::remember(self::CACHE_KEY, self::TTL, fn () => self::fresh());
    }

    public static function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Scan now.
     *
     * @param  list<string>|null  $tables  default: the data tables Data Studio may change (SchemaInspector::allowedTables)
     * @return array{items:list<array>,high_exposed:int,medium_exposed:int,scanned_at:string}
     */
    public static function fresh(?array $tables = null): array
    {
        $tables = array_values(array_diff($tables ?? SchemaInspector::allowedTables(), CrudSchemaMapper::BLOCKED_TABLES));
        $candidates = [];
        if ($tables) {
            $db = DB::connection()->getDatabaseName();
            $unique = [];
            foreach (DB::table('information_schema.STATISTICS')->where('TABLE_SCHEMA', $db)->whereIn('TABLE_NAME', $tables)->where('NON_UNIQUE', 0)->get(['TABLE_NAME', 'COLUMN_NAME']) as $u) {
                $unique[strtolower($u->TABLE_NAME).'.'.strtolower($u->COLUMN_NAME)] = true;
            }
            $cols = DB::table('information_schema.COLUMNS')->where('TABLE_SCHEMA', $db)->whereIn('TABLE_NAME', $tables)
                ->whereIn('DATA_TYPE', ['varchar', 'char', 'text', 'mediumtext', 'longtext'])->orderBy('TABLE_NAME')->orderBy('ORDINAL_POSITION')->get(['TABLE_NAME', 'COLUMN_NAME']);
            foreach ($cols as $c) {
                $t = (string) $c->TABLE_NAME;
                $n = (string) $c->COLUMN_NAME;
                $risk = self::classify($n);
                // A unique column (login-like key) cannot be encrypted, so it is not offered.
                if ($risk && ! isset($unique[strtolower($t).'.'.strtolower($n)])) {
                    $candidates[] = [$t, $n, $risk];
                }
            }
        }

        $stats = [];
        foreach (ColumnEncryptor::overview(array_map(fn ($c) => [$c[0], $c[1]], $candidates)) as $s) {
            $stats[$s['table'].'.'.$s['column']] = $s;
        }

        $items = [];
        $high = 0;
        $medium = 0;
        foreach ($candidates as [$t, $n, $risk]) {
            $s = $stats[$t.'.'.$n] ?? ['total' => 0, 'encrypted' => 0, 'plain' => 0, 'empty' => 0];
            $status = $s['total'] - $s['empty'] === 0 ? 'empty' : ($s['plain'] === 0 && $s['encrypted'] > 0 ? 'protected' : 'exposed');
            if ($status === 'exposed') {
                $risk === 'high' ? $high++ : $medium++;
            }
            $items[] = ['table' => $t, 'column' => $n, 'risk' => $risk, 'kind' => ColumnCrypt::kindOf($t, $n), 'status' => $status,
                'plain' => $s['plain'], 'encrypted' => $s['encrypted'], 'registered' => ColumnCrypt::isEncrypted($t, $n)];
        }
        // Exposed first, high before medium, then by table / column.
        usort($items, fn ($a, $b) => [$a['status'] === 'exposed' ? 0 : 1, $a['risk'] === 'high' ? 0 : 1, $a['table'], $a['column']] <=> [$b['status'] === 'exposed' ? 0 : 1, $b['risk'] === 'high' ? 0 : 1, $b['table'], $b['column']]);

        return ['items' => $items, 'high_exposed' => $high, 'medium_exposed' => $medium, 'scanned_at' => now()->toIso8601String()];
    }

    /** What the top banner needs, or null when nothing sensitive is stored as plain text. */
    public static function banner(): ?array
    {
        try {
            $scan = self::scan();
        } catch (\Throwable) {
            return null; // a banner must never break a page
        }
        if (! $scan['high_exposed'] && ! $scan['medium_exposed']) {
            return null;
        }
        $exposed = array_values(array_filter($scan['items'], fn ($i) => $i['status'] === 'exposed'));

        return [
            'high' => $scan['high_exposed'], 'medium' => $scan['medium_exposed'],
            'items' => array_map(fn ($i) => $i['table'].'.'.$i['column'], array_slice($exposed, 0, 3)),
            'href' => '/settings/data-protection',
        ];
    }
}
