<?php

namespace App\Services;

use App\Models\AppDevice;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The phone apps (employee, stock, owner, Smart Control) are served from the Back Office address, but a phone can only use one after it has been
 * set up: a manager adds the device here and gets a one-time code, the phone registers with it, and from then on the phone carries its own device
 * token. How many devices each app may have is set by the licence (owner_devices, stock_devices, employee_devices, control_devices); a revoked
 * device gives its place back. Nobody is signed out of a device that is already registered when the limit is lowered.
 */
final class AppDevices
{
    public const APPS = ['staff' => 'Employee app', 'stock' => 'Stock app', 'owner' => 'Owner app', 'control' => 'Smart Control'];

    /** The licence key that limits each app. */
    private const LIMIT_KEY = ['staff' => 'employee_devices', 'stock' => 'stock_devices', 'owner' => 'owner_devices', 'control' => 'control_devices'];

    public static function required(): bool
    {
        return (bool) config('backoffice.app_devices_required', true);
    }

    public static function limit(string $app): ?int
    {
        $l = LicenseGate::status()['limits'][self::LIMIT_KEY[$app] ?? ''] ?? null;

        return $l === null ? null : (int) $l;
    }

    /** Places taken: registered devices, and codes handed out that have not expired yet. */
    public static function used(string $app): int
    {
        return AppDevice::where('app', $app)->whereNull('revoked_at')->where(fn ($q) => $q->whereNotNull('registered_at')->orWhere('code_expires_at', '>', now()))->count();
    }

    /** @return array{device: AppDevice, code: string} */
    public static function add(string $app, string $name, ?int $by): array
    {
        if (! isset(self::APPS[$app])) {
            throw new ApiError('Unknown app.', 'BAD_VALUE', 422);
        }
        $limit = self::limit($app);
        if ($limit !== null && self::used($app) >= $limit) {
            throw new ApiError('Your plan allows '.$limit.' device(s) for the '.self::APPS[$app].' and they are all in use. Remove a device you no longer use, or ask for more on your plan.', 'LICENSE_LIMIT', 403);
        }
        $code = self::newCode();
        $device = AppDevice::create(['app' => $app, 'name' => mb_substr(trim($name) ?: self::APPS[$app], 0, 80), 'code_hash' => hash('sha256', $code), 'code_expires_at' => now()->addHours((int) config('backoffice.app_device_code_hours', 48)), 'created_by' => $by]);

        return ['device' => $device, 'code' => $code];
    }

    private static function newCode(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O, 1/I/L
        do {
            $c = '';
            for ($i = 0; $i < 8; $i++) {
                $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (AppDevice::where('code_hash', hash('sha256', $c))->exists());

        return $c;
    }

    /** A phone presents its code: it becomes a registered device and gets its token (shown once). @return array{token: string, device: AppDevice} */
    public static function register(string $app, string $code, ?string $name, ?string $ip): array
    {
        $device = AppDevice::where('app', $app)->where('code_hash', hash('sha256', strtoupper(trim($code))))->whereNull('revoked_at')->whereNull('registered_at')->where('code_expires_at', '>', now())->first();
        if (! $device) {
            throw new ApiError('That code is wrong, already used or expired. Ask for a new one.', 'BAD_CODE', 422);
        }
        $token = 'dv_'.Str::random(48);
        $device->forceFill(['device_hash' => hash('sha256', $token), 'registered_at' => now(), 'code_hash' => null, 'code_expires_at' => null, 'last_seen_at' => now(), 'last_ip' => $ip,
            'name' => $name ? mb_substr(trim($name), 0, 80) : $device->name])->save();

        return ['token' => $token, 'device' => $device];
    }

    /** The registered device behind a token, for this app, or null (never registered, wrong app, revoked). */
    public static function find(?string $token, string $app): ?AppDevice
    {
        if (! $token || ! str_starts_with($token, 'dv_')) {
            return null;
        }

        return AppDevice::where('device_hash', hash('sha256', $token))->where('app', $app)->whereNotNull('registered_at')->whereNull('revoked_at')->first();
    }

    public static function touch(AppDevice $d, ?string $ip): void
    {
        if (! $d->last_seen_at || $d->last_seen_at->lt(now()->subMinute())) {
            $d->forceFill(['last_seen_at' => now(), 'last_ip' => $ip])->save();
        }
    }

    /** Takes the place back and ends every sign-in that was made on that device. */
    public static function revoke(AppDevice $d): void
    {
        DB::transaction(function () use ($d) {
            $d->forceFill(['revoked_at' => now(), 'code_hash' => null, 'code_expires_at' => null])->save();
            DB::table('user_tokens')->where('app_device_id', $d->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        });
    }
}
