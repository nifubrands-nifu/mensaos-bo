<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Bearer tokens for the phone apps. Only a hash is stored; one token = one person, one app, one device. */
final class UserTokens
{
    public const APPS = ['stock', 'owner', 'staff', 'control'];

    /** @return array{token: string, expires_at: string} */
    public static function issue(User $user, string $app, ?string $device, ?string $ip, ?int $appDeviceId = null): array
    {
        $token = 'ut_'.Str::random(48);
        $days = (int) config('backoffice.app_token_days', 30);
        $expires = now()->addDays($days);
        DB::table('user_tokens')->insert(['user_id' => $user->id, 'app' => $app, 'token_hash' => hash('sha256', $token), 'device_name' => $device ? mb_substr($device, 0, 60) : null, 'app_device_id' => $appDeviceId,
            'last_ip' => $ip, 'last_used_at' => now(), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String()];
    }

    public static function find(string $token): ?object
    {
        if (! str_starts_with($token, 'ut_')) {
            return null;
        }

        return DB::table('user_tokens')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
    }

    public static function touch(object $row, ?string $ip): void
    {
        if (! $row->last_used_at || strtotime((string) $row->last_used_at) < time() - 60) {
            DB::table('user_tokens')->where('id', $row->id)->update(['last_used_at' => now(), 'last_ip' => $ip]);
        }
    }

    public static function revoke(int $id): void
    {
        DB::table('user_tokens')->where('id', $id)->update(['revoked_at' => now()]);
    }
}
