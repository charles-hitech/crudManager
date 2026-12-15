<?php

namespace Modules\Settings\Services;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Known vulnerabilities (CVE / GHSA) in the installed composer and npm packages: composer.lock and package-lock.json are sent to the
 * public OSV.dev database (package names + versions only, nothing else). The answer is cached for 24 hours per lock file content.
 */
final class SecurityPackageAudit
{
    private const SEV = ['CRITICAL' => 'critical', 'HIGH' => 'high', 'MODERATE' => 'medium', 'MEDIUM' => 'medium', 'LOW' => 'low'];

    /**
     * @return list<array{0:string,1:string,2:string,3:?int,4:string,5:string}> [severity, rule, path, line, message, detail]
     */
    public static function run(string $base): array
    {
        $pkgs = [];  // [ecosystem, name, version, source file]
        $out = [];
        $composer = self::json($base.'/composer.lock');
        foreach ((array) ($composer['packages'] ?? []) as $p) {
            if (isset($p['name'], $p['version'])) {
                $pkgs[] = ['Packagist', (string) $p['name'], ltrim((string) $p['version'], 'v'), 'composer.lock'];
            }
            if (! empty($p['abandoned'])) {
                $out[] = ['low', 'pkg_abandoned', 'composer:'.$p['name'], null, "Package {$p['name']} is abandoned".(is_string($p['abandoned']) ? " (use {$p['abandoned']})" : '').': it will not get security fixes.', ''];
            }
        }
        $npm = self::json($base.'/package-lock.json');
        foreach ((array) ($npm['packages'] ?? []) as $path => $p) {
            if ($path === '' || ! empty($p['dev']) || empty($p['version']) || ! str_contains((string) $path, 'node_modules/')) {
                continue;
            }
            $pkgs[] = ['npm', substr((string) $path, strrpos((string) $path, 'node_modules/') + 13), (string) $p['version'], 'package-lock.json'];
        }
        if (! $pkgs) {
            return $out;
        }

        $key = 'security_pkg_audit_'.sha1(json_encode($pkgs));
        $vulns = Cache::get($key);
        if ($vulns === null) {
            try {
                $vulns = self::query($pkgs);
            } catch (\Throwable $e) {
                return [...$out, ['info', 'pkg_unchecked', 'packages', null, 'Could not reach the vulnerability database (osv.dev): packages were not checked this time.', mb_substr($e->getMessage(), 0, 160)]];
            }
            Cache::put($key, $vulns, 86400);
        }
        foreach ($vulns as $v) {
            $out[] = [$v['sev'], 'pkg_vulnerable', ($v['eco'] === 'npm' ? 'npm:' : 'composer:').$v['name'], null,
                "{$v['name']} {$v['version']}: {$v['id']} - {$v['summary']}", $v['fix'] !== '' ? 'Fixed in '.$v['fix'] : ''];
        }

        return $out;
    }

    /**
     * The release that fixes the INSTALLED version: an advisory lists one "fixed" version per branch (10.50.4, 11.x, 12.68.0 ...), so take
     * the lowest fixed version above the installed one, preferring the same major branch. Empty when the advisory names none.
     *
     * @param  array<string,mixed>  $d  OSV advisory
     */
    public static function fixedIn(array $d, string $name, string $installed): string
    {
        $fixed = [];
        foreach ((array) ($d['affected'] ?? []) as $a) {
            if (($a['package']['name'] ?? '') !== $name) {
                continue;
            }
            foreach ((array) ($a['ranges'] ?? []) as $r) {
                foreach ((array) ($r['events'] ?? []) as $e) {
                    if (isset($e['fixed'])) {
                        $fixed[] = ltrim((string) $e['fixed'], 'v');
                    }
                }
            }
        }
        // OSV often lists only some branches in "affected"; the advisory's release links name the others (.../releases/tag/v11.56.1)
        foreach ((array) ($d['references'] ?? []) as $ref) {
            if (preg_match('#/releases/tag/v?(\d+\.\d+\.\d+)$#', (string) ($ref['url'] ?? ''), $m) && str_contains((string) ($ref['url'] ?? ''), '/'.$name.'/')) {
                $fixed[] = $m[1];
            }
        }
        $inst = ltrim($installed, 'v');
        $above = array_values(array_filter(array_unique($fixed), fn ($v) => version_compare($v, $inst, '>')));
        usort($above, 'version_compare');
        $same = array_values(array_filter($above, fn ($v) => (int) $v === (int) $inst));

        return $same[0] ?? $above[0] ?? '';
    }

    /** @return array<string,mixed> */
    private static function json(string $file): array
    {
        $j = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;

        return is_array($j) ? $j : [];
    }

    /**
     * @param  list<array{0:string,1:string,2:string,3:string}>  $pkgs
     * @return list<array{eco:string,name:string,version:string,id:string,summary:string,sev:string,fix:string}>
     */
    private static function query(array $pkgs): array
    {
        $hits = []; // id => [eco, name, version]
        foreach (array_chunk($pkgs, 500) as $chunk) {
            $res = Http::timeout(15)->acceptJson()->post('https://api.osv.dev/v1/querybatch', [
                'queries' => array_map(fn ($p) => ['package' => ['name' => $p[1], 'ecosystem' => $p[0]], 'version' => $p[2]], $chunk),
            ])->throw()->json('results') ?? [];
            foreach ($chunk as $i => $p) {
                foreach ((array) ($res[$i]['vulns'] ?? []) as $v) {
                    if (isset($v['id'])) {
                        $hits[] = [$v['id'], $p[0], $p[1], $p[2]];
                    }
                }
            }
        }
        $out = [];
        $detail = [];
        // details (severity, summary, fixed version) of the first 60 advisories, 20 requests at a time
        $ids = array_values(array_unique(array_column(array_slice($hits, 0, 60), 0)));
        foreach (array_chunk($ids, 20) as $chunk) {
            try {
                $res = Http::pool(fn (Pool $pool) => array_map(fn ($id) => $pool->as($id)->timeout(10)->acceptJson()->get('https://api.osv.dev/v1/vulns/'.rawurlencode($id)), $chunk));
            } catch (\Throwable) {
                $res = [];
            }
            foreach ($chunk as $id) {
                $detail[$id] = ($res[$id] ?? null) instanceof Response && $res[$id]->successful() ? (array) $res[$id]->json() : [];
            }
        }
        foreach (array_slice($hits, 0, 60) as [$id, $eco, $name, $version]) {
            $d = $detail[$id] ?? [];
            $sev = self::SEV[strtoupper((string) ($d['database_specific']['severity'] ?? ''))] ?? 'medium';
            $fix = self::fixedIn($d, $name, $version);
            $out[] = ['eco' => $eco, 'name' => $name, 'version' => $version, 'id' => $id, 'summary' => mb_substr((string) ($d['summary'] ?? 'Known vulnerability'), 0, 160), 'sev' => $sev, 'fix' => $fix];
        }
        if (count($hits) > 60) {
            $out[] = ['eco' => 'composer', 'name' => 'packages', 'version' => '', 'id' => 'OSV', 'summary' => (count($hits) - 60).' more vulnerabilities found (only the first 60 are listed). Update the packages and scan again.', 'sev' => 'medium', 'fix' => ''];
        }

        return $out;
    }
}
