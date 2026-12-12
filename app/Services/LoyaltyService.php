<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\LoyaltyRule;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Loyalty: members, a points ledger, versioned earning rules, tiers, redemption and expiry.
 * Points are an append-only ledger (the balance is the sum). Earning is computed from closed sales that carry the customer: a sale earns once, and
 * if it changes later (a refund) the difference is posted. Redeeming is decided here, once per key, so a retried or double-sent redemption
 * cannot spend points twice. A rule applies by the sale's business date.
 */
class LoyaltyService
{
    public const STATUSES = ['active' => 'Active', 'suspended' => 'Suspended', 'closed' => 'Closed'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('loyalty.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function money(mixed $v, string $field): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s) || (int) round((float) $s * 100) < 1) {
            $this->fail($field, 'Enter an amount above zero.');
        }

        return (int) round((float) $s * 100);
    }

    // ------------------------------------------------------------ rules

    public function ruleOn(string $date): ?LoyaltyRule
    {
        return LoyaltyRule::where('effective_from', '<=', $date)->orderByDesc('effective_from')->first();
    }

    /** @return list<array{name: string, from_points: int, multiplier_pct: int}> */
    public function parseTiers(?string $text): array
    {
        $out = [];
        $last = -1;
        foreach (preg_split('/\r?\n/', trim((string) $text)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $p = array_map('trim', explode(',', $line));
            if (count($p) !== 3 || $p[0] === '' || mb_strlen($p[0]) > 30 || ! ctype_digit($p[1]) || ! ctype_digit($p[2])) {
                $this->fail('tiers', 'Write each tier as: name, points earned in the last 12 months, multiplier percent (e.g. Gold,2000,150).');
            }
            if ((int) $p[1] <= $last || (int) $p[2] < 100 || (int) $p[2] > 1000) {
                $this->fail('tiers', 'Tiers go from the lowest to the highest points, and the multiplier is 100 to 1000 percent.');
            }
            $last = (int) $p[1];
            $out[] = ['name' => $p[0], 'from_points' => (int) $p[1], 'multiplier_pct' => (int) $p[2]];
        }

        return $out;
    }

    public function saveRule(User $by, mixed $effectiveFrom, array $in): LoyaltyRule
    {
        $this->need($by);
        $from = AccountingService::parseDate($effectiveFrom, 'effective_from');
        $first = ! LoyaltyRule::exists();
        if (! $first && $from < now()->toDateString()) {
            $this->fail('effective_from', 'A new rule cannot start in the past: sales already earned under the rule in force then.');
        }
        $unit = $this->money($in['earn_unit'] ?? '', 'earn_unit');
        $value = $this->money($in['redeem_value'] ?? '', 'redeem_value');
        $ppu = $in['points_per_unit'] ?? 1;
        if (! is_numeric($ppu) || (int) $ppu < 1 || (int) $ppu > 1000) {
            $this->fail('points_per_unit', 'Points per step are 1 to 1000.');
        }
        $exp = ($in['expiry_months'] ?? '') === '' ? null : $in['expiry_months'];
        if ($exp !== null && (! is_numeric($exp) || (int) $exp < 1 || (int) $exp > 120)) {
            $this->fail('expiry_months', 'Expiry is 1 to 120 months, or leave it blank for never.');
        }
        $min = $in['min_redeem_points'] ?? 0;
        if (! is_numeric($min) || (int) $min < 0 || (int) $min > 1000000) {
            $this->fail('min_redeem_points', 'Enter the smallest redemption, or 0.');
        }
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'Give the reason for this rule.');
        }
        $ex = array_values(array_filter(array_map(fn ($m) => strtolower(trim($m)), explode(',', (string) ($in['exclude_methods'] ?? '')))));
        $data = ['earn_unit_cents' => $unit, 'points_per_unit' => (int) $ppu, 'redeem_value_cents' => $value, 'expiry_months' => $exp === null ? null : (int) $exp, 'min_redeem_points' => (int) $min,
            'tiers' => $this->parseTiers($in['tiers'] ?? ''), 'exclude_methods' => $ex, 'reason' => mb_substr($reason, 0, 255)];

