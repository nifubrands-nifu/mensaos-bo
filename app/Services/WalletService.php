<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money wallets. Two kinds of program: deposit (the guest tops up, then spends) and limit (an allowance is issued each day, week or month).
 * Everything is a row in an append-only ledger with a unique source key, so a retried request is never booked twice. Balances are sums, never floats.
 * An offline spend arrives later flagged offline: it is always booked, never dropped, and if it leaves the account below zero an exception is raised for a person.
 */
class WalletService
{
    public function __construct(private readonly LoyaltyEvents $events) {}

    // ------------------------------------------------------------ reading

    public function balance(int $accountId): int
    {
        return (int) DB::table('wallet_ledger')->where('account_id', $accountId)->sum('amount_cents');
    }

    public function held(int $accountId): int
    {
        return (int) DB::table('wallet_holds')->where('account_id', $accountId)->where('state', 'held')->where('expires_at', '>', now())->sum('amount_cents');
    }

    public function available(int $accountId): int
    {
        return $this->balance($accountId) - $this->held($accountId);
    }

    public function applies(object $program, Site $site): bool
    {
        if ($program->status !== 'active' || strtoupper($program->currency) !== strtoupper((string) $site->currency)) {
            return false;
        }
        $ids = $program->site_ids ? json_decode($program->site_ids, true) : null;
        if ($ids) {
            return in_array($site->id, $ids, true);
        }

        return ! $program->chain_id || (int) $program->chain_id === (int) $site->chain_id;
    }

    /** What the till may know about a guest's wallets at this store. @return list<array<string, mixed>> */
    public function cardFor(Site $site, Customer $c): array
    {
        $out = [];
        foreach (DB::table('wallet_accounts')->where('customer_id', $c->id)->where('status', 'active')->get() as $a) {
            $p = DB::table('wallet_programs')->find($a->program_id);
            if (! $p || ! $this->applies($p, $site)) {
                continue;
            }
            $row = ['program' => $p->code, 'name' => $p->name, 'type' => $p->type, 'balance_cents' => $this->balance($a->id), 'available_cents' => $this->available($a->id), 'currency' => $p->currency,
                'offline' => ['mode' => $p->offline_mode, 'max_cents' => $p->offline_max_cents ? (int) $p->offline_max_cents : null, 'grace_hours' => (int) $p->offline_grace_hours]];
            if ($p->offline_mode !== 'none' && $a->offline_secret) {
                $row['offline']['secret'] = Crypt::decryptString($a->offline_secret);
            }
            $out[] = $row;
        }

        return $out;
    }

    // ------------------------------------------------------------ programs and accounts

