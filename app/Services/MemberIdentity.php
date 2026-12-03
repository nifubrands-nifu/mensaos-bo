<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\Site;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The guest's way to say who they are at the till: a short-lived, one-time code shown as a QR in the app. It carries nothing about the guest
 * (no name, no balance); the Back Office finds the guest from it. Only a keyed hash is stored. A screenshot dies in about a minute and cannot be used twice.
 */
class MemberIdentity
{
    public const TTL_SECONDS = 60;

    private function hash(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }

    /** @return array{token: string, expires_in: int} */
    public function issue(Customer $c, ?Site $site): array
    {
        $recent = DB::table('member_identity_tokens')->where('customer_id', $c->id)->where('issued_at', '>', now()->subMinute())->count();
        $recent >= 12 && throw new ApiError('Too many codes. Wait a moment.', 'RATE_LIMITED', 429);
        DB::table('member_identity_tokens')->where('customer_id', $c->id)->whereNull('consumed_at')->where('expires_at', '<=', now())->delete();
        $token = 'MOS1'.Str::upper(Str::random(20));
        DB::table('member_identity_tokens')->insert(['customer_id' => $c->id, 'token_hash' => $this->hash($token), 'site_id' => $site?->id, 'issued_at' => now(), 'expires_at' => now()->addSeconds(self::TTL_SECONDS)]);

        return ['token' => $token, 'expires_in' => self::TTL_SECONDS];
    }

    /** Used by a till: valid once, only before it expires, and only for the store it was shown for (when it named one). @return array<string, mixed> */
    public function resolve(Site $site, string $token, ?string $orderRef): array
    {
        $token = strtoupper(trim($token));
        if (! preg_match('/^MOS1[A-Z0-9]{20}$/', $token)) {
            throw new ApiError('That is not a MensaOS loyalty code.', 'TOKEN_INVALID', 422);
        }
        $row = DB::transaction(function () use ($site, $token, $orderRef) {
            $r = DB::table('member_identity_tokens')->where('token_hash', $this->hash($token))->lockForUpdate()->first();
            $r || throw new ApiError('That code is not valid. Ask the guest to refresh the code in their app.', 'TOKEN_INVALID', 422);
            $r->consumed_at && throw new ApiError('That code was already used. Ask the guest to refresh it.', 'TOKEN_USED', 409);
            \Illuminate\Support\Carbon::parse($r->expires_at)->isPast() && throw new ApiError('That code has expired. Ask the guest to refresh it.', 'TOKEN_EXPIRED', 410);
            $r->site_id && (int) $r->site_id !== (int) $site->id && throw new ApiError('That code was made for another store.', 'TOKEN_STORE', 403);
            DB::table('member_identity_tokens')->where('id', $r->id)->update(['consumed_at' => now(), 'consumed_site_id' => $site->id, 'consumed_ref' => $orderRef ? mb_substr($orderRef, 0, 60) : null]);

            return $r;
        });

        return $this->card(Customer::findOrFail($row->customer_id), $site);
    }

    /** What the till may know about a guest: a masked name, points, tier and status. No contact details. @return array<string, mixed> */
    public function card(Customer $c, ?Site $site = null): array
    {
        $c = app(CustomerService::class)->resolve($c->id) ?? $c;
        $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
        $loy = app(LoyaltyService::class);
        $rule = $loy->ruleOn(now()->toDateString());
        $points = $acct ? $loy->balance($acct) : 0;
        $parts = preg_split('/\s+/', trim($c->display_name)) ?: [];
        $masked = ($parts[0] ?? '').(isset($parts[1]) ? ' '.mb_substr($parts[1], 0, 1).'.' : '');

        return ['ref' => $c->number, 'name' => $masked, 'status' => $acct?->status ?? 'none', 'points' => $points, 'worth_cents' => $rule && $acct ? $points * (int) $rule->redeem_value_cents : 0,
            'tier' => $acct ? ($loy->tierFor($acct->id)['name'] ?? null) : null, 'member' => (bool) $acct,
            'wallets' => $site ? app(WalletService::class)->cardFor($site, $c) : [], 'categories' => app(CustomerCategories::class)->codesFor($c->id)];
    }
}
