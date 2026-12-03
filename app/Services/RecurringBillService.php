<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\ExpenseCategory;
use App\Models\FinancialAccount;
use App\Models\RecurringBill;
use App\Models\RecurringPayment;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Standing payments (rent, internet, water, electricity, insurance …). A template says who is paid, how much, how often, which day and by what method.
 * Every day the system makes a due bill for each period that is about to fall due (`bills:generate`), so nobody has to remember. A bill is paid from a
 * cash location or bank account in one ledger entry charged to the template's expense category; a metered bill gets its real amount first.
 */
class RecurringBillService
{
    public const FREQUENCIES = ['monthly' => ['Monthly', 1], 'quarterly' => ['Every 3 months', 3], 'biannual' => ['Every 6 months', 6], 'yearly' => ['Yearly', 12]];
    public const METHODS = ['cash' => 'Cash', 'cheque' => 'Bank cheque', 'bank' => 'Bank transfer', 'mobile' => 'Mobile money', 'debit_order' => 'Standing order / debit order'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** Which kind of account a method may be paid from. */
    public static function kindsFor(string $method): array
    {
        return match ($method) {
            'cash' => ['cash', 'petty', 'safe', 'till'],
            'mobile' => ['mobile', 'bank'],
            default => ['bank'],          // cheque, bank transfer, debit order
        };
    }

    public function save(User $by, ?RecurringPayment $p, array $in): RecurringPayment
    {
        $this->need($by, 'finance.manage');
        $name = trim((string) ($in['name'] ?? ''));
        $payee = trim((string) ($in['payee'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('name', 'Name the payment, like "Shop rent".');
        }
        if ($payee === '' || mb_strlen($payee) > 120) {
            $this->fail('payee', 'Say who is paid.');
        }
        $cat = ExpenseCategory::find((int) ($in['expense_category_id'] ?? 0));
        if (! $cat || ! $cat->is_active) {
            $this->fail('expense_category_id', 'Choose the expense category.');
        }
        $siteId = ($in['site_id'] ?? '') === '' ? null : (int) $in['site_id'];
        if ($siteId && (! Site::find($siteId) || ! $by->canSeeSite($siteId))) {
            $this->fail('site_id', 'Choose a site you can manage.');
        }
        if (! $siteId && $by->siteIds() !== null) {
            $this->fail('site_id', 'Choose a site; only users with every site can make head-office payments.');
        }
        $variable = filter_var($in['is_variable'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $amountIn = ($in['amount'] ?? '') === '' ? 0 : $in['amount'];
        if (! is_numeric($amountIn) || (float) $amountIn < 0 || (float) $amountIn > 1000000000 || (! $variable && (float) $amountIn <= 0)) {
            $this->fail('amount', $variable ? 'Enter the usual amount, or leave it at zero.' : 'Enter the amount above zero.');
        }
        $cur = strtoupper(trim((string) ($in['currency'] ?? '')));
        if (! preg_match('/^[A-Z]{3}$/', $cur)) {
            $this->fail('currency', 'Use a 3-letter currency code like KES.');
        }
        if (! isset(self::FREQUENCIES[$in['frequency'] ?? ''])) {
            $this->fail('frequency', 'Choose how often it is paid.');
        }
        $day = (int) ($in['due_day'] ?? 0);
        if ($day < 1 || $day > 31) {
            $this->fail('due_day', 'Choose the day of the month it falls due, 1 to 31.');
        }
        $starts = $this->date($in['starts_on'] ?? null, 'starts_on', 'Use the first due month like 2027-01-05.');
        $ends = ($in['ends_on'] ?? '') === '' ? null : $this->date($in['ends_on'], 'ends_on', 'Use the end date like 2027-12-31.');
        if ($ends && $ends < $starts) {
            $this->fail('ends_on', 'The end date is before the start.');
        }
        $lead = (int) ($in['lead_days'] ?? 7);
        if ($lead < 0 || $lead > 60) {
            $this->fail('lead_days', 'Make the bill 0 to 60 days before it is due.');
        }
        if (! isset(self::METHODS[$in['method'] ?? ''])) {
            $this->fail('method', 'Choose how it is paid.');
        }
        $acct = ($in['financial_account_id'] ?? '') === '' ? null : FinancialAccount::find((int) $in['financial_account_id']);
        if (($in['financial_account_id'] ?? '') !== '' && (! $acct || ! in_array($acct->kind, self::kindsFor($in['method']), true))) {
            $this->fail('financial_account_id', 'That account does not suit this method (cheques and transfers come from a bank account, cash from a cash location).');
        }
        $data = ['name' => $name, 'payee' => $payee, 'expense_category_id' => $cat->id, 'site_id' => $siteId, 'amount_cents' => (int) round((float) $amountIn * 100), 'is_variable' => $variable, 'currency' => $cur,
            'frequency' => $in['frequency'], 'due_day' => $day, 'starts_on' => $starts, 'ends_on' => $ends, 'lead_days' => $lead, 'method' => $in['method'], 'financial_account_id' => $acct?->id,
            'payee_account' => trim((string) ($in['payee_account'] ?? '')) ?: null, 'notes' => trim((string) ($in['notes'] ?? '')) ? mb_substr(trim((string) $in['notes']), 0, 255) : null,
            'is_active' => ! array_key_exists('is_active', $in) || filter_var($in['is_active'], FILTER_VALIDATE_BOOLEAN)];

        return DB::transaction(function () use ($by, $p, $data) {
            $before = $p?->only(array_keys($data));
            $p = $p ? tap($p)->update($data) : RecurringPayment::create($data + ['created_by' => $by->id]);
            Audit::record($before ? 'recurring.update' : 'recurring.create', 'recurring_payment', $p->id, $before, $data, null, $p->site_id, $by->id);
            $this->generate();   // the first bill appears straight away if it is already near

            return $p;
        });
    }

    private function date(mixed $v, string $field, string $msg): string
    {
        if (! is_string($v) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $this->fail($field, $msg);
        }

        return $v;
    }

    /** Stop or restart a standing payment. Bills already made stay. */
    public function setActive(User $by, RecurringPayment $p, bool $on): RecurringPayment
    {
        $this->need($by, 'finance.manage');
        $p->update(['is_active' => $on]);
        Audit::record($on ? 'recurring.resume' : 'recurring.stop', 'recurring_payment', $p->id, null, ['active' => $on], null, $p->site_id, $by->id);

        return $p;
    }

    /** Every due date of a template from its start up to a limit date. @return list<CarbonImmutable> */
    public static function dueDates(RecurringPayment $p, CarbonImmutable $limit): array
    {
        $step = self::FREQUENCIES[$p->frequency][1];
        $out = [];
        $m = CarbonImmutable::parse($p->starts_on->toDateString())->startOfMonth();
        for ($i = 0; $i < 600; $i++, $m = $m->addMonthsNoOverflow($step)) {
            $d = $m->day(min($p->due_day, $m->daysInMonth));
            if ($p->ends_on && $d->gt($p->ends_on)) {
                break;
            }
            if ($d->gt($limit)) {
                break;
            }
            if ($d->gte($p->starts_on)) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /** Make the bills that are due to be made. Safe to run any number of times. @return int bills created */
    public function generate(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::now()->startOfDay();
        $made = 0;
        foreach (RecurringPayment::where('is_active', true)->get() as $p) {
            $oldest = $today->subMonths(2)->startOfMonth();    // a template started long ago does not flood the list with old history
            foreach (self::dueDates($p, $today->addDays($p->lead_days)) as $due) {
                if ($due->lt($oldest)) {
                    continue;
                }
                if (RecurringBill::where('recurring_payment_id', $p->id)->whereDate('due_date', $due->toDateString())->exists()) {
                    continue;
                }
                try {
                    $b = RecurringBill::create(['recurring_payment_id' => $p->id, 'due_date' => $due->toDateString(), 'amount_cents' => $p->amount_cents, 'currency' => $p->currency, 'status' => 'due', 'method' => $p->method, 'financial_account_id' => $p->financial_account_id]);
                    $b->update(['number' => 'RB-'.str_pad((string) $b->id, 6, '0', STR_PAD_LEFT)]);
                    $made++;
                } catch (UniqueConstraintViolationException) {
                    // another run made it first
                }
            }
        }

        return $made;
    }

    /** Change a bill that has not been paid: the real amount of a metered bill, the date, the supplier's bill number. */
    public function amend(User $by, RecurringBill $b, array $in): RecurringBill
    {
        $this->need($by, 'finance.manage');

        return DB::transaction(function () use ($by, $b, $in) {
            $b = RecurringBill::lockForUpdate()->findOrFail($b->id);
            if ($b->status !== 'due') {
                throw new ApiError("A {$b->status} bill can no longer be edited.", 'BAD_STATE', 409);
            }
            if (! is_numeric($in['amount'] ?? null) || (float) $in['amount'] <= 0 || (float) $in['amount'] > 1000000000) {
                $this->fail('amount', 'Enter the amount above zero.');
            }
            $due = $this->date($in['due_date'] ?? null, 'due_date', 'Use the due date like 2027-01-05.');
            $before = $b->only(['amount_cents', 'due_date', 'invoice_ref']);
            $b->update(['amount_cents' => (int) round((float) $in['amount'] * 100), 'due_date' => $due, 'invoice_ref' => trim((string) ($in['invoice_ref'] ?? '')) ?: null]);
            Audit::record('recurring_bill.edit', 'recurring_bill', $b->id, $before, $b->only(['amount_cents', 'due_date', 'invoice_ref']), null, $b->payment->site_id, $by->id);

            return $b;
        });
    }

    /** Pay a bill: one withdrawal from the chosen account, posted to the ledger as an expense. */
    public function pay(User $by, RecurringBill $b, int $accountId, string $method, ?string $reference, ?string $paidOn = null): RecurringBill
    {
        $this->need($by, 'finance.manage');
        if (! isset(self::METHODS[$method])) {
            $this->fail('method', 'Choose how it was paid.');
        }
        $reference = trim((string) $reference);
        if (in_array($method, ['cheque', 'bank', 'mobile'], true) && $reference === '') {
            $this->fail('reference', match ($method) { 'cheque' => 'Enter the cheque number.', 'mobile' => 'Enter the mobile money confirmation code.', default => 'Enter the bank reference.' });
        }
        $paidOn = $paidOn ?: now()->toDateString();
        $this->date($paidOn, 'paid_on', 'Use the payment date like 2027-01-05.');
        if ($paidOn > now()->toDateString()) {
            $this->fail('paid_on', 'The payment date cannot be in the future.');
        }

        return DB::transaction(function () use ($by, $b, $accountId, $method, $reference, $paidOn) {
            $b = RecurringBill::with('payment')->lockForUpdate()->findOrFail($b->id);
            if ($b->status !== 'due') {
                throw new ApiError("A {$b->status} bill cannot be paid.", 'BAD_STATE', 409);
            }
            $fin = app(FinanceService::class);
            $acct = $fin->lockAccountFor($by, $accountId);
            if (! in_array($acct->kind, self::kindsFor($method), true)) {
                $this->fail('financial_account_id', 'That account does not suit this method (cheques and transfers come from a bank account, cash from a cash location).');
            }
            if ($acct->currency !== $b->currency) {
                $this->fail('financial_account_id', 'The account is in '.$acct->currency.' but the bill is in '.$b->currency.'.');
            }
            $e = $fin->postEntry($acct, -$b->amount_cents, 'bill_payment', $by, ['ref_type' => 'recurring_bill', 'ref_id' => $b->id, 'reference' => $reference !== '' ? mb_substr($reference, 0, 80) : $b->number, 'reason' => $b->payment->name.' due '.$b->due_date->toDateString()]);
            $b->update(['status' => 'paid', 'method' => $method, 'financial_account_id' => $acct->id, 'reference' => $reference !== '' ? mb_substr($reference, 0, 80) : null, 'paid_by' => $by->id, 'paid_on' => $paidOn, 'entry_id' => $e->id]);
            Audit::record('recurring_bill.pay', 'recurring_bill', $b->id, ['status' => 'due'], ['status' => 'paid', 'amount_cents' => $b->amount_cents, 'account' => $acct->id, 'method' => $method], null, $b->payment->site_id, $by->id);

            return $b;
        });
    }

    /** Undo a payment (a wrong amount or account): the money goes back and the bill is due again. */
    public function unpay(User $by, RecurringBill $b, string $reason): RecurringBill
    {
        $this->need($by, 'finance.approve');
        if (mb_strlen(trim($reason)) < 3) {
            $this->fail('reason', 'Say why the payment is being undone.');
        }

        return DB::transaction(function () use ($by, $b, $reason) {
            $b = RecurringBill::with('payment')->lockForUpdate()->findOrFail($b->id);
            if ($b->status !== 'paid') {
                throw new ApiError('Only a paid bill can have its payment undone.', 'BAD_STATE', 409);
            }
            $paid = AccountEntry::findOrFail($b->entry_id);
            $fin = app(FinanceService::class);
            $acct = $fin->lockAccountFor($by, $paid->financial_account_id);
            $fin->postEntry($acct, -$paid->amount_cents, 'reversal', $by, ['reverses_id' => $paid->id, 'ref_type' => 'recurring_bill', 'ref_id' => $b->id, 'reason' => mb_substr(trim($reason), 0, 255)]);
            $b->update(['status' => 'due', 'paid_by' => null, 'paid_on' => null, 'entry_id' => null, 'reference' => null, 'status_reason' => 'Payment undone: '.mb_substr(trim($reason), 0, 200)]);
            Audit::record('recurring_bill.unpay', 'recurring_bill', $b->id, ['status' => 'paid'], ['status' => 'due'], $reason, $b->payment->site_id, $by->id);

            return $b;
        });
    }

    /** Skip one period (the landlord waived it, the supplier billed twice). The bill stays on record as cancelled. */
    public function cancel(User $by, RecurringBill $b, string $reason): RecurringBill
    {
        $this->need($by, 'finance.manage');
        if (mb_strlen(trim($reason)) < 3) {
            $this->fail('reason', 'Say why this one is skipped.');
        }

        return DB::transaction(function () use ($by, $b, $reason) {
            $b = RecurringBill::with('payment')->lockForUpdate()->findOrFail($b->id);
            if ($b->status !== 'due') {
                throw new ApiError("A {$b->status} bill cannot be cancelled.", 'BAD_STATE', 409);
            }
            $b->update(['status' => 'cancelled', 'status_reason' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('recurring_bill.cancel', 'recurring_bill', $b->id, ['status' => 'due'], ['status' => 'cancelled'], $reason, $b->payment->site_id, $by->id);

            return $b;
        });
    }
}
