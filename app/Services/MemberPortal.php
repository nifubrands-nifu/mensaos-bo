<?php

namespace App\Services;

use App\Mail\MemberCodeMail;
use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\CustomerContact;
use App\Models\CustomerRequest;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\Site;
use App\Models\Voucher;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * What a loyalty member can do for themselves: sign in with an emailed one-time code (new people are signed up by the same step), see points,
 * tier, history and vouchers, show a membership card, set marketing consent, and ask for their data to be exported or erased.
 * It works on this business's customers only. Whether an email is known is never revealed: asking for a code always looks the same.
 */
class MemberPortal
{
    public const LABELS = ['earn' => 'Purchase', 'bonus' => 'Bonus', 'adjust' => 'Adjustment', 'redeem' => 'Points used', 'expire' => 'Points expired', 'reversal' => 'Correction'];

    public static function enabled(): bool
    {
        return (bool) config('backoffice.member.enabled');
    }

    private function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', $email.'|'.$code, (string) config('app.key'));
    }

    private function email(string $e): string
    {
        $e = mb_strtolower(trim($e));
        if (! filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 190) {
            throw new ApiError('Enter a valid email address.', 'VALIDATION_FAILED', 422);
        }

        return $e;
    }

    // ------------------------------------------------------------ signing in

    /** Always succeeds from the caller's point of view. */
    public function requestCode(string $email, ?string $name, ?string $ip): void
    {
        $email = $this->email($email);
        $recent = DB::table('member_codes')->where('email', $email)->where('created_at', '>', now()->subMinutes(15))->count();
        if ($recent >= (int) config('backoffice.member.codes_per_15_min')) {
            return;
        }
        if (! $this->customerFor($email) && ! config('backoffice.member.allow_signup')) {
            return;
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $minutes = (int) config('backoffice.member.code_minutes');
        DB::table('member_codes')->insert(['email' => $email, 'code_hash' => $this->hash($email, $code), 'name_hint' => $name ? mb_substr(trim($name), 0, 120) : null,
            'expires_at' => now()->addMinutes($minutes), 'ip' => $ip, 'created_at' => now()]);
        try {
            Mail::to($email)->send(new MemberCodeMail($code, $minutes));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** @return array{token: string, expires_at: string, created: bool} */
    public function verify(string $email, string $code, ?string $device, bool $marketing): array
    {
        $email = $this->email($email);
        $row = DB::table('member_codes')->where('email', $email)->whereNull('used_at')->where('expires_at', '>', now())->orderByDesc('id')->first();
        $bad = new ApiError('That code is wrong or has expired. Ask for a new one.', 'CODE_INVALID', 422);
        if (! $row || $row->attempts >= (int) config('backoffice.member.max_attempts')) {
            throw $bad;
        }
        DB::table('member_codes')->where('id', $row->id)->increment('attempts');
        if (! hash_equals($row->code_hash, $this->hash($email, trim($code)))) {
            throw $bad;
        }
        DB::table('member_codes')->where('id', $row->id)->update(['used_at' => now()]);

        return DB::transaction(function () use ($email, $row, $device, $marketing) {
            $c = $this->customerFor($email);
            $created = false;
            if (! $c) {
                if (! config('backoffice.member.allow_signup')) {
                    throw new ApiError('Sign-up is closed.', 'SIGNUP_CLOSED', 403);
                }
                $name = trim((string) $row->name_hint) ?: Str::before($email, '@');
                $c = Customer::create(['display_name' => $name, 'type' => 'person', 'source' => 'web', 'last_activity_at' => now()]);
                $c->update(['number' => 'CUS-'.str_pad((string) $c->id, 6, '0', STR_PAD_LEFT)]);
                CustomerContact::create(['customer_id' => $c->id, 'kind' => 'email', 'value' => $email, 'normalized' => $email, 'is_primary' => true]);
                Audit::record('customer.create', 'customer', $c->id, null, ['display_name' => $c->display_name, 'via' => 'member app']);
                $created = true;
            }
            $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
            if (! $acct) {
                $acct = LoyaltyAccount::create(['customer_id' => $c->id, 'enrolled_on' => now()->toDateString()]);
                Audit::record('loyalty.enroll', 'loyalty_account', $acct->id, null, ['customer' => $c->number, 'via' => 'member app']);
                $this->consent($c, 'email', 'marketing', $marketing);
            }
            if ($acct->status === 'closed') {
                throw new ApiError('This membership is closed. Please speak to us.', 'CLOSED', 403);
            }
            $token = 'mt_'.Str::random(48);
            $days = (int) config('backoffice.member.token_days');
            DB::table('member_tokens')->insert(['customer_id' => $c->id, 'token_hash' => hash('sha256', $token), 'device_name' => $device ? mb_substr($device, 0, 60) : null,
                'last_used_at' => now(), 'expires_at' => now()->addDays($days), 'created_at' => now(), 'updated_at' => now()]);
            $c->update(['last_activity_at' => now()]);

            return ['token' => $token, 'expires_at' => now()->addDays($days)->toIso8601String(), 'created' => $created];
        });
    }

    /** The customer who owns this email: one that is already a member first, else the oldest. Follows merges. */
    private function customerFor(string $email): ?Customer
    {
        $ids = CustomerContact::where('kind', 'email')->where('normalized', $email)->where('is_active', true)->pluck('customer_id');
        $cs = $ids->map(fn ($id) => app(CustomerService::class)->resolve((int) $id))->filter(fn ($c) => $c && in_array($c->status, ['active', 'inactive'], true))->unique('id');
        if ($cs->isEmpty()) {
            return null;
        }
        $member = $cs->first(fn ($c) => LoyaltyAccount::where('customer_id', $c->id)->exists());

        return $member ?: $cs->sortBy('id')->first();
    }

    public static function findToken(string $token): ?object
    {
        if (! str_starts_with($token, 'mt_')) {
            return null;
        }

        return DB::table('member_tokens')->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->where('expires_at', '>', now())->first();
    }

    public function signOut(int $tokenId): void
    {
        DB::table('member_tokens')->where('id', $tokenId)->update(['revoked_at' => now()]);
    }

    // ------------------------------------------------------------ what a member sees

    /** @return array<string, mixed> */
    public function me(Customer $c): array
    {
        $acct = LoyaltyAccount::where('customer_id', $c->id)->firstOrFail();
        $loy = app(LoyaltyService::class);
        $rule = $loy->ruleOn(now()->toDateString());
        $balance = $loy->balance($acct);
        $tier = $loy->tierFor($acct->id);
        $earned = $loy->earnedLast12Months($acct->id);
        $next = collect($rule?->tiers ?? [])->first(fn ($t) => $t['from_points'] > $earned);
        $cur = Site::where('is_active', true)->orderBy('id')->value('currency') ?: 'KES';
        $consent = app(CustomerService::class)->consentNow($c->id);

        return ['business' => config('app.name'), 'birthday' => $c->birthday?->toDateString(), 'name' => $c->display_name, 'number' => $c->number, 'card' => $c->card_number ?: $c->number, 'status' => $acct->status, 'member_since' => $acct->enrolled_on?->toDateString(),
            'points' => $balance, 'point_value_cents' => $rule?->redeem_value_cents, 'worth_cents' => $rule ? $balance * (int) $rule->redeem_value_cents : null, 'currency' => $cur, 'min_redeem_points' => $rule?->min_redeem_points ?? 0,
            'tier' => $tier['name'] ?? null, 'earned_12m' => $earned, 'next_tier' => $next ? ['name' => $next['name'], 'points_needed' => $next['from_points'] - $earned] : null,
            'marketing_email' => (bool) ($consent['email.marketing'] ?? false), 'open_requests' => CustomerRequest::where('customer_id', $c->id)->where('status', 'open')->pluck('kind')->all()];
    }

    /** @return array{items: list<array<string, mixed>>, next: ?int} */
    public function history(Customer $c, ?int $before, int $limit = 30): array
    {
        $acct = LoyaltyAccount::where('customer_id', $c->id)->firstOrFail();
        $rows = LoyaltyLedger::where('loyalty_account_id', $acct->id)->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $sites = Site::whereIn('id', $rows->pluck('site_id')->filter()->unique())->pluck('name', 'id');

        // The staff reason on an entry is internal and never shown.
        return ['items' => $rows->map(fn ($r) => ['id' => $r->id, 'label' => self::LABELS[$r->type] ?? 'Points', 'points' => (int) $r->points, 'place' => $sites[$r->site_id] ?? null, 'at' => $r->created_at->toIso8601String(), 'expires_on' => $r->type === 'earn' || $r->type === 'bonus' ? substr((string) $r->expires_on, 0, 10) ?: null : null])->values()->all(),
            'next' => $more ? $rows->last()->id : null];
    }

    /** @return list<array<string, mixed>> */
    public function vouchers(Customer $c): array
    {
        $today = now()->toDateString();

        return Voucher::where('customer_id', $c->id)->where('status', 'issued')->whereColumn('uses', '<', 'max_uses')
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->orderBy('valid_to')->get()->map(fn ($v) => ['code' => $v->code, 'kind' => $v->kind, 'value_cents' => $v->value_cents, 'percent' => $v->percent_bp !== null ? $v->percent_bp / 100 : null,
                'min_spend_cents' => (int) $v->min_spend_cents, 'valid_to' => $v->valid_to?->toDateString(), 'campaign' => $v->campaign])->all();
    }

    // ------------------------------------------------------------ what a member can change

    public function consent(Customer $c, string $channel, string $purpose, bool $granted): void
    {
        $now = app(CustomerService::class)->consentNow($c->id);
        if (($now["$channel.$purpose"] ?? null) === $granted) {
            return;
        }
        ConsentRecord::create(['customer_id' => $c->id, 'channel' => $channel, 'purpose' => $purpose, 'granted' => $granted, 'source' => 'web', 'evidence' => 'member app']);
        Audit::record('customer.consent', 'customer', $c->id, null, ['channel' => $channel, 'purpose' => $purpose, 'granted' => $granted, 'source' => 'web']);
    }

    public function rename(Customer $c, string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ApiError('Enter your name (up to 120 characters).', 'VALIDATION_FAILED', 422);
        }
        $c->update(['display_name' => $name]);
        Audit::record('customer.update', 'customer', $c->id, null, ['display_name' => $name, 'via' => 'member app']);
    }

    /** A request staff must act on; we never erase or export by ourselves. */
    public function request(Customer $c, string $kind, ?string $note): CustomerRequest
    {
        if (! in_array($kind, ['export', 'erasure'], true)) {
            throw new ApiError('Choose export or erasure.', 'VALIDATION_FAILED', 422);
        }
        $open = CustomerRequest::where('customer_id', $c->id)->where('kind', $kind)->where('status', 'open')->first();
        if ($open) {
            return $open;
        }
        $r = CustomerRequest::create(['customer_id' => $c->id, 'kind' => $kind, 'note' => $note ? mb_substr(trim($note), 0, 500) : 'Asked in the member app']);
        Audit::record('customer.request_open', 'customer', $c->id, null, ['kind' => $kind, 'request' => $r->id, 'via' => 'member app']);

        return $r;
    }
}
