<?php

namespace App\Services\Messaging;

final class Phone
{
    /** "0712 345 678" with country code 254 becomes "+254712345678". Null when it cannot be a phone number. */
    public static function e164(string $raw, string $countryCode = '254'): ?string
    {
        $raw = trim($raw);
        $plus = str_starts_with($raw, '+');
        $d = preg_replace('/\D+/', '', $raw) ?? '';
        if ($d === '') {
            return null;
        }
        if (! $plus) {
            if (str_starts_with($d, '00')) {
                $d = substr($d, 2);
            } elseif (str_starts_with($d, '0')) {
                $d = $countryCode.substr($d, 1);
            } elseif (! str_starts_with($d, $countryCode) && strlen($d) <= 9) {
                $d = $countryCode.$d;
            }
        }

        return strlen($d) >= 9 && strlen($d) <= 15 ? '+'.$d : null;
    }
}
