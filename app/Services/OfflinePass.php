<?php

namespace App\Services;

/**
 * Lets a till that cannot reach the Back Office still be sure who is paying: the guest's app shows an 8-digit code that changes every 5 minutes,
 * made from a secret the till learned the last time it saw the guest online. HMAC-SHA256 with dynamic truncation, the same as the app's JavaScript.
 */
final class OfflinePass
{
    public const STEP = 300;

    public static function newSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(20)), '+/', '-_'), '=');
    }

    public static function code(string $secret, ?int $at = null): string
    {
        $raw = base64_decode(strtr($secret, '-_', '+/').str_repeat('=', (4 - strlen($secret) % 4) % 4), true) ?: '';
        $h = hash_hmac('sha256', pack('J', intdiv($at ?? time(), self::STEP)), $raw, true);
        $o = ord($h[31]) & 0x0f;
        $n = unpack('N', substr($h, $o, 4))[1] & 0x7fffffff;

        return str_pad((string) ($n % 100000000), 8, '0', STR_PAD_LEFT);
    }

    /** The current window and one either side (clock drift). @return int|null the window number that matched, so a till can refuse a repeat */
    public static function verify(string $secret, string $code, ?int $at = null): ?int
    {
        $at ??= time();
        foreach ([0, -1, 1] as $d) {
            if (hash_equals(self::code($secret, $at + $d * self::STEP), trim($code))) {
                return intdiv($at, self::STEP) + $d;
            }
        }

        return null;
    }
}
