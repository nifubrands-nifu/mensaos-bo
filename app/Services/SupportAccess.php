<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\LicenseVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Lets a MensaOS support operator in, read-only, for a limited time. The portal signs a short-lived, single-use entry token (reason, operator,
 * end time, this host). We check the signature with the licence public key, that the token is for this host and not used before, and then
 * sign in a dedicated read-only user. Only one window is open at a time. The customer sees it in a banner and the audit log, and can end it.
 */
class SupportAccess
{
    public const EMAIL = 'support@mentor.invalid';

    public const MAX_MINUTES = 120;

    /** @return array{sid: string, op: string, reason: string, until: int, started: int}|null the open window, if any */
    public static function window(): ?array
    {
        $w = Setting::get('support_window');

        return is_array($w) && ($w['until'] ?? 0) > time() ? $w : null;
    }

    public static function isSupportUser(?User $u): bool
    {
        return $u !== null && $u->email === self::EMAIL;
    }

    /** @return string|null why it was refused, or null when the operator is in */
    public function enter(Request $r, string $token): ?string
    {
        $p = LicenseVerifier::open($token, (string) config('backoffice.license.public_key'));
        if (! $p || ($p['typ'] ?? null) !== 'support' || ($p['v'] ?? null) !== 1) {
            return 'That support link is not valid.';
        }
        if (strcasecmp((string) ($p['host'] ?? ''), $r->getHost()) !== 0) {
            return 'That support link is for a different installation.';
        }
        $now = time();
        if (($p['exp'] ?? 0) < $now || ($p['iat'] ?? $now) > $now + 300) {
            return 'That support link has expired. Ask support to open a new one.';
        }
        $used = (array) (Setting::get('support_used') ?: []);
        if (in_array($p['sid'] ?? '', $used, true)) {
            return 'That support link has already been used.';
        }
        $until = min((int) ($p['until'] ?? 0), $now + self::MAX_MINUTES * 60);
        if ($until <= $now) {
            return 'That support session has already ended.';
        }
        Setting::put('support_used', array_slice(array_merge($used, [(string) $p['sid']]), -50));
        $user = User::firstOrNew(['email' => self::EMAIL]);
        $user->fill(['name' => 'MensaOS support', 'role' => 'support', 'all_sites' => true, 'is_active' => true, 'password' => Str::random(64)])->save();
        $w = ['sid' => (string) $p['sid'], 'op' => mb_substr((string) ($p['op'] ?? 'MensaOS support'), 0, 80), 'reason' => mb_substr((string) ($p['reason'] ?? ''), 0, 255), 'until' => $until, 'started' => $now];
        Setting::put('support_window', $w);
        Auth::login($user);
        $r->session()->regenerate();
        Audit::record('support.enter', 'support', $w['sid'], null, ['operator' => $w['op'], 'until' => date('c', $until)], $w['reason'], null, $user->id);

        return null;
    }

    /** Close the window, switch the support user off. Returns true if one was open (or a stale user was still on). */
    public function end(string $how, ?int $actorId = null): bool
    {
        $w = Setting::get('support_window');
        $user = User::where('email', self::EMAIL)->first();
        $was = (is_array($w) && $w) || ($user && $user->is_active);
        if ($user && $user->is_active) {
            $user->update(['is_active' => false]);
        }
        if ($was) {
            Setting::put('support_window', null);
            Audit::record('support.'.$how, 'support', is_array($w) ? ($w['sid'] ?? null) : null, null, is_array($w) ? ['operator' => $w['op'] ?? null] : null, null, null, $actorId ?? $user?->id);
        }

        return $was;
    }
}