        return DB::transaction(function () use ($by, $from, $data, $reason) {
            $r = LoyaltyRule::where('effective_from', $from)->first();
            $before = $r?->only(array_keys($data));
            $r ? $r->update($data) : $r = LoyaltyRule::create($data + ['effective_from' => $from, 'created_by' => $by->id]);
            Audit::record($before ? 'loyalty.rule_replace' : 'loyalty.rule_create', 'loyalty_rule', $r->id, $before, $data + ['effective_from' => $from], $reason);

            return $r;
        });
    }

    // ------------------------------------------------------------ members

    public function enroll(User $by, Customer $c): LoyaltyAccount
    {
        $this->need($by);

        return DB::transaction(function () use ($by, $c) {
            $c = Customer::lockForUpdate()->findOrFail($c->id);
            if ($c->status !== 'active') {
                throw new ApiError('Only an active customer can join.', 'BAD_STATE', 409);
            }
            if (LoyaltyAccount::where('customer_id', $c->id)->exists()) {
                throw new ApiError('That customer is already a member.', 'BAD_STATE', 409);
            }
            $a = LoyaltyAccount::create(['customer_id' => $c->id, 'enrolled_on' => now()->toDateString(), 'created_by' => $by->id]);
            Audit::record('loyalty.enroll', 'loyalty_account', $a->id, null, ['customer' => $c->number]);

            return $a;
        });
    }

    public function setStatus(User $by, LoyaltyAccount $a, string $status, ?string $reason): LoyaltyAccount
    {
        $this->need($by);
        if (! isset(self::STATUSES[$status])) {
            $this->fail('status', 'Unknown status.');
        }
        if (trim((string) $reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $a, $status, $reason) {
            $a = LoyaltyAccount::lockForUpdate()->findOrFail($a->id);
            if ($a->status === 'closed' || $a->status === $status) {
                throw new ApiError($a->status === 'closed' ? 'A closed membership cannot be reopened.' : "The membership is already {$status}.", 'BAD_STATE', 409);
            }
            if ($status === 'closed' && $this->balance($a) !== 0) {
                throw new ApiError('Bring the points to zero (with a reason) before closing.', 'BAD_STATE', 409);
            }
            $before = ['status' => $a->status];
            $a->update(['status' => $status]);
            Audit::record('loyalty.status', 'loyalty_account', $a->id, $before, ['status' => $status], $reason);

            return $a;
        });
    }

    public function balance(LoyaltyAccount|int $a): int
    {
        return (int) LoyaltyLedger::where('loyalty_account_id', $a instanceof LoyaltyAccount ? $a->id : $a)->sum('points');
    }

    public function earnedLast12Months(int $accountId, ?string $asOf = null): int
    {
        $asOf = $asOf ?: now()->toDateString();

        return (int) LoyaltyLedger::where('loyalty_account_id', $accountId)->whereIn('type', ['earn', 'bonus'])->where('points', '>', 0)
            ->where('created_at', '>', Carbon::parse($asOf)->subMonths(12)->startOfDay())->sum('points');
    }

    /** @return array{name: string, multiplier_pct: int}|null */
    public function tierFor(int $accountId, ?string $asOf = null): ?array
    {
        $asOf = $asOf ?: now()->toDateString();
        $rule = $this->ruleOn($asOf);
        $tier = null;
        $earned = $this->earnedLast12Months($accountId, $asOf);
        foreach ($rule?->tiers ?? [] as $t) {
            if ($earned >= $t['from_points']) {
                $tier = ['name' => $t['name'], 'multiplier_pct' => (int) $t['multiplier_pct']];
            }
        }

        return $tier;
    }

    /** Resolve a customer number or card to its active member account, following merges. */
    public function find(string $ref): ?LoyaltyAccount
    {
        $ref = trim($ref);
        $c = $ref === '' ? null : Customer::where('number', $ref)->orWhere('card_number', $ref)->first();
        $c = $c ? app(CustomerService::class)->resolve($c->id) : null;

        return $c ? LoyaltyAccount::where('customer_id', $c->id)->first() : null;
    }

    // ------------------------------------------------------------ earning from sales

    /** @return array{posted: int, skipped: int} */
    public function accrue(): array
    {
        $r = ['posted' => 0, 'skipped' => 0];
        if (! LoyaltyRule::exists()) {
            return $r;
        }
        $sales = DB::table('sales')->whereNotNull('customer_id')->whereNotNull('business_date')->orderBy('business_date')->orderBy('id')
            ->get(['id', 'site_id', 'pos_order_id', 'status', 'business_date', 'total_cents', 'tax_cents', 'refunded_cents', 'customer_id']);
        $cust = app(CustomerService::class);
        foreach ($sales as $s) {
            $c = $cust->resolve((int) $s->customer_id);
            $acct = $c ? LoyaltyAccount::where('customer_id', $c->id)->first() : null;
            $day = substr((string) $s->business_date, 0, 10);
            $rule = $this->ruleOn($day);
            if (! $acct || $acct->status !== 'active' || ! $rule || $day < $acct->enrolled_on->toDateString()) {
                $r['skipped']++;

                continue;
            }
            $f = $s->total_cents > 0 ? max(0, ($s->total_cents - $s->refunded_cents) / $s->total_cents) : 1;
            $net = (int) $s->total_cents - (int) $s->refunded_cents - (int) round($s->tax_cents * $f);
            $excluded = 0;
            if ($rule->exclude_methods) {
                foreach (DB::table('sale_payments')->where('site_id', $s->site_id)->where('pos_order_id', $s->pos_order_id)->get(['method', 'tender_label', 'amount_cents', 'refunded_cents']) as $p) {
                    $m = strtolower(trim(($p->method ?? '').' '.($p->tender_label ?? '')));
                    foreach ($rule->exclude_methods as $x) {
                        if ($x !== '' && str_contains($m, $x)) {
                            $excluded += (int) $p->amount_cents - (int) $p->refunded_cents;

                            break;
                        }
                    }
                }
            }
            $eligible = $s->status === 'closed' ? max(0, $net - max(0, $excluded)) : 0;
            $prior = LoyaltyLedger::where('loyalty_account_id', $acct->id)->where('sale_id', $s->id)->orderBy('id')->get();
            $mult = 100;
            if ($prior->isNotEmpty() && preg_match('/^x(\d+)$/', (string) $prior->first()->reference, $m)) {
                $mult = (int) $m[1];
            } elseif ($prior->isEmpty()) {
                $mult = $this->tierFor($acct->id, $day)['multiplier_pct'] ?? 100;
            }
            $target = intdiv(intdiv($eligible, max(1, (int) $rule->earn_unit_cents)) * (int) $rule->points_per_unit * $mult, 100);
            $delta = $target - (int) $prior->sum('points');
            if ($delta === 0) {
                continue;
            }
            $n = $prior->count();
            try {
                LoyaltyLedger::create(['loyalty_account_id' => $acct->id, 'type' => $delta > 0 ? 'earn' : 'reversal', 'points' => $delta, 'sale_id' => $s->id, 'site_id' => $s->site_id, 'source_key' => 'sale:'.$s->id.($n ? '#'.($n + 1) : ''),
                    'expires_on' => $delta > 0 && $rule->expiry_months ? Carbon::parse($day)->addMonths($rule->expiry_months)->toDateString() : null, 'reference' => $n ? ($prior->first()->reference ?? 'x'.$mult) : 'x'.$mult,
                    'reason' => $n ? 'Sale changed after it earned' : null]);
                $r['posted']++;
            } catch (UniqueConstraintViolationException) {
                // a parallel run did it
            }
        }

        $t = $this->accrueTickets();
        $r['posted'] += $t['posted'];
        $r['skipped'] += $t['skipped'];

        return $r;
    }

    /**
     * Points for online ticket purchases, the same way sales earn: on what was actually paid (points used are not paid money), at the tier rate, and taken back when the order is refunded.
     *
     * @return array{posted: int, skipped: int}
     */
    public function accrueTickets(): array
    {
        $r = ['posted' => 0, 'skipped' => 0];
        if (! LoyaltyRule::exists()) {
            return $r;
        }
        $cust = app(CustomerService::class);
        $orders = DB::table('ticket_orders')->whereNotNull('customer_id')->whereIn('status', ['paid', 'late_paid', 'refunded'])->orderBy('id')->get(['id', 'site_id', 'customer_id', 'status', 'total_cents', 'method', 'paid_at', 'created_at']);
        foreach ($orders as $o) {
            $c = $cust->resolve((int) $o->customer_id);
            $acct = $c ? LoyaltyAccount::where('customer_id', $c->id)->first() : null;
            $day = substr((string) ($o->paid_at ?: $o->created_at), 0, 10);
            $rule = $this->ruleOn($day);
            if (! $acct || $acct->status !== 'active' || ! $rule || $day < $acct->enrolled_on->toDateString()) {
                $r['skipped']++;

                continue;
            }
            $excluded = false;
            foreach ((array) $rule->exclude_methods as $x) {
                if ($x !== '' && str_contains(strtolower((string) $o->method), $x)) {
                    $excluded = true;
                }
            }
            $eligible = in_array($o->status, ['paid', 'late_paid'], true) && ! $excluded ? max(0, (int) $o->total_cents) : 0;
            $prior = LoyaltyLedger::where('loyalty_account_id', $acct->id)->where(fn ($q) => $q->where('source_key', 'ticket:'.$o->id)->orWhere('source_key', 'like', 'ticket:'.$o->id.'#%'))->orderBy('id')->get();
            $mult = 100;
            if ($prior->isNotEmpty() && preg_match('/^x(\d+)$/', (string) $prior->first()->reference, $m)) {
                $mult = (int) $m[1];
            } elseif ($prior->isEmpty()) {
                $mult = $this->tierFor($acct->id, $day)['multiplier_pct'] ?? 100;
            }
            $target = intdiv(intdiv($eligible, max(1, (int) $rule->earn_unit_cents)) * (int) $rule->points_per_unit * $mult, 100);
            $delta = $target - (int) $prior->sum('points');
            if ($delta === 0) {
                continue;
            }
            $n = $prior->count();
            try {
                LoyaltyLedger::create(['loyalty_account_id' => $acct->id, 'type' => $delta > 0 ? 'earn' : 'reversal', 'points' => $delta, 'site_id' => $o->site_id, 'source_key' => 'ticket:'.$o->id.($n ? '#'.($n + 1) : ''),
                    'expires_on' => $delta > 0 && $rule->expiry_months ? Carbon::parse($day)->addMonths($rule->expiry_months)->toDateString() : null, 'reference' => $n ? ($prior->first()->reference ?? 'x'.$mult) : 'x'.$mult,
                    'reason' => $delta > 0 ? 'Ticket purchase' : 'Ticket order refunded']);
                $r['posted']++;
            } catch (UniqueConstraintViolationException) {
                // a parallel run did it
            }
        }

        return $r;
    }

    // ------------------------------------------------------------ spending, corrections, expiry

    public function adjust(User $by, LoyaltyAccount $a, mixed $points, string $reason, bool $bonus = false): LoyaltyLedger
    {
        $this->need($by);
        if (! is_numeric($points) || (int) $points == 0 || abs((int) $points) > 1000000 || (string) (int) $points !== trim((string) $points) && ! is_int($points)) {
            $this->fail('points', 'Enter a whole number of points, not zero.');
        }
        $p = (int) $points;
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $a, $p, $reason, $bonus) {
            $a = LoyaltyAccount::lockForUpdate()->findOrFail($a->id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed membership cannot be changed.', 'BAD_STATE', 409);
            }
            if ($p < 0 && $this->balance($a) + $p < 0) {
                throw new ApiError('That would take the balance below zero.', 'BELOW_ZERO', 422);
            }
            $rule = $this->ruleOn(now()->toDateString());
            $row = LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => $p > 0 && $bonus ? 'bonus' : 'adjust', 'points' => $p, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id,
                'expires_on' => $p > 0 && $rule?->expiry_months ? now()->addMonths($rule->expiry_months)->toDateString() : null]);
            Audit::record('loyalty.adjust', 'loyalty_account', $a->id, null, ['points' => $p, 'bonus' => $bonus], $reason);

            return $row;
        });
    }

    /** @return array{points: int, value_cents: int, balance: int, entry: int, repeat?: bool} */
    public function redeemForUser(User $by, LoyaltyAccount $a, mixed $points, string $orderRef, string $key): array
    {
        $this->need($by);

        return $this->redeem($a, $points, $orderRef, $key, null, $by->id);
    }

    public function redeem(LoyaltyAccount $acct, mixed $points, string $orderRef, string $key, ?Site $site = null, ?int $userId = null): array
    {
        if (! is_numeric($points) || (int) $points < 1 || mb_strlen($key) < 8 || mb_strlen($key) > 64 || mb_strlen($orderRef) > 40) {
            throw new ApiError('points, a key of 8 to 64 characters and a short order reference are needed.', 'INVALID', 422);
        }
        $p = (int) $points;
        $sk = 'redeem:'.$key;
        $existing = LoyaltyLedger::where('source_key', $sk)->first();
        if ($existing) {
            $rule = $this->ruleOn(substr((string) $existing->created_at, 0, 10));

            return ['points' => -(int) $existing->points, 'value_cents' => -(int) $existing->points * (int) ($rule?->redeem_value_cents ?? 0), 'balance' => $this->balance($existing->loyalty_account_id), 'entry' => $existing->id, 'repeat' => true];
        }

        try {
            return DB::transaction(function () use ($acct, $p, $orderRef, $sk, $site, $userId) {
                $a = LoyaltyAccount::lockForUpdate()->findOrFail($acct->id);
                if ($a->status !== 'active') {
                    throw new ApiError('This membership is '.$a->status.'.', 'BAD_STATE', 409);
                }
                $rule = $this->ruleOn(now()->toDateString()) ?? throw new ApiError('There is no loyalty rule yet.', 'BAD_STATE', 409);
                if ($p < (int) $rule->min_redeem_points) {
                    throw new ApiError('The smallest redemption is '.$rule->min_redeem_points.' points.', 'INVALID', 422);
                }
                $bal = $this->balance($a);
                if ($p > $bal) {
                    throw new ApiError("Only {$bal} points are available.", 'BELOW_ZERO', 422);
                }
                $row = LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'redeem', 'points' => -$p, 'site_id' => $site?->id, 'source_key' => $sk, 'reference' => $orderRef ?: null, 'user_id' => $userId]);
                Audit::record('loyalty.redeem', 'loyalty_account', $a->id, null, ['points' => $p, 'order' => $orderRef], null, $site?->id);

                return ['points' => $p, 'value_cents' => $p * (int) $rule->redeem_value_cents, 'balance' => $bal - $p, 'entry' => $row->id];
            });
        } catch (UniqueConstraintViolationException) {
            return $this->redeem($acct, $points, $orderRef, $key, $site, $userId);   // the same key arrived twice at once: answer from the first
        }
    }

    /** Take back a redemption (a voided order) or any other row, once. */
    public function reverse(?User $by, int $entryId, string $reason, ?Site $site = null): LoyaltyLedger
    {
        if ($by) {
            $this->need($by);
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $entryId, $reason, $site) {
            $e = LoyaltyLedger::lockForUpdate()->findOrFail($entryId);
            $a = LoyaltyAccount::lockForUpdate()->findOrFail($e->loyalty_account_id);
            if ($e->type === 'reversal' || $e->type === 'expire' || LoyaltyLedger::where('reverses_id', $e->id)->exists()) {
                throw new ApiError($e->type === 'reversal' || $e->type === 'expire' ? 'That kind of entry cannot be reversed.' : 'That entry was already reversed.', 'BAD_STATE', 409);
            }
            if ($e->sale_id) {
                throw new ApiError('Points from a sale follow the sale. Adjust the points instead.', 'BAD_STATE', 409);
            }
            $row = LoyaltyLedger::create(['loyalty_account_id' => $a->id, 'type' => 'reversal', 'points' => -$e->points, 'reverses_id' => $e->id, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by?->id, 'site_id' => $site?->id]);
            Audit::record('loyalty.reverse', 'loyalty_account', $a->id, ['entry' => $e->id, 'points' => $e->points], ['reversal' => $row->id], $reason, $site?->id);

            return $row;
        });
    }

    public function reverseRedeemByKey(Site $site, string $key, string $reason): LoyaltyLedger
    {
        $e = LoyaltyLedger::where('source_key', 'redeem:'.$key)->first() ?? throw new ApiError('No redemption with that key.', 'NOT_FOUND', 404);

        return $this->reverse(null, $e->id, $reason, $site);
    }

    /**
     * Points past their expiry date that nothing has used: earlier points are used first. One expiry row per account and day.
     *
     * @return array{accounts: int, points: int}
     */
    public function expireDue(?User $by = null, ?string $asOf = null): array
    {
        if ($by) {
            $this->need($by);
        }
        $asOf = $asOf ? AccountingService::parseDate($asOf, 'to') : now()->toDateString();
        $r = ['accounts' => 0, 'points' => 0];
        foreach (LoyaltyLedger::where('points', '>', 0)->whereNotNull('expires_on')->where('expires_on', '<=', $asOf)->distinct()->pluck('loyalty_account_id') as $id) {
            DB::transaction(function () use ($id, $asOf, &$r, $by) {
                $a = LoyaltyAccount::lockForUpdate()->find($id);
                if (! $a || $a->status === 'closed') {
                    return;
                }
                $lots = (int) LoyaltyLedger::where('loyalty_account_id', $id)->where('points', '>', 0)->whereIn('type', ['earn', 'bonus', 'adjust'])->where('expires_on', '<=', $asOf)->sum('points');
                $used = -(int) LoyaltyLedger::where('loyalty_account_id', $id)->where('points', '<', 0)->sum('points') + (int) LoyaltyLedger::where('loyalty_account_id', $id)->where('type', 'reversal')->where('points', '>', 0)->sum('points');
                $due = min(max(0, $lots - $used), $this->balance($a));
                if ($due < 1) {
                    return;
                }
                try {
                    LoyaltyLedger::create(['loyalty_account_id' => $id, 'type' => 'expire', 'points' => -$due, 'source_key' => 'exp:'.$id.':'.$asOf, 'reason' => 'Expired up to '.$asOf, 'user_id' => $by?->id]);
                    $r['accounts']++;
                    $r['points'] += $due;
                    Audit::record('loyalty.expire', 'loyalty_account', $id, null, ['points' => $due, 'as_of' => $asOf]);
                } catch (UniqueConstraintViolationException) {
                    // already expired today
                }
            });
        }

        return $r;
    }
}
