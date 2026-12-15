<?php

namespace App\Support\Llm;

/**
 * Languages the SyncCare Agent can answer in (AI answers, speech recognition and spoken replies).
 * One list for the server and the browser. Built-in reports and menu names stay English; the AI writes in the chosen language.
 *
 * Built-in languages can be hidden per company; a company can also add its own (name, native name, code, speech tag).
 * The name goes into the AI instruction, so custom names are restricted to letters (no digits, quotes or line breaks).
 */
final class AgentLanguages
{
    public const DEFAULT = 'en';

    public const MAX_CUSTOM = 12;

    /** @return array<string, array{name: string, native: string, tag: string}> code => names + BCP-47 tag used by the browser's speech engines */
    public static function all(): array
    {
        return [
            'en' => ['name' => 'English', 'native' => 'English', 'tag' => 'en-US'],
            'ne' => ['name' => 'Nepali', 'native' => 'नेपाली', 'tag' => 'ne-NP'],
            'hi' => ['name' => 'Hindi', 'native' => 'हिन्दी', 'tag' => 'hi-IN'],
            'bn' => ['name' => 'Bengali', 'native' => 'বাংলা', 'tag' => 'bn-BD'],
            'es' => ['name' => 'Spanish', 'native' => 'Español', 'tag' => 'es-ES'],
            'fr' => ['name' => 'French', 'native' => 'Français', 'tag' => 'fr-FR'],
            'ar' => ['name' => 'Arabic', 'native' => 'العربية', 'tag' => 'ar-SA'],
            'zh' => ['name' => 'Chinese', 'native' => '中文', 'tag' => 'zh-CN'],
        ];
    }

    /**
     * The company's full list for the admin screen: built-ins plus its custom ones, each flagged `custom` and `enabled`.
     *
     * @param  list<string>  $hidden  codes switched off
     * @param  list<array{code: string, name: string, native: string, tag: string}>  $custom
     * @return array<string, array{name: string, native: string, tag: string, custom: bool, enabled: bool}>
     */
    public static function build(array $hidden = [], array $custom = []): array
    {
        $out = [];
        foreach (self::all() as $code => $l) {
            $out[$code] = $l + ['custom' => false, 'enabled' => ! in_array($code, $hidden, true)];
        }
        foreach (self::cleanCustom($custom) as $l) {
            $out[$l['code']] = ['name' => $l['name'], 'native' => $l['native'], 'tag' => $l['tag'], 'custom' => true, 'enabled' => ! in_array($l['code'], $hidden, true)];
        }

        return $out;
    }

    /**
     * What the agent offers: only the enabled languages, without admin flags. Never empty (English is the last resort).
     *
     * @return array<string, array{name: string, native: string, tag: string}>
     */
    public static function enabled(array $hidden = [], array $custom = []): array
    {
        $out = [];
        foreach (self::build($hidden, $custom) as $code => $l) {
            if ($l['enabled']) {
                $out[$code] = ['name' => $l['name'], 'native' => $l['native'], 'tag' => $l['tag']];
            }
        }

        return $out ?: ['en' => self::all()['en']];
    }

    /**
     * Keep only well-formed custom languages (it is typed by an admin and the name goes into the AI instruction).
     *
     * @return list<array{code: string, name: string, native: string, tag: string}>
     */
    public static function cleanCustom(array $in): array
    {
        $out = [];
        $seen = array_keys(self::all());
        foreach ($in as $l) {
            if (! is_array($l)) {
                continue;
            }
            $code = strtolower(trim((string) ($l['code'] ?? '')));
            $name = trim((string) ($l['name'] ?? ''));
            $native = trim((string) ($l['native'] ?? ''));
            $tag = trim((string) ($l['tag'] ?? ''));
            if (! preg_match('/^[a-z]{2,3}$/', $code) || in_array($code, $seen, true)
                || ! preg_match('/^\p{L}[\p{L} \-]{0,39}$/u', $name)
                || ! preg_match('/^[\p{L}\p{M}][\p{L}\p{M} \-]{0,39}$/u', $native === '' ? $name : $native)
                || ! preg_match('/^[a-z]{2,3}-[A-Za-z0-9]{2,4}$/', $tag)) {
                continue;
            }
            $seen[] = $code;
            $out[] = ['code' => $code, 'name' => $name, 'native' => $native === '' ? $name : $native, 'tag' => $tag];
            if (count($out) >= self::MAX_CUSTOM) {
                break;
            }
        }

        return $out;
    }

    /** @param array<string, mixed>|null $list the company's list; the built-in one when null */
    public static function exists(?string $code, ?array $list = null): bool
    {
        return $code !== null && isset(($list ?? self::all())[$code]);
    }

    /** A valid code, or the fallback (or English) when the given one is unknown. */
    public static function pick(?string $code, ?string $fallback = null, ?array $list = null): string
    {
        return self::exists($code, $list) ? (string) $code : (self::exists($fallback, $list) ? (string) $fallback : self::DEFAULT);
    }

    public static function name(string $code, ?array $list = null): string
    {
        $list ??= self::all();

        return ($list[$code] ?? $list[self::DEFAULT] ?? self::all()['en'])['name'];
    }
}
