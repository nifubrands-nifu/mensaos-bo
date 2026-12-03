<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Two-step sign-in for back-office users. Policy: Setting "mfa_required" (on = owners and anyone who can manage settings or users must have it). A code can be used once. */
class MfaService
{
    public function enrolled(User $u): bool
    {
        return DB::table('user_mfa')->where('user_id', $u->id)->whereNotNull('confirmed_at')->exists();
    }

    public function required(User $u): bool
    {
        return (bool) Setting::get('mfa_required') && ($u->isOwner() || $u->allows('settings.manage') || $u->allows('users.manage'));
    }

    /** Starts (or restarts, until confirmed) enrolment and returns the secret to show. */
    public function begin(User $u): string
    {
        if ($this->enrolled($u)) {
            throw new \App\Support\ApiError('Two-step sign-in is already on. Turn it off first to set it up again.', 'BAD_STATE', 409);
        }
        $secret = Totp::newSecret();
        DB::table('user_mfa')->updateOrInsert(['user_id' => $u->id], ['secret' => Crypt::encryptString($secret), 'confirmed_at' => null, 'last_step' => 0, 'updated_at' => now(), 'created_at' => now()]);

        return $secret;
    }

    public function pendingSecret(User $u): ?string
    {
        $r = DB::table('user_mfa')->where('user_id', $u->id)->first();

        return $r ? Crypt::decryptString($r->secret) : null;
    }

    /** Checks a code. A code already used (the same 30-second step or earlier) is refused. */
    public function check(User $u, string $code, bool $confirming = false): bool
    {
        $r = DB::table('user_mfa')->where('user_id', $u->id)->first();
        if (! $r || ($confirming ? $r->confirmed_at !== null : $r->confirmed_at === null)) {
            return false;
        }
        $step = Totp::verify(Crypt::decryptString($r->secret), $code);
        if ($step === null || $step <= (int) $r->last_step) {
            return false;
        }
        $won = DB::table('user_mfa')->where('user_id', $u->id)->where('last_step', '<', $step)->update(['last_step' => $step, 'confirmed_at' => $r->confirmed_at ?? now(), 'updated_at' => now()]);
        $won && $confirming && Audit::record('auth.mfa_on', 'user', $u->id);

        return (bool) $won;
    }

    public function disable(User $u, User $by): void
    {
        DB::table('user_mfa')->where('user_id', $u->id)->delete();
        Audit::record('auth.mfa_off', 'user', $u->id, null, ['by' => $by->id]);
    }
}
