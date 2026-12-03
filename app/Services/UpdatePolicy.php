<?php

namespace App\Services;

use App\Models\Setting;

/**
 * What the MensaOS Admin portal last told this Back Office about its version. MensaOS applies updates itself; this only warns people that one
 * is coming, and when a version is out of support, blocks the things that grow the installation (like an expired licence). Trading continues.
 */
class UpdatePolicy
{
    /** @return array{state: string, message: ?string, offered: ?string, required_by: ?string, checked_at: ?string} */
    public static function status(): array
    {
        $base = ['state' => 'unknown', 'message' => null, 'offered' => null, 'required_by' => null, 'checked_at' => null];
        if (! LicenseGate::required()) {
            return ['state' => 'not_required'] + $base;
        }
        $st = Setting::get('update') ?: [];
        $state = (string) ($st['state'] ?? 'unknown');
        $out = ['state' => $state, 'offered' => $st['offered'] ?? null, 'required_by' => $st['required_by'] ?? null, 'checked_at' => $st['checked_at'] ?? null] + $base;
        $out['message'] = match ($state) {
            'update_due' => 'This version stops being supported on '.($out['required_by'] ?? 'a date MensaOS will confirm').'. MensaOS will update it; contact support if you need a different time.',
            'update_required' => 'This version is no longer supported, so new sites and publishing are blocked until it is updated. Sales are not affected. Contact support.',
            default => null,
        };

        return $out;
    }

    public static function blocking(): bool
    {
        return self::status()['state'] === 'update_required';
    }
}
