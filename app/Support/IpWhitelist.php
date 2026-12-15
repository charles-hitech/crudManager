<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Sign-in IP whitelist helpers: read what an admin typed, check each entry, match a visitor's IP.
 * An entry is a single IPv4 / IPv6 address or a CIDR range (203.0.113.0/24, 2001:db8::/32).
 */
class IpWhitelist
{
    public const MAX_ENTRIES = 50;

    /**
     * Turn typed text (one per line, or separated by commas / spaces / semicolons) or an array into a clean list:
     * trimmed, no empties, no duplicates, lower-case (IPv6), order kept. Does NOT check validity (see invalid()).
     *
     * @param  string|array<int, string>|null  $input
     * @return list<string>
     */
    public static function parse(string|array|null $input): array
    {
        $items = is_array($input) ? $input : preg_split('/[\s,;]+/', (string) $input);
        $out = [];
        foreach ((array) $items as $item) {
            $item = mb_strtolower(trim((string) $item));
            if ($item !== '' && ! in_array($item, $out, true)) {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** True for a valid IPv4 / IPv6 address or a CIDR range with a prefix that fits the address family. */
    public static function validate(string $entry): bool
    {
        if (str_contains($entry, '/')) {
            [$ip, $prefix] = explode('/', $entry, 2);
            if ($prefix === '' || ! ctype_digit($prefix)) {
                return false;
            }
            $max = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? 32 : (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : null);

            return $max !== null && (int) $prefix <= $max;
        }

        return filter_var($entry, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Entries from $list that are not valid, so the form can say which one is wrong.
     *
     * @param  list<string>  $list
     * @return list<string>
     */
    public static function invalid(array $list): array
    {
        return array_values(array_filter($list, fn (string $e) => ! self::validate($e)));
    }

    /**
     * Is $ip covered by the list? An empty list means "no restriction" and always matches.
     *
     * @param  list<string>  $list
     */
    public static function matches(?string $ip, array $list): bool
    {
        if ($list === []) {
            return true;
        }
        if ($ip === null || $ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, $list);
    }
}
