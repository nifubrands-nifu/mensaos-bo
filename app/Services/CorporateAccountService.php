<?php

namespace App\Services;

use App\Models\AccountAuthorization;
use App\Models\AccountPerson;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Corporate (customer) accounts: terms, credit limit, authorised people, charges from the POS, payments, statements and ageing.
 * The ledger is append-only; the balance is its sum. The POS asks before charging (authorize holds the amount); a charge that arrives later from
 * an offline till is accepted as a fact and flags the account when it pushes the balance past the limit.
 */
class CorporateAccountService
{
    public const STATUSES = ['active' => 'Active', 'on_hold' => 'On hold', 'closed' => 'Closed'];

    public const HOLD_HOURS = 24;

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u): void
    {
        if (! $u->allows('accounts.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function cents(mixed $v, string $field, bool $allowZero = false, bool $signed = false): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match($signed ? '/^-?\d{1,10}(\.\d{1,2})?$/' : '/^\d{1,10}(\.\d{1,2})?$/', $s)) {
            $this->fail($field, 'Enter an amount with up to two decimals.');
        }
        $c = (int) round((float) $s * 100);
        if ($c === 0 && ! $allowZero) {
            $this->fail($field, 'Enter an amount above zero.');
        }

        return $c;
    }

    public function balance(CorporateAccount|int $a): int
    {
        return (int) CustomerLedger::where('corporate_account_id', $a instanceof CorporateAccount ? $a->id : $a)->sum('amount_cents');
    }

    public function holds(CorporateAccount|int $a): int
    {
        $id = $a instanceof CorporateAccount ? $a->id : $a;

        return (int) AccountAuthorization::where('corporate_account_id', $id)->where('status', 'open')->where('expires_at', '>', now())->sum('amount_cents');
    }

    public function available(CorporateAccount $a): int
    {
        return $a->status === 'active' ? max(0, (int) $a->credit_limit_cents - $this->balance($a) - $this->holds($a)) : 0;
    }

    public function save(User $by, ?CorporateAccount $a, array $in): CorporateAccount
    {
        $this->need($by);
        $limit = $this->cents($in['credit_limit'] ?? '0', 'credit_limit', true);
        $offline = $this->cents($in['offline_limit'] ?? '0', 'offline_limit', true);
        if ($offline > $limit) {
            $this->fail('offline_limit', 'The offline limit cannot be more than the credit limit.');
        }
        $terms = $in['terms_days'] ?? 30;
        if (! is_numeric($terms) || (int) $terms < 0 || (int) $terms > 180) {
            $this->fail('terms_days', 'Payment terms are 0 to 180 days.');
        }
        $email = trim((string) ($in['billing_email'] ?? ''));
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('billing_email', 'Enter a valid email address.');
        }
        $ref = trim((string) ($in['billing_ref'] ?? ''));
        if (mb_strlen($ref) > 60) {
            $this->fail('billing_ref', 'The billing reference is too long.');
        }
        $reason = trim((string) ($in['reason'] ?? ''));

        return DB::transaction(function () use ($by, $a, $in, $limit, $offline, $terms, $email, $ref, $reason) {
            if ($a) {
                $a = CorporateAccount::lockForUpdate()->findOrFail($a->id);
                if ($a->status === 'closed') {
                    throw new ApiError('A closed account cannot be changed.', 'BAD_STATE', 409);
                }
                if ((int) $a->credit_limit_cents !== $limit && $reason === '') {
                    $this->fail('reason', 'Give the reason for changing the credit limit.');
                }
            } else {
                $c = Customer::find((int) ($in['customer_id'] ?? 0)) ?? $this->fail('customer_id', 'Choose the company.');
                if ($c->type !== 'company' || $c->status !== 'active') {
                    $this->fail('customer_id', 'Only an active company customer can have an account.');
                }
                if (CorporateAccount::where('customer_id', $c->id)->exists()) {
                    $this->fail('customer_id', 'That company already has an account.');
                }
            }
            $data = ['credit_limit_cents' => $limit, 'offline_limit_cents' => $offline, 'terms_days' => (int) $terms, 'billing_ref' => $ref ?: null, 'billing_email' => $email ?: null];
            $before = $a?->only(array_keys($data));
            $raise = $a && $limit > (int) $a->credit_limit_cents;
            if ($raise) {                                              // a higher limit is a request for someone else to approve; the rest of the form applies now
                $stored = (int) $a->credit_limit_cents;
                $data['credit_limit_cents'] = $stored;
                $data['offline_limit_cents'] = min($offline, $stored);
            }
            if ($a) {
                $a->update($data);
                if ($raise) {
                    app(CreditLimitService::class)->request($by, $a, $limit, $offline > $stored ? $offline : null, $reason, $in['valid_until'] ?? null);
                }
            } else {
                $a = CorporateAccount::create($data + ['customer_id' => $c->id, 'created_by' => $by->id]);
                $a->update(['number' => 'ACC-'.str_pad((string) $a->id, 6, '0', STR_PAD_LEFT)]);
            }
            Audit::record($before ? 'account.update' : 'account.create', 'corporate_account', $a->id, $before, $data, $reason ?: null);

            return $a;
        });
    }

    /** active <-> on_hold; closing needs a zero balance and is final. */
    public function setStatus(User $by, CorporateAccount $a, string $status, ?string $reason = null): CorporateAccount
    {
        $this->need($by);
        if (! isset(self::STATUSES[$status])) {
            $this->fail('status', 'Unknown status.');
        }
        if (trim((string) $reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $a, $status, $reason) {
            $a = CorporateAccount::lockForUpdate()->findOrFail($a->id);
            if ($a->status === 'closed' || $a->status === $status) {
                throw new ApiError($a->status === 'closed' ? 'A closed account cannot be reopened.' : "The account is already {$status}.", 'BAD_STATE', 409);
            }
            if ($status === 'closed' && $this->balance($a) !== 0) {
                throw new ApiError('The balance must be zero before the account is closed.', 'BAD_STATE', 409);
            }
            $before = ['status' => $a->status];
            $a->update(['status' => $status]);
            if ($status === 'closed') {
                AccountPerson::where('corporate_account_id', $a->id)->update(['is_active' => false]);
                AccountAuthorization::where('corporate_account_id', $a->id)->where('status', 'open')->update(['status' => 'expired']);
            }
            Audit::record('account.status', 'corporate_account', $a->id, $before, ['status' => $status], $reason);

            return $a;
        });
    }

    public function addPerson(User $by, CorporateAccount $a, array $in): AccountPerson
    {
        $this->need($by);
        $name = trim((string) ($in['name'] ?? ''));
        $card = trim((string) ($in['card_number'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->fail('name', 'Enter the person\'s name.');
        }
        if ($card !== '' && (mb_strlen($card) > 40 || AccountPerson::where('card_number', $card)->exists() || Customer::where('card_number', $card)->exists())) {
            $this->fail('card_number', 'That card number is already in use or too long.');
        }
        $per = ($in['per_txn_limit'] ?? '') === '' ? null : $this->cents($in['per_txn_limit'], 'per_txn_limit');
        $cust = ($in['customer_id'] ?? '') === '' ? null : (int) $in['customer_id'];
        if ($cust && ! Customer::where('id', $cust)->where('status', 'active')->exists()) {
            $this->fail('customer_id', 'Choose an active customer.');
        }
        if ($a->status === 'closed') {
            throw new ApiError('A closed account cannot be changed.', 'BAD_STATE', 409);
        }
        $p = AccountPerson::create(['corporate_account_id' => $a->id, 'name' => $name, 'card_number' => $card ?: null, 'customer_id' => $cust, 'per_txn_limit_cents' => $per]);
        Audit::record('account.person_add', 'corporate_account', $a->id, null, ['name' => $name, 'card' => $card ?: null]);

        return $p;
    }

    public function removePerson(User $by, AccountPerson $p): void
    {
        $this->need($by);
        $p->update(['is_active' => false, 'card_number' => null]);
        Audit::record('account.person_remove', 'corporate_account', $p->corporate_account_id, ['name' => $p->name], null);
    }

    // ------------------------------------------------------------ the POS asks first

    /** @return array{0: CorporateAccount, 1: AccountPerson|null}|null */
    public function resolve(string $ref): ?array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        $person = AccountPerson::where('card_number', $ref)->where('is_active', true)->first();
        if ($person) {
            $a = CorporateAccount::find($person->corporate_account_id);

            return $a ? [$a, $person] : null;
        }
        $c = Customer::where('number', $ref)->orWhere('card_number', $ref)->first();
        $c = $c ? app(CustomerService::class)->resolve($c->id) : null;
        $a = $c ? CorporateAccount::where('customer_id', $c->id)->first() : null;

        return $a ? [$a, null] : null;
    }

    /** @return array<string, mixed> approved with a hold, or denied with a code */
    public function authorize(Site $site, string $ref, mixed $amountCents, string $orderRef, string $key): array
    {
        if (! is_numeric($amountCents) || (int) $amountCents < 1 || mb_strlen($key) < 8 || mb_strlen($key) > 64 || $orderRef === '' || mb_strlen($orderRef) > 40) {
            throw new ApiError('amount_cents, order_ref and a key of 8 to 64 characters are needed.', 'INVALID', 422);
        }
        $amount = (int) $amountCents;
        $existing = AccountAuthorization::where('idempotency_key', $key)->first();
        if ($existing) {
            $acct = CorporateAccount::find($existing->corporate_account_id);

            return ['approved' => true, 'authorization' => $existing->id, 'amount_cents' => (int) $existing->amount_cents, 'available_cents' => $this->available($acct), 'repeat' => true];
        }
        $found = $this->resolve($ref);
        if (! $found) {
            return ['approved' => false, 'code' => 'UNKNOWN', 'message' => 'No corporate account for that card or number.'];
        }
        [$acct, $person] = $found;
        $deny = fn (string $code, string $msg) => ['approved' => false, 'code' => $code, 'message' => $msg];
        if ($acct->status !== 'active') {
            return $deny($acct->status === 'closed' ? 'CLOSED' : 'ON_HOLD', 'The account is '.str_replace('_', ' ', $acct->status).'.');
        }
        if ($person && $person->per_txn_limit_cents !== null && $amount > (int) $person->per_txn_limit_cents) {
            return $deny('OVER_PERSON_LIMIT', 'This person may charge up to '.number_format($person->per_txn_limit_cents / 100, 2).' at a time.');
        }

        return DB::transaction(function () use ($acct, $site, $amount, $orderRef, $key, $deny) {
            $a = CorporateAccount::lockForUpdate()->find($acct->id);
            AccountAuthorization::where('corporate_account_id', $a->id)->where('status', 'open')->where('expires_at', '<=', now())->update(['status' => 'expired']);
            $avail = $this->available($a);
            if ($amount > $avail) {
                return $deny('OVER_LIMIT', 'The account has '.number_format($avail / 100, 2).' left of its limit.') + ['available_cents' => $avail];
            }
            $h = AccountAuthorization::create(['corporate_account_id' => $a->id, 'site_id' => $site->id, 'order_ref' => $orderRef, 'amount_cents' => $amount, 'idempotency_key' => $key, 'expires_at' => now()->addHours(self::HOLD_HOURS)]);

            return ['approved' => true, 'authorization' => $h->id, 'amount_cents' => $amount, 'available_cents' => $avail - $amount];
        });
    }

    // ------------------------------------------------------------ charges from the POS

    /**
     * Account tenders on closed sales become charges on the customer's account. A sale payment charges once; if it changes later (refund, void)
     * the difference is posted, never an edit. @return array{posted: int, unmatched: int, over_limit: int}
     */
    public function syncCharges(): array
    {
        $r = ['posted' => 0, 'unmatched' => 0, 'over_limit' => 0];
        $rows = DB::table('sale_payments')->join('sales', fn ($j) => $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id'))
            ->where('sale_payments.method', 'account')->whereNotNull('sales.customer_id')
            ->get(['sale_payments.id as pid', 'sale_payments.site_id', 'sale_payments.pos_order_id', 'sale_payments.amount_cents as amt', 'sale_payments.refunded_cents as ref', 'sales.status', 'sales.business_date', 'sales.customer_id']);
        $touched = [];
        foreach ($rows as $p) {
            $c = app(CustomerService::class)->resolve((int) $p->customer_id);
            $acct = $c ? CorporateAccount::where('customer_id', $c->id)->first() : null;
            if (! $acct) {
                $r['unmatched']++;

                continue;
            }
            $target = $p->status === 'closed' ? (int) $p->amt - (int) $p->ref : 0;
            $posted = (int) CustomerLedger::where('ref_type', 'sale_payment')->where('ref_id', $p->pid)->sum('amount_cents');
            $delta = $target - $posted;
            if ($delta === 0) {
                continue;
            }
            $n = CustomerLedger::where('ref_type', 'sale_payment')->where('ref_id', $p->pid)->count();
            try {
                DB::transaction(function () use ($acct, $p, $delta, $n) {
                    CustomerLedger::create(['corporate_account_id' => $acct->id, 'type' => $delta > 0 ? 'charge' : 'refund', 'amount_cents' => $delta, 'business_date' => substr((string) $p->business_date, 0, 10), 'site_id' => $p->site_id,
                        'ref_type' => 'sale_payment', 'ref_id' => $p->pid, 'source_key' => 'sp:'.$p->pid.($n ? '#'.($n + 1) : ''), 'reference' => 'Order '.$p->pos_order_id, 'reason' => $n ? 'Changed after the sale' : null]);
                    if ($delta > 0) {
                        AccountAuthorization::where('corporate_account_id', $acct->id)->where('status', 'open')->where('order_ref', (string) $p->pos_order_id)->update(['status' => 'used', 'used_at' => now()]);
                    }
                });
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                continue;                                              // a parallel run posted it
            }
            $r['posted']++;
            $touched[$acct->id] = true;
        }
        foreach (array_keys($touched) as $id) {
            $a = CorporateAccount::find($id);
            $over = $this->balance($a) > (int) $a->credit_limit_cents;
            if ($over !== (bool) $a->over_limit) {
                $a->update(['over_limit' => $over]);
            }
            $r['over_limit'] += $over ? 1 : 0;
        }

        return $r;
    }

    // ------------------------------------------------------------ money in, corrections

    public function payment(User $by, CorporateAccount $a, mixed $amount, int $financialAccountId, string $reference): CustomerLedger
    {
        $this->need($by);
        $c = $this->cents($amount, 'amount');
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 80) {
            $this->fail('reference', 'Enter the payment reference (bank slip, transfer or cheque number).');
        }

        return DB::transaction(function () use ($by, $a, $c, $financialAccountId, $reference) {
            $a = CorporateAccount::lockForUpdate()->findOrFail($a->id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed account cannot take payments.', 'BAD_STATE', 409);
            }
            $fin = app(FinanceService::class);
            $acct = $fin->lockAccountFor($by, $financialAccountId);
            $e = $fin->postEntry($acct, $c, 'customer_payment', $by, ['ref_type' => 'corporate_account', 'ref_id' => $a->id, 'reference' => $reference, 'reason' => 'Payment from account '.$a->number]);
            $row = CustomerLedger::create(['corporate_account_id' => $a->id, 'type' => 'payment', 'amount_cents' => -$c, 'business_date' => now()->toDateString(), 'reference' => $reference, 'account_entry_id' => $e->id, 'user_id' => $by->id]);
            $this->flag($a);
            Audit::record('account.payment', 'corporate_account', $a->id, null, ['amount_cents' => $c, 'reference' => $reference, 'entry' => $e->id]);

            return $row;
        });
    }

    /** credit = a credit note (amount above zero, lowers the balance); adjustment = a signed correction. Both need a reason. */
    public function adjust(User $by, CorporateAccount $a, string $kind, mixed $amount, string $reason): CustomerLedger
    {
        $this->need($by);
        if (! in_array($kind, ['credit', 'adjustment'], true)) {
            $this->fail('kind', 'Choose a credit note or an adjustment.');
        }
        $c = $this->cents($amount, 'amount', false, $kind === 'adjustment');
        $c = $kind === 'credit' ? -abs($c) : $c;
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $a, $kind, $c, $reason) {
            $a = CorporateAccount::lockForUpdate()->findOrFail($a->id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed account cannot be changed.', 'BAD_STATE', 409);
            }
            $row = CustomerLedger::create(['corporate_account_id' => $a->id, 'type' => $kind, 'amount_cents' => $c, 'business_date' => now()->toDateString(), 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
            $this->flag($a);
            Audit::record('account.'.$kind, 'corporate_account', $a->id, null, ['amount_cents' => $c], $reason);

            return $row;
        });
    }

    public function reverse(User $by, int $entryId, string $reason): CustomerLedger
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $entryId, $reason) {
            $e = CustomerLedger::lockForUpdate()->findOrFail($entryId);
            $a = CorporateAccount::lockForUpdate()->findOrFail($e->corporate_account_id);
            if ($e->type === 'reversal' || CustomerLedger::where('reverses_id', $e->id)->exists()) {
                throw new ApiError($e->type === 'reversal' ? 'A reversal cannot be reversed.' : 'That entry was already reversed.', 'BAD_STATE', 409);
            }
            $accountEntry = null;
            if ($e->type === 'payment' && $e->account_entry_id) {
                $fin = app(FinanceService::class);
                $orig = \App\Models\AccountEntry::findOrFail($e->account_entry_id);
                $fa = $fin->lockAccountFor($by, $orig->financial_account_id);
                $accountEntry = $fin->postEntry($fa, -$orig->amount_cents, 'reversal', $by, ['reverses_id' => $orig->id, 'ref_type' => 'corporate_account', 'ref_id' => $a->id, 'reason' => mb_substr(trim($reason), 0, 255)]);
            }
            $row = CustomerLedger::create(['corporate_account_id' => $a->id, 'type' => 'reversal', 'amount_cents' => -$e->amount_cents, 'business_date' => now()->toDateString(), 'reverses_id' => $e->id, 'reason' => mb_substr(trim($reason), 0, 255),
                'account_entry_id' => $accountEntry?->id, 'user_id' => $by->id]);
            $this->flag($a);
            Audit::record('account.reverse', 'corporate_account', $a->id, ['entry' => $e->id, 'amount_cents' => $e->amount_cents], ['reversal' => $row->id], $reason);

            return $row;
        });
    }

    private function flag(CorporateAccount $a): void
    {
        $over = $this->balance($a) > (int) $a->credit_limit_cents;
        if ($over !== (bool) $a->over_limit) {
            $a->update(['over_limit' => $over]);
        }
    }

    // ------------------------------------------------------------ statements

    /** @return array<string, mixed> */
    public function statement(CorporateAccount $a, string $from, string $to): array
    {
        $from = AccountingService::parseDate($from, 'from');
        $to = AccountingService::parseDate($to, 'to');
        if ($from > $to) {
            $this->fail('from', 'The start date is after the end date.');
        }
        $opening = (int) CustomerLedger::where('corporate_account_id', $a->id)->where('business_date', '<', $from)->sum('amount_cents');
        $bal = $opening;
        $rows = [];
        foreach (CustomerLedger::where('corporate_account_id', $a->id)->whereBetween('business_date', [$from, $to])->orderBy('business_date')->orderBy('id')->get() as $e) {
            $bal += $e->amount_cents;
            $rows[] = ['id' => $e->id, 'date' => $e->business_date instanceof Carbon ? $e->business_date->toDateString() : substr((string) $e->business_date, 0, 10), 'type' => $e->type, 'reference' => $e->reference, 'reason' => $e->reason, 'amount' => (int) $e->amount_cents, 'balance' => $bal];
        }
        $table = [['Date', 'Type', 'Reference', 'Note', 'Amount', 'Balance'], [$from, 'Opening balance', '', '', '', number_format($opening / 100, 2, '.', '')]];
        foreach ($rows as $r) {
            $table[] = [$r['date'], $r['type'], $r['reference'], $r['reason'], number_format($r['amount'] / 100, 2, '.', ''), number_format($r['balance'] / 100, 2, '.', '')];
        }

        return ['from' => $from, 'to' => $to, 'opening' => $opening, 'rows' => $rows, 'closing' => $bal, 'table' => $table];
    }

    /** What is owed, by how late it is. Payments and credits settle the oldest charges first. @return array<string, int> */
    public function ageing(CorporateAccount $a, ?string $asOf = null): array
    {
        $asOf = $asOf ? AccountingService::parseDate($asOf, 'to') : now()->toDateString();
        $lots = [];
        $credit = 0;
        foreach (CustomerLedger::where('corporate_account_id', $a->id)->where('business_date', '<=', $asOf)->orderBy('business_date')->orderBy('id')->get() as $e) {
            if ($e->amount_cents > 0) {
                $lots[] = ['due' => Carbon::parse($e->business_date)->addDays((int) $a->terms_days)->toDateString(), 'left' => (int) $e->amount_cents];
            } else {
                $credit += -(int) $e->amount_cents;
            }
        }
        foreach ($lots as &$l) {
            $use = min($credit, $l['left']);
            $l['left'] -= $use;
            $credit -= $use;
        }
        unset($l);
        $b = ['current' => 0, 'd1_30' => 0, 'd31_60' => 0, 'd61_90' => 0, 'd90_plus' => 0, 'unapplied_credit' => $credit];
        foreach ($lots as $l) {
            $late = (int) Carbon::parse($l['due'])->diffInDays(Carbon::parse($asOf), false);
            $k = $late <= 0 ? 'current' : ($late <= 30 ? 'd1_30' : ($late <= 60 ? 'd31_60' : ($late <= 90 ? 'd61_90' : 'd90_plus')));
            $b[$k] += $l['left'];
        }
        $b['total'] = array_sum(array_diff_key($b, ['unapplied_credit' => 1, 'total' => 1])) - $credit;

        return $b;
    }
}
