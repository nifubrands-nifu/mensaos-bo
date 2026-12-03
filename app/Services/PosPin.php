<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\Hash;

/** PINs of Back Office users who sign in at a till. A PIN must be unique across employees and users, because the till finds a person by PIN alone. */
class PosPin
{
    public static function lookup(string $pin): string
    {
        return hash_hmac('sha256', $pin, (string) config('app.key'));
    }

    /** @throws ApiError */
    public static function check(string $pin, ?int $exceptUserId = null): string
    {
        if (! preg_match('/^\d{4,8}$/', $pin)) {
            throw new ApiError('The POS PIN is 4 to 8 digits.', 'BAD_VALUE', 422);
        }
        if (preg_match('/^(\d)\1+$/', $pin) || in_array($pin, ['1234', '12345', '123456', '4321', '0123'], true)) {
            throw new ApiError('Choose a PIN that is not an easy guess (not 1111 or 1234).', 'BAD_VALUE', 422);
        }
        $l = self::lookup($pin);
        if (User::where('pos_pin_lookup', $l)->when($exceptUserId, fn ($q) => $q->where('id', '!=', $exceptUserId))->exists() || Employee::where('pin_lookup', $l)->exists()) {
            throw new ApiError('That PIN is already used by someone else. Choose another.', 'PIN_TAKEN', 422);
        }

        return $l;
    }

    /** @return array{pos_pin_hash: string, pos_pin_lookup: string} */
    public static function make(string $pin, ?int $exceptUserId = null): array
    {
        $l = self::check($pin, $exceptUserId);

        return ['pos_pin_hash' => Hash::driver('bcrypt')->make($pin), 'pos_pin_lookup' => $l];
    }
}
