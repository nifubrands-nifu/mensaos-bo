<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\SalesReceipt;
use App\Models\SalesRecord;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Sales Record: a sale that did not go through the till or a credit account (selling scrap or equipment, a service, a one-off job). It is
 * posted to the books (receivable against income and output VAT), money is received against it in one or more payments, and every payment gets a
 * numbered payment receipt. eTIMS: a "cash" record is reported once, when it is fully paid; money received before that is a deposit and is not
 * reported. A "credit" record is reported when it is posted, and each payment is logged against it.
 */
class SalesRecordService
{
    public const METHODS = ['cash' => 'Cash', 'mpesa' => 'M-Pesa', 'card' => 'Card', 'bank' => 'Bank transfer', 'cheque' => 'Cheque'];

    public function __construct(private readonly AccountingService $gl, private readonly ArService $ar, private readonly EtimsSales $etims) {}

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

    /** @param array<string, mixed> $in site_id, customer_id|customer_name, customer_pin, record_date, mode, due_date, notes, lines[] */
    public function create(User $by, array $in, ?SalesRecord $existing = null): SalesRecord
    {
        $this->need($by);
        $site = Site::find((int) ($in['site_id'] ?? 0)) ?? $this->fail('site_id', 'Choose the site this sale belongs to.');
        if (! $by->canSeeSite($site->id)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $name = trim((string) ($in['customer_name'] ?? ''));
        $cust = ($in['customer_id'] ?? '') !== '' ? Customer::find((int) $in['customer_id']) : null;
        $name = $name !== '' ? $name : (string) ($cust->display_name ?? '');
        if ($name === '' || mb_strlen($name) > 120) {
            $this->fail('customer_name', 'Enter who the sale is to.');
        }
        $pin = strtoupper(trim((string) ($in['customer_pin'] ?? '')));
        if ($pin !== '' && ! preg_match('/^[A-Z][0-9]{9}[A-Z]$/', $pin)) {
            $this->fail('customer_pin', 'A tax PIN looks like A123456789B. Leave it blank for a customer without one.');
        }
        $date = AccountingService::parseDate($in['record_date'] ?? now()->toDateString(), 'record_date');
        $mode = ($in['mode'] ?? 'cash') === 'credit' ? 'credit' : 'cash';
        $due = ($in['due_date'] ?? '') === '' ? null : AccountingService::parseDate($in['due_date'], 'due_date');
        if ($due && $due < $date) {
            $this->fail('due_date', 'The due date is before the sale date.');
        }
        $p = $this->ar->price((array) ($in['lines'] ?? []));
        $lines = array_map(fn ($r) => ['description' => $r['description'], 'qty' => $r['qty'], 'unit_cents' => $r['unit_cents'], 'tax_pct' => $r['tax_pct'], 'gl_account_id' => $r['gl_account_id'], 'net_cents' => $r['net_cents'], 'tax_cents' => $r['tax_cents']], $p['rows']);

        return DB::transaction(function () use ($by, $site, $cust, $name, $pin, $date, $due, $mode, $p, $lines, $in, $existing) {
            $row = ['site_id' => $site->id, 'customer_id' => $cust?->id, 'customer_name' => $name, 'customer_pin' => $pin ?: null, 'record_date' => $date, 'due_date' => $due, 'mode' => $mode, 'lines' => $lines,
                'subtotal_cents' => $p['subtotal'], 'tax_cents' => $p['tax'], 'total_cents' => $p['total'], 'notes' => ($in['notes'] ?? '') !== '' ? mb_substr(trim((string) $in['notes']), 0, 500) : null];
            if ($existing) {
                $r = SalesRecord::lockForUpdate()->findOrFail($existing->id);
                if ($r->status !== 'draft') {
                    throw new ApiError('Only a draft can be changed.', 'BAD_STATE', 409);
                }
                $r->update($row);
            } else {
                $r = SalesRecord::create($row + ['number' => DocumentNumbers::next('SR', $site->id), 'status' => 'draft', 'created_by' => $by->id]);
            }
            Audit::record($existing ? 'sales_record.edit' : 'sales_record.create', 'sales_record', $r->id, null, ['number' => $r->number, 'total_cents' => $p['total']], null, $site->id);

            return $r;
        });
    }

    /** Post a draft: receivable against income and output VAT. A credit record is reported to eTIMS now. */
    public function post(User $by, SalesRecord $rec): SalesRecord
    {
        $this->need($by);

        return DB::transaction(function () use ($by, $rec) {
            $r = SalesRecord::lockForUpdate()->findOrFail($rec->id);
            if ($r->status !== 'draft') {
                throw new ApiError('Only a draft is posted.', 'BAD_STATE', 409);
            }
            if (! $by->canSeeSite($r->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            $lines = [['account' => ChartService::byKey('customer_receivable')->id, 'debit' => (int) $r->total_cents, 'credit' => 0, 'site' => $r->site_id]];
            $rev = [];
            foreach ($r->lines as $l) {
                $rev[$l['gl_account_id']] = ($rev[$l['gl_account_id']] ?? 0) + (int) $l['net_cents'];
            }
            foreach ($rev as $acc => $c) {
                $lines[] = ['account' => $acc, 'debit' => 0, 'credit' => $c, 'site' => $r->site_id];
            }
            if ($r->tax_cents > 0) {
                $lines[] = ['account' => ChartService::byKey('vat_out')->id, 'debit' => 0, 'credit' => (int) $r->tax_cents, 'site' => $r->site_id];
            }
            $this->gl->post($r->record_date->toDateString(), 'Sale '.$r->number.' to '.$r->customer_name, $lines, ['site_id' => $r->site_id, 'source_type' => 'sales_record', 'source_id' => $r->id, 'source_event' => 'posted']);
            $r->update(['status' => 'posted', 'posted_by' => $by->id, 'posted_at' => now()]);
            if ($r->mode === 'credit') {
                $this->etims->report('sale', 'sales_record', $r->id, '', $r->site_id, (int) $r->total_cents, $by);
            }
            Audit::record('sales_record.post', 'sales_record', $r->id, null, ['number' => $r->number, 'total_cents' => $r->total_cents], null, $r->site_id);

            return $r;
        });
    }

    /**
     * Receive money against a posted sale and issue the payment receipt.
     *
     * @return SalesReceipt the receipt; kind is "deposit" while the sale is not fully paid on a cash record
     */
    public function receive(User $by, SalesRecord $rec, mixed $amount, string $method, int $financialAccountId, ?string $reference, ?string $date = null): SalesReceipt
    {
        $this->need($by);
        if (! isset(self::METHODS[$method])) {
            $this->fail('method', 'Choose how the money was paid.');
        }
        $cents = $this->ar->priceOne($amount, 'amount');
        $reference = trim((string) $reference);
        if ($method !== 'cash' && ($reference === '' || mb_strlen($reference) > 80)) {
            $this->fail('reference', 'Enter the M-Pesa code, card slip, transfer or cheque number.');
        }
        $on = AccountingService::parseDate($date ?: now()->toDateString(), 'received_on');

        return DB::transaction(function () use ($by, $rec, $cents, $method, $financialAccountId, $reference, $on) {
            $r = SalesRecord::lockForUpdate()->findOrFail($rec->id);
            if ($r->status !== 'posted') {
                throw new ApiError('Post the sale before receiving money against it.', 'BAD_STATE', 409);
            }
            if (! $by->canSeeSite($r->site_id)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            if ($cents > $r->balance()) {
                $this->fail('amount', 'The sale has only '.number_format($r->balance() / 100, 2).' left to pay.');
            }
            $fin = app(FinanceService::class);
            $acct = $fin->lockAccountFor($by, $financialAccountId);
            $entry = $fin->postEntry($acct, $cents, 'customer_payment', $by, ['ref_type' => 'sales_record', 'ref_id' => $r->id, 'reference' => $reference ?: null, 'reason' => 'Payment for sale '.$r->number]);
            $paid = (int) $r->paid_cents + $cents;
            $full = $paid >= (int) $r->total_cents;
            $kind = ($r->mode === 'cash' && ! $full) ? 'deposit' : 'payment';
            $rc = SalesReceipt::create(['number' => DocumentNumbers::next('RCP', $r->site_id), 'sales_record_id' => $r->id, 'site_id' => $r->site_id, 'amount_cents' => $cents, 'method' => $method, 'financial_account_id' => $acct->id,
                'account_entry_id' => $entry->id, 'reference' => $reference ?: null, 'received_on' => $on, 'kind' => $kind, 'received_by' => $by->id]);
            $r->update(['paid_cents' => $paid]);
            if ($r->mode === 'credit') {
                $this->etims->report('payment', 'sales_record', $r->id, 'rcp'.$rc->id, $r->site_id, $cents, $by);
            } elseif ($full) {
                $this->etims->report('sale', 'sales_record', $r->id, '', $r->site_id, (int) $r->total_cents, $by);   // a cash sale is reported once it is fully paid
                $this->etims->report('payment', 'sales_record', $r->id, 'rcp'.$rc->id, $r->site_id, $cents, $by);
            }
            Audit::record('sales_record.receive', 'sales_record', $r->id, null, ['receipt' => $rc->number, 'amount_cents' => $cents, 'kind' => $kind], null, $r->site_id);

            return $rc;
        });
    }

    /** Void a sale that has had no money received. Its journal is reversed and any waiting eTIMS event is cancelled (or the sale is refunded at KRA if it was reported). */
    public function void(User $by, SalesRecord $rec, string $reason): SalesRecord
    {
        $this->need($by);
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $rec, $reason) {
            $r = SalesRecord::lockForUpdate()->findOrFail($rec->id);
            if (! in_array($r->status, ['draft', 'posted'], true)) {
                throw new ApiError('That sale is already void.', 'BAD_STATE', 409);
            }
            if ($r->receipts()->exists()) {
                throw new ApiError('Money has been received against this sale, so it cannot be voided.', 'BAD_STATE', 409);
            }
            if ($r->status === 'posted' && ($je = JournalEntry::where('source_type', 'sales_record')->where('source_id', $r->id)->where('source_event', 'posted')->first())) {
                $this->gl->reverse($by, $je, 'Void of '.$r->number.': '.$reason);
            }
            $r->update(['status' => 'void', 'void_reason' => mb_substr(trim($reason), 0, 255)]);
            $this->etims->voided('sales_record', $r->id, $r->site_id, (int) $r->total_cents, $by);
            Audit::record('sales_record.void', 'sales_record', $r->id, null, null, $reason, $r->site_id);

            return $r;
        });
    }
}