    public function openAccount(object $program, Customer $c): object
    {
        $a = DB::table('wallet_accounts')->where('program_id', $program->id)->where('customer_id', $c->id)->first();
        if ($a) {
            return $a;
        }
        $id = DB::table('wallet_accounts')->insertGetId(['program_id' => $program->id, 'customer_id' => $c->id, 'status' => 'active', 'offline_secret' => Crypt::encryptString(OfflinePass::newSecret()), 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('wallet_accounts')->find($id);
    }

    public function rotateSecret(int $accountId): void
    {
        DB::table('wallet_accounts')->where('id', $accountId)->update(['offline_secret' => Crypt::encryptString(OfflinePass::newSecret()), 'updated_at' => now()]);
    }

    private function book(int $accountId, string $type, int $cents, string $key, array $extra = []): object
    {
        $row = DB::table('wallet_ledger')->where('source_key', $key)->first();
        if ($row) {
            return $row;                       // already booked: the retry gets the same answer
        }
        $id = DB::table('wallet_ledger')->insertGetId(['account_id' => $accountId, 'type' => $type, 'amount_cents' => $cents, 'source_key' => $key, 'created_at' => now()] + $extra);

        return DB::table('wallet_ledger')->find($id);
    }

    private function lock(int $accountId): object
    {
        $a = DB::table('wallet_accounts')->where('id', $accountId)->lockForUpdate()->first() ?: throw new ApiError('Account not found.', 'NOT_FOUND', 404);
        $a->status === 'active' || throw new ApiError('This wallet is '.$a->status.'.', 'ACCOUNT_'.strtoupper($a->status), 409);

        return $a;
    }

    // ------------------------------------------------------------ money in

    /** A guest pays money in (or a campaign gives it). Returns the ledger rows made (the top-up and any bonus). @return list<object> */
    public function topUp(int $accountId, int $cents, string $key, ?int $siteId, ?int $actorId, ?string $reason = null, bool $bonus = true, string $type = 'topup'): array
    {
        $cents > 0 || throw new ApiError('A top-up must be above zero.', 'VALIDATION_FAILED', 422);

        return DB::transaction(function () use ($accountId, $cents, $key, $siteId, $actorId, $reason, $bonus, $type) {
            $a = $this->lock($accountId);
            $p = DB::table('wallet_programs')->find($a->program_id);
            $p->type === 'deposit' || throw new ApiError('Only deposit programs take top-ups.', 'NOT_DEPOSIT', 422);
            $p->status === 'active' || throw new ApiError('This program is not active.', 'PROGRAM_INACTIVE', 409);
            if ($type === 'topup' && $cents < (int) $p->min_topup_cents) {
                throw new ApiError('The smallest top-up is '.number_format($p->min_topup_cents / 100, 2).' '.$p->currency.'.', 'BELOW_MINIMUM', 422);
            }
            $extra = (int) ($bonus && $type === 'topup' ? floor($cents * (float) $p->topup_bonus_percent / 100) : 0);
            $p->max_balance_cents && $this->balance($accountId) + $cents + $extra > (int) $p->max_balance_cents && throw new ApiError('That would take the wallet above its limit of '.number_format($p->max_balance_cents / 100, 2).'.', 'ABOVE_MAXIMUM', 422);
            $fresh = ! DB::table('wallet_ledger')->where('source_key', $key)->exists();
            $rows = [$this->book($accountId, $type, $cents, $key, ['site_id' => $siteId, 'reason' => $reason, 'actor_id' => $actorId])];
            $extra > 0 && $rows[] = $this->book($accountId, 'bonus', $extra, $key.':bonus', ['site_id' => $siteId, 'reason' => 'Top-up bonus', 'actor_id' => $actorId]);
            $fresh && $this->events->emit('wallet.credited', ['customer_id' => $a->customer_id, 'program' => $p->code, 'amount_cents' => $cents + $extra, 'site_id' => $siteId], $key);

            return $rows;
        });
    }

    /** Manual correction by a person with the right. A negative one may not take the wallet below zero. */
    public function adjust(User $by, int $accountId, int $cents, string $reason, string $key): object
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not adjust wallets.', 'FORBIDDEN', 403);
        $cents !== 0 || throw new ApiError('The amount cannot be zero.', 'VALIDATION_FAILED', 422);
        trim($reason) !== '' || throw new ApiError('Give a reason.', 'VALIDATION_FAILED', 422);

        return DB::transaction(function () use ($by, $accountId, $cents, $reason, $key) {
            $this->lock($accountId);
            $cents < 0 && $this->balance($accountId) + $cents < 0 && throw new ApiError('That would take the wallet below zero.', 'INSUFFICIENT', 422);
            $row = $this->book($accountId, 'adjust', $cents, $key, ['reason' => mb_substr($reason, 0, 255), 'actor_id' => $by->id]);
            Audit::record('wallet.adjust', 'wallet_account', $accountId, null, ['cents' => $cents], $reason, null, $by->id);

            return $row;
        });
    }

    // ------------------------------------------------------------ allowance

    public function periodStart(string $period, ?Carbon $now = null): string
    {
        $n = ($now ?? now())->copy();

        return match ($period) { 'weekly' => $n->startOfWeek()->toDateString(), 'monthly' => $n->startOfMonth()->toDateString(), default => $n->startOfDay()->toDateString() };
    }

    /** Issues this period's allowance to every limit account that has not had it. Unused allowance is taken back first unless the program carries it. Safe to run any number of times. @return int accounts issued */
    public function issueAllowances(): int
    {
        $n = 0;
        foreach (DB::table('wallet_programs')->where('type', 'limit')->where('status', 'active')->where('allowance_cents', '>', 0)->get() as $p) {
            $start = $this->periodStart((string) $p->period);
            foreach (DB::table('wallet_accounts')->where('program_id', $p->id)->where('status', 'active')->get() as $a) {
                if ($a->period_start === $start) {
                    continue;
                }
                DB::transaction(function () use ($a, $p, $start, &$n) {
                    $this->lock($a->id);
                    if (! $p->carry && ($bal = $this->balance($a->id)) > 0) {
                        $this->book($a->id, 'reset', -$bal, "reset:{$a->id}:{$start}", ['reason' => 'Unused allowance reset']);
                    }
                    $this->book($a->id, 'allowance', (int) $p->allowance_cents, "allow:{$a->id}:{$start}", ['reason' => ucfirst((string) $p->period).' allowance']);
                    DB::table('wallet_accounts')->where('id', $a->id)->update(['period_start' => $start, 'updated_at' => now()]);
                    $n++;
                });
            }
        }

        return $n;
    }

    // ------------------------------------------------------------ paying

    /**
     * The most this wallet can pay now for this order. Considers balance less holds, the order amount, the amount of eligible items, the per-order cap and the time window.
     *
     * @param  list<array{sku?: ?string, category?: ?string, qty?: float, unit_price_cents?: int}>  $lines
     * @return array{max_cents: int, reason: ?string}
     */
    public function maxPayable(object $program, object $account, Site $site, int $orderCents, array $lines = [], ?Carbon $at = null): array
    {
        if (! $this->applies($program, $site)) {
            return ['max_cents' => 0, 'reason' => 'This wallet cannot be used at this store.'];
        }
        $el = $program->eligible ? json_decode($program->eligible, true) : [];
        $local = ($at ?? now())->copy()->setTimezone($site->timezone ?: 'UTC');
        if (! empty($el['windows'])) {
            $in = false;
            foreach ($el['windows'] as $w) {
                $in = $in || (in_array($local->dayOfWeekIso, $w['days'] ?? [1, 2, 3, 4, 5, 6, 7], true) && $local->format('H:i') >= ($w['from'] ?? '00:00') && $local->format('H:i') <= ($w['to'] ?? '23:59'));
            }
            if (! $in) {
                return ['max_cents' => 0, 'reason' => 'This wallet cannot be used at this time of day.'];
            }
        }
        $cap = $orderCents;
        if (! empty($el['skus']) || ! empty($el['categories'])) {
            $skus = array_map('strtoupper', $el['skus'] ?? []);
            $cats = array_map('mb_strtolower', $el['categories'] ?? []);
            $cap = (int) round(collect($lines)->filter(fn ($l) => in_array(strtoupper((string) ($l['sku'] ?? '')), $skus, true) || in_array(mb_strtolower((string) ($l['category'] ?? '')), $cats, true))
                ->sum(fn ($l) => (float) ($l['qty'] ?? 1) * (int) ($l['unit_price_cents'] ?? 0)));
            $cap = min($cap, $orderCents);
            if ($cap <= 0) {
                return ['max_cents' => 0, 'reason' => 'Nothing on this order is covered by this wallet.'];
            }
        }
        $program->per_order_cap_cents && $cap = min($cap, (int) $program->per_order_cap_cents);
        $avail = $this->available($account->id);

        return $avail <= 0 ? ['max_cents' => 0, 'reason' => 'The wallet is empty.'] : ['max_cents' => min($cap, $avail), 'reason' => null];
    }

    /**
     * Takes money for an order. $edgeId is the till's own unique id for this payment, so a retry is booked once.
     * An online spend must fit; an offline one (made while the till could not reach us) is booked whatever the balance and raises an exception if it overdraws.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{ledger_id: int, paid_cents: int, balance_cents: int, repeated: bool}
     */
    public function pay(Site $site, string $programCode, Customer $c, int $cents, string $orderRef, string $edgeId, array $lines = [], bool $offline = false, ?string $holdRef = null, ?int $orderCents = null): array
    {
        $cents > 0 || throw new ApiError('The amount must be above zero.', 'VALIDATION_FAILED', 422);
        $p = DB::table('wallet_programs')->where('code', $programCode)->first() ?: throw new ApiError('That wallet program does not exist.', 'NOT_FOUND', 404);
        $a = DB::table('wallet_accounts')->where('program_id', $p->id)->where('customer_id', $c->id)->first() ?: throw new ApiError('This guest has no '.$p->name.' wallet.', 'NO_ACCOUNT', 404);
        $key = "pay:{$site->id}:{$edgeId}";

        return DB::transaction(function () use ($site, $p, $a, $c, $cents, $orderRef, $edgeId, $lines, $offline, $holdRef, $orderCents, $key) {
            $this->lock($a->id);
            if ($prev = DB::table('wallet_ledger')->where('source_key', $key)->first()) {
                return ['ledger_id' => $prev->id, 'paid_cents' => -$prev->amount_cents, 'balance_cents' => $this->balance($a->id), 'repeated' => true];
            }
            $hold = null;
            if ($holdRef) {
                $hold = DB::table('wallet_holds')->where('hold_ref', $holdRef)->where('account_id', $a->id)->lockForUpdate()->first() ?: throw new ApiError('That hold does not exist.', 'NOT_FOUND', 404);
                $hold->state === 'captured' && throw new ApiError('That hold was already used.', 'HOLD_ALREADY_CAPTURED', 409);
                ($hold->state !== 'held' || Carbon::parse($hold->expires_at)->isPast()) && throw new ApiError('That hold is no longer valid.', 'HOLD_EXPIRED', 409);
                $cents > $hold->amount_cents && throw new ApiError('That is more than was held.', 'HOLD_TOO_SMALL', 422);
            }
            if (! $offline) {
                $max = $this->maxPayable($p, $a, $site, $orderCents ?? $cents, $lines);
                // a captured hold already left the available balance, so it is paid out of its own amount
                $limit = $hold ? min($cents, $hold->amount_cents) : $max['max_cents'];
                if ($cents > $limit) {
                    throw new ApiError($max['reason'] ?: 'The wallet can pay at most '.number_format($limit / 100, 2).' '.$p->currency.' of this order.', 'INSUFFICIENT', 422);
                }
            }
            $row = $this->book($a->id, 'spend', -$cents, $key, ['site_id' => $site->id, 'order_ref' => $orderRef, 'edge_id' => $edgeId, 'offline' => $offline, 'hold_id' => $hold?->id, 'reference' => $p->code]);
            $hold && DB::table('wallet_holds')->where('id', $hold->id)->update(['state' => 'captured', 'captured_at' => now(), 'updated_at' => now()]);
            $bal = $this->balance($a->id);
            if ($offline && $bal < 0) {
                DB::table('wallet_exceptions')->insert(['account_id' => $a->id, 'kind' => 'NEGATIVE_BALANCE', 'detail' => 'An offline payment of '.number_format($cents / 100, 2).' at '.$site->name.' left the balance at '.number_format($bal / 100, 2).' '.$p->currency, 'ledger_id' => $row->id]);
            }
            $this->events->emit('wallet.debited', ['customer_id' => $c->id, 'program' => $p->code, 'amount_cents' => $cents, 'site_id' => $site->id, 'order_ref' => $orderRef, 'offline' => $offline], $key);

            return ['ledger_id' => $row->id, 'paid_cents' => $cents, 'balance_cents' => $bal, 'repeated' => false];
        });
    }

    /** Gives back what a payment took (order voided or refunded). Once per payment. */
    public function reversePayment(Site $site, string $edgeId, ?int $actorId = null, string $reason = 'Order voided'): ?object
    {
        $orig = DB::table('wallet_ledger')->where('source_key', "pay:{$site->id}:{$edgeId}")->first();
        if (! $orig) {
            return null;
        }

        return DB::transaction(function () use ($orig, $reason, $actorId, $site) {
            $this->lock($orig->account_id);

            return $this->book($orig->account_id, 'reversal', -$orig->amount_cents, "rev:{$orig->id}", ['reverses_id' => $orig->id, 'site_id' => $site->id, 'order_ref' => $orig->order_ref, 'reason' => $reason, 'actor_id' => $actorId]);
        });
    }

    /** Reverses every wallet payment of a voided order. @return int payments reversed */
    public function reverseOrder(Site $site, string $orderRef): int
    {
        $n = 0;
        foreach (DB::table('wallet_ledger')->where('site_id', $site->id)->where('order_ref', $orderRef)->where('type', 'spend')->get() as $row) {
            if (! DB::table('wallet_ledger')->where('reverses_id', $row->id)->exists()) {
                $this->reversePayment($site, (string) $row->edge_id);
                $n++;
            }
        }

        return $n;
    }

    // ------------------------------------------------------------ holds

    /** Sets money aside for a future order so it cannot be spent twice. @return array{hold_ref: string, expires_at: string} */
    public function hold(Site $site, string $programCode, Customer $c, int $cents, ?string $orderRef, int $ttlMinutes = 120, ?string $key = null): array
    {
        $p = DB::table('wallet_programs')->where('code', $programCode)->first() ?: throw new ApiError('That wallet program does not exist.', 'NOT_FOUND', 404);
        $p->allow_hold || throw new ApiError('This program does not allow holds.', 'HOLD_NOT_ALLOWED', 409);
        $a = DB::table('wallet_accounts')->where('program_id', $p->id)->where('customer_id', $c->id)->first() ?: throw new ApiError('This guest has no '.$p->name.' wallet.', 'NO_ACCOUNT', 404);
        $cents > 0 || throw new ApiError('The amount must be above zero.', 'VALIDATION_FAILED', 422);
        $ref = $key ? 'H'.strtoupper(substr(hash('sha256', $key), 0, 14)) : 'H'.strtoupper(Str::random(14));

        return DB::transaction(function () use ($site, $a, $cents, $orderRef, $ttlMinutes, $ref) {
            $this->lock($a->id);
            if ($h = DB::table('wallet_holds')->where('hold_ref', $ref)->first()) {
                return ['hold_ref' => $h->hold_ref, 'expires_at' => Carbon::parse($h->expires_at)->toIso8601String()];
            }
            $this->available($a->id) < $cents && throw new ApiError('There is not enough available to hold.', 'INSUFFICIENT', 422);
            $exp = now()->addMinutes(max(5, min(1440 * 7, $ttlMinutes)));
            DB::table('wallet_holds')->insert(['account_id' => $a->id, 'hold_ref' => $ref, 'site_id' => $site->id, 'order_ref' => $orderRef, 'amount_cents' => $cents, 'state' => 'held', 'expires_at' => $exp, 'created_at' => now(), 'updated_at' => now()]);

            return ['hold_ref' => $ref, 'expires_at' => $exp->toIso8601String()];
        });
    }

    public function release(string $holdRef, string $why = 'released'): void
    {
        DB::transaction(function () use ($holdRef, $why) {
            $h = DB::table('wallet_holds')->where('hold_ref', $holdRef)->lockForUpdate()->first() ?: throw new ApiError('That hold does not exist.', 'NOT_FOUND', 404);
            $h->state === 'captured' && throw new ApiError('That hold was already used.', 'HOLD_ALREADY_CAPTURED', 409);
            $h->state === 'held' && DB::table('wallet_holds')->where('id', $h->id)->update(['state' => $why === 'expired' ? 'expired' : 'released', 'released_at' => now(), 'updated_at' => now()]);
        });
    }

    /** @return int holds expired */
    public function expireHolds(): int
    {
        $n = 0;
        foreach (DB::table('wallet_holds')->where('state', 'held')->where('expires_at', '<=', now())->pluck('hold_ref') as $ref) {
            $this->release($ref, 'expired');
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------ offline reconciliation

    /** A till that has been offline longer than the program allows spent past its grace: raise it, never drop the payment. */
    public function flagGrace(object $program, int $accountId, string $detail): void
    {
        DB::table('wallet_exceptions')->insert(['account_id' => $accountId, 'kind' => 'GRACE_EXCEEDED', 'detail' => mb_substr($detail, 0, 255)]);
    }

    public function resolveException(User $by, int $id): void
    {
        $by->allows('loyalty.manage') || throw new ApiError('You may not resolve exceptions.', 'FORBIDDEN', 403);
        DB::table('wallet_exceptions')->where('id', $id)->where('status', 'open')->update(['status' => 'resolved', 'resolved_by' => $by->id, 'resolved_at' => now()]);
        Audit::record('wallet.exception.resolve', 'wallet_exception', $id, null, null, null, null, $by->id);
    }
}
