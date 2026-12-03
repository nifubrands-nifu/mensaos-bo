<?php

namespace App\Services;

use Illuminate\Support\Facades\RateLimiter;

/** Per-account-and-address lockout on top of the per-address request throttle: 5 wrong passwords lock that pair for 15 minutes. A success clears it. */
class LoginGuard
{
    public const MAX = 5;

    public const MINUTES = 15;

    private static function key(string $email, ?string $ip): string
    {
        return 'login:'.sha1(mb_strtolower(trim($email)).'|'.($ip ?? ''));
    }

    public static function secondsLeft(string $email, ?string $ip): int
    {
        $k = self::key($email, $ip);

        return RateLimiter::tooManyAttempts($k, self::MAX) ? RateLimiter::availableIn($k) : 0;
    }

    public static function fail(string $email, ?string $ip): bool
    {
        $k = self::key($email, $ip);
        RateLimiter::hit($k, self::MINUTES * 60);

        return RateLimiter::tooManyAttempts($k, self::MAX);
    }

    public static function clear(string $email, ?string $ip): void
    {
        RateLimiter::clear(self::key($email, $ip));
    }
}
