<?php

namespace App\Services;

use App\Mail\StaffNoticeMail;
use App\Models\ArAllocation;
use App\Models\ArCreditNote;
use App\Models\ArInvoice;
use App\Models\ArRecurring;
use App\Models\CorporateAccount;
use App\Models\Customer;
use App\Models\CustomerLedger;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Customer invoicing on the corporate (credit) accounts. An issued invoice is a charge on the account ledger, so balances, limits, ageing and statements
 * already include it, and it posts its own journal (receivable, revenue and VAT). Payments, deposits and credit notes are matched to invoices by allocation.
 * A payment or credit not matched to anything stays on account and is matched later. An invoice that would take the account past its limit waits for a
 * second person's credit approval. Money is in cents.
 */
class ArService
{
    public const REMINDER_DAYS = '1,14,30';

    public function __construct(private readonly AccountingService $gl, private readonly CorporateAccountService $accounts) {}

    private function need(User $u): void
    {
        if (! $u->allows('accounts.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $f, string $m): never
    {
        throw ValidationException::withMessages([$f => $m]);
    }

    private function cents(mixed $v, string $field): int
    {
        $s = trim(str_replace(',', '', (string) $v));
        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $s)) {
            $this->fail($field, 'Enter an amount like 1200.50.');
        }

        return (int) round((float) $s * 100);
    }

    /** An amount typed on a form, in cents, above zero. */
    public function priceOne(mixed $v, string $field): int
    {
        $c = $this->cents($v, $field);
        if ($c <= 0) {
            $this->fail($field, 'The amount must be more than zero.');
        }

        return $c;
    }

    /**
     * Check and price invoice lines. @param list<array<string, mixed>> $in
     *
     * @return array{rows: list<array<string, mixed>>, subtotal: int, tax: int, total: int}
     */
    public function price(array $in): array
    {
        $rows = [];
        $sub = $tax = 0;
        $vat = app(TaxService::class)->vatRate();
        foreach ($in as $l) {
            $desc = trim((string) ($l['description'] ?? ''));
            if ($desc === '' && trim((string) ($l['unit'] ?? '')) === '') {
                continue;                                              // an empty row on the form
            }
            $qty = (string) ($l['qty'] ?? '1');
            if ($desc === '' || mb_strlen($desc) > 200 || ! is_numeric($qty) || (float) $qty <= 0 || (float) $qty > 1000000) {
                $this->fail('lines', 'Each line needs a description and a quantity above zero.');
            }
            $unit = $this->cents($l['unit'] ?? '', 'lines');
            $pct = ($l['tax_pct'] ?? '') === '' ? $vat : (float) $l['tax_pct'];
            if ($pct < 0 || $pct > 100) {
                $this->fail('lines', 'Tax is a percentage from 0 to 100.');
            }
            $acc = ($l['account'] ?? '') === '' ? ChartService::byKey('sales') : GlAccount::where('id', (int) $l['account'])->where('type', 'revenue')->where('is_active', true)->first();
            if (! $acc) {
                $this->fail('lines', 'Choose a revenue account for each line.');
            }
            $net = (int) round((float) $qty * $unit);
            $t = (int) round($net * $pct / 100);
            $rows[] = ['description' => $desc, 'qty' => $qty, 'unit_cents' => $unit, 'tax_pct' => $pct, 'gl_account_id' => $acc->id, 'net_cents' => $net, 'tax_cents' => $t];
            $sub += $net;
            $tax += $t;
        }
        if (! $rows) {
            $this->fail('lines', 'Add at least one line.');
        }

        return ['rows' => $rows, 'subtotal' => $sub, 'tax' => $tax, 'total' => $sub + $tax];
    }

    private function number(string $prefix, int $id): string
    {
        return $prefix.'-'.now()->format('Y').'-'.str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    public function create(User $by, CorporateAccount $a, array $in): ArInvoice
    {
        $this->need($by);
        if ($a->status === 'closed') {
            throw new ApiError('A closed account cannot be invoiced.', 'BAD_STATE', 409);
        }
        $p = $this->price((array) ($in['lines'] ?? []));
        $issue = AccountingService::parseDate($in['issue_date'] ?? now()->toDateString(), 'issue_date');
        $due = ($in['due_date'] ?? '') === '' ? Carbon::parse($issue)->addDays((int) $a->terms_days)->toDateString() : AccountingService::parseDate($in['due_date'], 'due_date');
        if ($due < $issue) {
            $this->fail('due_date', 'The due date is before the invoice date.');
        }

        return DB::transaction(function () use ($by, $a, $in, $p, $issue, $due) {
            $inv = ArInvoice::create(['corporate_account_id' => $a->id, 'issue_date' => $issue, 'due_date' => $due, 'status' => 'draft', 'reference' => ($in['reference'] ?? '') !== '' ? mb_substr(trim((string) $in['reference']), 0, 60) : $a->billing_ref,
                'notes' => ($in['notes'] ?? '') !== '' ? mb_substr(trim((string) $in['notes']), 0, 500) : null, 'subtotal_cents' => $p['subtotal'], 'tax_cents' => $p['tax'], 'total_cents' => $p['total'], 'recurring_id' => $in['recurring_id'] ?? null, 'created_by' => $by->id]);
            $inv->update(['number' => $this->number('INV', $inv->id)]);
            foreach ($p['rows'] as $r) {
                $inv->lines()->create($r);
            }
            Audit::record('ar_invoice.create', 'ar_invoice', $inv->id, null, ['total_cents' => $p['total'], 'account' => $a->number]);

            return $inv;
        });
    }

    /** Issue a draft. Over the limit, or on hold: it waits for approval by a second person. */
    public function issue(User $by, ArInvoice $inv): ArInvoice
    {
        $this->need($by);

        return DB::transaction(function () use ($by, $inv) {
            $inv = ArInvoice::lockForUpdate()->findOrFail($inv->id);
            if ($inv->status !== 'draft') {
                throw new ApiError('Only a draft invoice is issued.', 'BAD_STATE', 409);
            }
            $a = CorporateAccount::lockForUpdate()->findOrFail($inv->corporate_account_id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed account cannot be invoiced.', 'BAD_STATE', 409);
            }
            $over = $a->status === 'on_hold' || $this->accounts->balance($a) + $this->accounts->holds($a) + (int) $inv->total_cents > (int) $a->credit_limit_cents;
            if ($over) {
                $inv->update(['status' => 'pending']);
                Audit::record('ar_invoice.pending', 'ar_invoice', $inv->id, ['status' => 'draft'], ['status' => 'pending']);

                return $inv;
            }

            return $this->book($by, $inv, $a);
        });
    }

    public function decide(User $by, ArInvoice $inv, bool $approve, ?string $note): ArInvoice
    {
        $this->need($by);

        return DB::transaction(function () use ($by, $inv, $approve, $note) {
            $inv = ArInvoice::lockForUpdate()->findOrFail($inv->id);
            if ($inv->status !== 'pending') {
                throw new ApiError('Only an invoice waiting for credit approval can be decided.', 'BAD_STATE', 409);
            }
            if ((int) $inv->created_by === $by->id) {
                throw new ApiError('Credit approval is by someone other than the person who wrote the invoice.', 'BAD_STATE', 409);
            }
            if (! $approve) {
                if (trim((string) $note) === '') {
                    $this->fail('note', 'Say why it is refused.');
                }
                $inv->update(['status' => 'rejected', 'decision_note' => mb_substr(trim((string) $note), 0, 255), 'approved_by' => $by->id]);
                Audit::record('ar_invoice.reject', 'ar_invoice', $inv->id, ['status' => 'pending'], ['status' => 'rejected'], $note);

                return $inv;
            }
            app(AuthorityService::class)->check($by, 'credit.approve', (int) $inv->total_cents);
            $a = CorporateAccount::lockForUpdate()->findOrFail($inv->corporate_account_id);
            if ($a->status === 'closed') {
                throw new ApiError('A closed account cannot be invoiced.', 'BAD_STATE', 409);
            }
            $inv->update(['approved_by' => $by->id, 'decision_note' => $note ? mb_substr(trim($note), 0, 255) : null]);

            return $this->book($by, $inv, $a);
        });
    }

    /** The charge on the ledger and the journal. Caller holds the locks. */
    private function book(User $by, ArInvoice $inv, CorporateAccount $a): ArInvoice
    {
        $row = CustomerLedger::create(['corporate_account_id' => $a->id, 'type' => 'charge', 'amount_cents' => $inv->total_cents, 'business_date' => $inv->issue_date->toDateString(), 'ref_type' => 'ar_invoice', 'ref_id' => $inv->id,
            'reference' => $inv->number, 'reason' => 'Invoice '.$inv->number, 'user_id' => $by->id]);
        $lines = [['account' => ChartService::byKey('customer_receivable')->id, 'debit' => (int) $inv->total_cents, 'credit' => 0, 'site' => $inv->site_id]];
        $rev = [];
        foreach ($inv->lines()->get() as $l) {
            $rev[$l->gl_account_id] = ($rev[$l->gl_account_id] ?? 0) + (int) $l->net_cents;
        }
        foreach ($rev as $acc => $c) {
            $lines[] = ['account' => $acc, 'debit' => 0, 'credit' => $c, 'site' => $inv->site_id];
        }
        if ($inv->tax_cents > 0) {
            $lines[] = ['account' => ChartService::byKey('vat_out')->id, 'debit' => 0, 'credit' => (int) $inv->tax_cents, 'site' => $inv->site_id];
        }
        $this->gl->post($inv->issue_date->toDateString(), 'Customer invoice '.$inv->number.' to '.$this->customerName($a), $lines, ['site_id' => $inv->site_id, 'source_type' => 'ar_invoice', 'source_id' => $inv->id, 'source_event' => 'issued']);
        $inv->update(['status' => 'issued', 'ledger_id' => $row->id]);
        app(EtimsSales::class)->report('sale', 'ar_invoice', $inv->id, '', $inv->site_id, (int) $inv->total_cents, $by);   // a credit invoice is reported to eTIMS when it is issued
        Audit::record('ar_invoice.issue', 'ar_invoice', $inv->id, null, ['number' => $inv->number, 'total_cents' => $inv->total_cents]);
        $this->applyOnAccount($by, $inv->fresh());

        return $inv->fresh();
    }

    public function customerName(CorporateAccount $a): string
    {
        return (string) (Customer::find($a->customer_id)->display_name ?? $a->number);
    }

    public function void(User $by, ArInvoice $inv, string $reason): ArInvoice
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $inv, $reason) {
            $inv = ArInvoice::lockForUpdate()->findOrFail($inv->id);
            if (! in_array($inv->status, ['draft', 'pending', 'rejected', 'issued'], true)) {
                throw new ApiError('That invoice is already void.', 'BAD_STATE', 409);
            }
            if ($inv->status === 'issued') {
                if (ArAllocation::where('ar_invoice_id', $inv->id)->exists() || ArCreditNote::where('ar_invoice_id', $inv->id)->exists()) {
                    throw new ApiError('Payments or credit notes are matched to this invoice. Unmatch them, or credit the invoice instead.', 'BAD_STATE', 409);
                }
                CustomerLedger::create(['corporate_account_id' => $inv->corporate_account_id, 'type' => 'credit', 'amount_cents' => -(int) $inv->total_cents, 'business_date' => now()->toDateString(), 'ref_type' => 'ar_void', 'ref_id' => $inv->id,
                    'reference' => $inv->number, 'reason' => 'Void of '.$inv->number.': '.mb_substr(trim($reason), 0, 150), 'user_id' => $by->id]);
                $je = JournalEntry::where('source_type', 'ar_invoice')->where('source_id', $inv->id)->where('source_event', 'issued')->first();
                if ($je) {
                    $this->gl->reverse($by, $je, 'Void of '.$inv->number.': '.$reason);
                }
            }
            app(EtimsSales::class)->voided('ar_invoice', $inv->id, $inv->site_id, (int) $inv->total_cents, $by);
            $inv->update(['status' => 'void', 'decision_note' => mb_substr(trim($reason), 0, 255)]);
            Audit::record('ar_invoice.void', 'ar_invoice', $inv->id, null, null, $reason);

            return $inv;
        });
    }

    // ------------------------------------------------------------ credit notes

    public function creditNote(User $by, ArInvoice $inv, array $lines, string $reason): ArCreditNote
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }
        $p = $this->price($lines);

        return DB::transaction(function () use ($by, $inv, $p, $reason) {
            $inv = ArInvoice::lockForUpdate()->findOrFail($inv->id);
            if ($inv->status !== 'issued') {
                throw new ApiError('Only an issued invoice can be credited.', 'BAD_STATE', 409);
            }
            $already = (int) ArCreditNote::where('ar_invoice_id', $inv->id)->sum('total_cents');
            if ($p['total'] + $already > (int) $inv->total_cents) {
                throw new ApiError('Credit notes cannot add up to more than the invoice ('.number_format(((int) $inv->total_cents - $already) / 100, 2).' left to credit).', 'BAD_STATE', 409);
            }
            $row = CustomerLedger::create(['corporate_account_id' => $inv->corporate_account_id, 'type' => 'credit', 'amount_cents' => -$p['total'], 'business_date' => now()->toDateString(), 'ref_type' => 'ar_credit', 'ref_id' => $inv->id,
                'reference' => $inv->number, 'reason' => 'Credit note on '.$inv->number.': '.mb_substr(trim($reason), 0, 150), 'user_id' => $by->id]);
            $cn = ArCreditNote::create(['ar_invoice_id' => $inv->id, 'corporate_account_id' => $inv->corporate_account_id, 'issue_date' => now()->toDateString(), 'reason' => mb_substr(trim($reason), 0, 255),
                'lines' => array_map(fn ($r) => ['description' => $r['description'], 'net_cents' => $r['net_cents'], 'tax_cents' => $r['tax_cents'], 'account' => $r['gl_account_id']], $p['rows']),
                'subtotal_cents' => $p['subtotal'], 'tax_cents' => $p['tax'], 'total_cents' => $p['total'], 'ledger_id' => $row->id, 'created_by' => $by->id]);
            $cn->update(['number' => $this->number('CN', $cn->id)]);
            $jl = [];
            foreach ($p['rows'] as $r) {
                $jl[] = ['account' => $r['gl_account_id'], 'debit' => $r['net_cents'], 'credit' => 0, 'site' => $inv->site_id];
            }
            if ($p['tax'] > 0) {
                $jl[] = ['account' => ChartService::byKey('vat_out')->id, 'debit' => $p['tax'], 'credit' => 0, 'site' => $inv->site_id];
            }
            $jl[] = ['account' => ChartService::byKey('customer_receivable')->id, 'debit' => 0, 'credit' => $p['total'], 'site' => $inv->site_id];
            $this->gl->post(now()->toDateString(), 'Credit note '.$cn->number.' on '.$inv->number.': '.$reason, $jl, ['site_id' => $inv->site_id, 'source_type' => 'ar_credit_note', 'source_id' => $cn->id, 'source_event' => 'issued']);
            $this->allocate($by, $row, $inv->fresh(), min($p['total'], $inv->outstanding()));
            app(EtimsSales::class)->report('credit_note', 'ar_credit_note', $cn->id, '', $inv->site_id, (int) $p['total'], $by);   // reported to eTIMS as a refund of the invoice
            Audit::record('ar_credit.create', 'ar_credit_note', $cn->id, null, ['total_cents' => $p['total'], 'invoice' => $inv->number], $reason);

            return $cn->fresh();
        });
    }

    // ------------------------------------------------------------ payments, deposits and allocation

    /** What is left on a payment, deposit or credit note after what has been matched to invoices. */
    public function unallocated(CustomerLedger $e): int
    {
        if ((int) $e->amount_cents >= 0 || ! in_array($e->type, ['payment', 'credit'], true) || in_array($e->ref_type, ['ar_void'], true)) {
            return 0;
        }

        return max(0, -(int) $e->amount_cents - (int) ArAllocation::where('ledger_id', $e->id)->sum('amount_cents'));
    }

    /** @return list<CustomerLedger> payments, deposits and credits on the account with something still to match */
    public function onAccount(CorporateAccount $a): array
    {
        return CustomerLedger::where('corporate_account_id', $a->id)->where('amount_cents', '<', 0)->whereIn('type', ['payment', 'credit'])->orderBy('id')->get()->filter(fn ($e) => $this->unallocated($e) > 0)->values()->all();
    }

    public function allocate(User $by, CustomerLedger $e, ArInvoice $inv, int $cents): int
    {
        $this->need($by);
        if ($cents <= 0) {
            return 0;
        }

        return DB::transaction(function () use ($by, $e, $inv, $cents) {
            $inv = ArInvoice::lockForUpdate()->findOrFail($inv->id);
            $e = CustomerLedger::lockForUpdate()->findOrFail($e->id);
            if ($inv->status !== 'issued' || (int) $inv->corporate_account_id !== (int) $e->corporate_account_id) {
                throw new ApiError('Match it to an issued invoice of the same account.', 'BAD_STATE', 409);
            }
            $use = min($cents, $this->unallocated($e), $inv->outstanding());
            if ($use <= 0) {
                return 0;
            }
            ArAllocation::create(['ar_invoice_id' => $inv->id, 'ledger_id' => $e->id, 'amount_cents' => $use, 'created_by' => $by->id]);
            $inv->update(['settled_cents' => (int) $inv->settled_cents + $use]);
            $e->type === 'payment' && app(EtimsSales::class)->report('payment', 'ar_invoice', $inv->id, 'ledger'.$e->id, $inv->site_id, $use, $by);   // a payment is logged against the invoice's eTIMS sale
            Audit::record('ar_invoice.allocate', 'ar_invoice', $inv->id, null, ['ledger' => $e->id, 'amount_cents' => $use]);

            return $use;
        });
    }

    /** Take back a match (the payment or credit goes back on account). */
    public function unallocate(User $by, ArAllocation $al): void
    {
        $this->need($by);
        DB::transaction(function () use ($by, $al) {
            $al = ArAllocation::lockForUpdate()->findOrFail($al->id);
            $inv = ArInvoice::lockForUpdate()->findOrFail($al->ar_invoice_id);
            $inv->update(['settled_cents' => max(0, (int) $inv->settled_cents - (int) $al->amount_cents)]);
            Audit::record('ar_invoice.unallocate', 'ar_invoice', $inv->id, ['ledger' => $al->ledger_id, 'amount_cents' => $al->amount_cents], null);
            $al->delete();
        });
    }

    /** Match what is on account (deposits, unmatched payments and credits) to the account's oldest open invoices. @return int cents matched */
    public function applyOnAccount(User $by, CorporateAccount|ArInvoice $of): int
    {
        $a = $of instanceof ArInvoice ? CorporateAccount::findOrFail($of->corporate_account_id) : $of;
        $done = 0;
        foreach ($this->onAccount($a) as $e) {
            foreach (ArInvoice::where('corporate_account_id', $a->id)->where('status', 'issued')->whereColumn('settled_cents', '<', 'total_cents')->orderBy('due_date')->orderBy('id')->get() as $inv) {
                $left = $this->unallocated($e);
                if ($left <= 0) {
                    break;
                }
                $done += $this->allocate($by, $e, $inv, $left);
            }
        }

        return $done;
    }

    /**
     * Record money received from the customer. Matched to the invoices chosen (invoice id => amount), or to the oldest open ones when none are chosen.
     * What is not matched stays on account as a deposit or prepayment and is matched when an invoice is issued.
     *
     * @param  array<int, mixed>|null  $allocations
     * @return array{entry: CustomerLedger, matched: int, on_account: int}
     */
    public function receive(User $by, CorporateAccount $a, mixed $amount, int $financialAccountId, string $reference, ?array $allocations = null): array
    {
        $this->need($by);
        $total = $this->cents($amount, 'amount');
        $entry = $this->accounts->payment($by, $a, $amount, $financialAccountId, $reference);
        $matched = 0;
        if ($allocations !== null && array_filter($allocations, fn ($v) => trim((string) $v) !== '')) {
            foreach ($allocations as $invId => $v) {
                if (trim((string) $v) === '') {
                    continue;
                }
                $inv = ArInvoice::findOrFail((int) $invId);
                $matched += $this->allocate($by, $entry, $inv, min($this->cents($v, 'allocation'), $total - $matched));
            }
        } elseif ($allocations === null) {
            foreach (ArInvoice::where('corporate_account_id', $a->id)->where('status', 'issued')->whereColumn('settled_cents', '<', 'total_cents')->orderBy('due_date')->orderBy('id')->get() as $inv) {
                if ($matched >= $total) {
                    break;
                }
                $matched += $this->allocate($by, $entry, $inv, $total - $matched);
            }
        }

        return ['entry' => $entry, 'matched' => $matched, 'on_account' => $total - $matched];
    }

    // ------------------------------------------------------------ recurring invoices

    public function saveRecurring(User $by, CorporateAccount $a, array $in): ArRecurring
    {
        $this->need($by);
        $title = trim((string) ($in['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            $this->fail('title', 'Name the recurring invoice.');
        }
        $freq = (string) ($in['frequency'] ?? 'monthly');
        if (! in_array($freq, ['monthly', 'quarterly', 'yearly'], true)) {
            $this->fail('frequency', 'Choose how often.');
        }
        $p = $this->price((array) ($in['lines'] ?? []));
        $end = ($in['end_date'] ?? '') === '' ? null : AccountingService::parseDate($in['end_date'], 'end_date');
        $next = AccountingService::parseDate($in['next_date'] ?? null, 'next_date');
        if ($end && $end < $next) {
            $this->fail('end_date', 'The end date is before the first invoice.');
        }
        $r = ArRecurring::create(['corporate_account_id' => $a->id, 'title' => $title, 'frequency' => $freq, 'next_date' => $next, 'end_date' => $end, 'created_by' => $by->id,
            'lines' => array_map(fn ($x) => ['description' => $x['description'], 'qty' => $x['qty'], 'unit' => number_format($x['unit_cents'] / 100, 2, '.', ''), 'tax_pct' => $x['tax_pct'], 'account' => $x['gl_account_id']], $p['rows'])]);
        Audit::record('ar_recurring.create', 'ar_recurring', $r->id, null, ['title' => $title]);

        return $r;
    }

    public function setRecurring(User $by, ArRecurring $r, string $status): void
    {
        $this->need($by);
        if (! in_array($status, ['active', 'paused', 'ended'], true)) {
            $this->fail('status', 'Choose a status.');
        }
        $r->update(['status' => $status]);
    }

    /** Create (and issue) every invoice that has come due. Safe to run again: one invoice per schedule and date. @return array{made: int, waiting: int} */
    public function runRecurring(User $by, ?string $on = null): array
    {
        $this->need($by);
        $on = $on ?: now()->toDateString();
        $made = $waiting = 0;
        foreach (ArRecurring::where('status', 'active')->whereDate('next_date', '<=', $on)->orderBy('id')->get() as $r) {
            $a = CorporateAccount::find($r->corporate_account_id);
            while ($a && $a->status !== 'closed' && $r->status === 'active' && $r->next_date->toDateString() <= $on) {
                $date = $r->next_date->toDateString();
                if ($r->end_date && $date > $r->end_date->toDateString()) {
                    $r->update(['status' => 'ended']);
                    break;
                }
                if (! ArInvoice::where('recurring_id', $r->id)->whereDate('issue_date', $date)->exists()) {
                    $inv = $this->create($by, $a, ['lines' => $r->lines, 'issue_date' => $date, 'recurring_id' => $r->id, 'notes' => $r->title]);
                    $inv = $this->issue($by, $inv);
                    $inv->status === 'issued' ? $made++ : $waiting++;
                }
                $r->update(['next_date' => Carbon::parse($date)->addMonthsNoOverflow(['monthly' => 1, 'quarterly' => 3, 'yearly' => 12][$r->frequency])->toDateString()]);
                $r->refresh();
            }
        }

        return ['made' => $made, 'waiting' => $waiting];
    }

    // ------------------------------------------------------------ reminders

    /** @return list<int> days overdue at which stages 1, 2, 3... go out */
    public function reminderDays(): array
    {
        $d = array_values(array_filter(array_map('intval', explode(',', (string) (Setting::get('ar_reminder_days') ?: self::REMINDER_DAYS))), fn ($x) => $x > 0));

        return $d ?: [1, 14, 30];
    }

    /** Send each overdue invoice its next reminder when its day has come. Each stage goes once. @return array{sent: int, no_email: int} */
    public function sendReminders(?string $on = null): array
    {
        $on = $on ?: now()->toDateString();
        $days = $this->reminderDays();
        $sent = $noEmail = 0;
        foreach (ArInvoice::where('status', 'issued')->whereColumn('settled_cents', '<', 'total_cents')->whereDate('due_date', '<', $on)->orderBy('id')->get() as $inv) {
            $late = (int) $inv->due_date->diffInDays(Carbon::parse($on), false);
            $a = CorporateAccount::find($inv->corporate_account_id);
            foreach ($days as $i => $d) {
                $stage = $i + 1;
                if ($late < $d || DB::table('ar_reminders')->where('ar_invoice_id', $inv->id)->where('stage', $stage)->exists()) {
                    continue;
                }
                $to = $a?->billing_email;
                $status = 'no_email';
                if ($to && filter_var($to, FILTER_VALIDATE_EMAIL)) {
                    try {
                        $left = number_format($inv->outstanding() / 100, 2);
                        Mail::to($to)->send(new StaffNoticeMail(($stage > 1 ? 'Reminder: ' : '').'Invoice '.$inv->number.' is overdue',
                            "Dear ".$this->customerName($a).",\n\nInvoice {$inv->number} of ".number_format($inv->total_cents / 100, 2)." fell due on {$inv->due_date->format('j M Y')}. $left is still unpaid ($late day(s) overdue).\n\nPlease arrange payment, or contact us if it has already been sent."));
                        $status = 'sent';
                    } catch (\Throwable) {
                        $status = 'failed';
                    }
                }
                DB::table('ar_reminders')->insert(['ar_invoice_id' => $inv->id, 'stage' => $stage, 'status' => $status, 'sent_to' => $to, 'created_at' => now()]);
                $status === 'sent' ? $sent++ : $noEmail++;
                break;                                                  // one reminder per invoice per run
            }
        }

        return ['sent' => $sent, 'no_email' => $noEmail];
    }
}
