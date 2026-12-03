<?php

namespace App\Services;

/** The one-per-line text formats of size scales and modifier groups. The POS reads the same formats (ConfigApplier::parseSizes/parseOptions). */
final class ListText
{
    /** One size per line; a trailing * marks the default. @return list<array{name: string, default: bool}> */
    public static function sizes(?string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $text) as $line) {
            $line = trim($line);
            $def = str_ends_with($line, '*');
            $name = trim(mb_substr($def ? substr($line, 0, -1) : $line, 0, 40));
            if ($name !== '' && ! isset($out[mb_strtolower($name)])) {
                $out[mb_strtolower($name)] = ['name' => $name, 'default' => $def];
            }
        }

        return array_values($out);
    }

    /** One option per line: Name | extra price | default. @return list<array{name: string, price: float, default: bool}> */
    public static function options(?string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $text) as $line) {
            $parts = array_map('trim', explode('|', $line));
            $name = mb_substr($parts[0], 0, 80);
            if ($name === '' || isset($out[mb_strtolower($name)])) {
                continue;
            }
            $out[mb_strtolower($name)] = ['name' => $name, 'price' => is_numeric($parts[1] ?? null) ? round((float) $parts[1], 2) : 0.0, 'default' => in_array(mb_strtolower($parts[2] ?? ''), ['default', '*', 'yes'], true)];
        }

        return array_values($out);
    }

    /** Names only, for lists on screen. @return list<string> */
    public static function names(string $kind, ?string $text): array
    {
        return array_map(fn ($r) => $r['name'].($r['default'] ? ' *' : ''), $kind === 'sizes' ? self::sizes($text) : self::options($text));
    }
}
