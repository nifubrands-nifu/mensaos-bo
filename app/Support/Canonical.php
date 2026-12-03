<?php

namespace App\Support;

/**
 * The checksum contract shared with the POS: sha256 of the JSON of the package's `entities`, after decoding to plain arrays
 * (so an empty object and an empty list look the same), sorting object keys recursively, and encoding with
 * JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE. Lists keep their order.
 */
final class Canonical
{
    public static function normalize(mixed $v): mixed
    {
        return json_decode(json_encode($v), true);
    }

    public static function json(mixed $v): string
    {
        return json_encode(self::sorted(self::normalize($v)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public static function checksum(mixed $v): string
    {
        return hash('sha256', self::json($v));
    }

    private static function sorted(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map([self::class, 'sorted'], $v);
        }
        ksort($v);

        return array_map([self::class, 'sorted'], $v);
    }
}
