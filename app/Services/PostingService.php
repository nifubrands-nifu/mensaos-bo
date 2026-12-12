<?php

namespace App\Services;

use App\Models\AccountEntry;
use App\Models\CostCorrection;
use App\Models\CustomerLedger;
use App\Models\EventInvoice;
use App\Models\EventLedger;
use App\Models\GiftCardLedger;
use App\Models\Expense;
use App\Models\FinancialAccount;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Payslip;
use App\Models\Setting;
use App\Models\Site;
use App\Models\StockLedger;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

/**
 * Turns what already happened in the back office into balanced journals. Nothing here edits a source document: each source row posts at most once
 * (the source key is unique), so running it again, or in two places at once, adds nothing twice.
 *
 *  - stock movements       inventory against goods-received, waste, count differences, production clearing or revaluation (at the cost the ledger carries)
 *  - cost corrections      the extra cost of stock that left before a real cost existed
 *  - approved supplier invoices   goods-received and price differences against accounts payable
 *  - cash/bank entries     the bank leg of every payment, deposit, transfer, expense and salary run, and their reversals
 *  - approved payroll      salaries and employer costs against statutory liabilities and net pay owed
 *  - sales by site and day revenue, discounts and VAT against what customers paid by tender; later changes post as a difference, not an edit
 *
 * A source dated in a closed month posts into today's month with a note, so closed months never change.
 */
class PostingService
{
    public const BATCH = 1500;

    /** @var array<string, int> */
    private array $ids = [];

    public function __construct(private readonly AccountingService $gl) {}

    private function acct(string $key): int
    {
        return $this->ids[$key] ??= ChartService::byKey($key)->id;
    }

    private static function localDate(mixed $ts, ?int $siteId): string
    {
        $tz = ($siteId ? Site::whereKey($siteId)->value('timezone') : null) ?: config('app.timezone');

        return Carbon::parse($ts)->setTimezone($tz)->toDateString();
    }

    /** @param array<string, mixed> $r the running counts */
    private function put(array &$r, string $date, string $desc, array $lines, array $meta): ?JournalEntry
    {
        if (AccountingService::isClosed($date)) {
            $today = now()->toDateString();
            if (AccountingService::isClosed($today)) {
                $r['blocked']++;

                return null;
            }
            $desc .= " (dated $date, which is closed)";
            $date = $today;
            $r['deferred']++;
        }
        $e = $this->gl->post($date, $desc, $lines, $meta);
        if ($e && $e->wasRecentlyCreated) {
            $r['posted']++;
        }

        return $e;
    }

    /** @return array{posted: int, deferred: int, blocked: int, unvalued: int, remaining: int, errors: list<string>} */
    public function sync(User $by, ?string $upTo = null, ?string $salesFrom = null): array
    {
        if (! $by->allows('accounting.post')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if ($by->siteIds() !== null) {
            throw new ApiError('Posting to the ledger covers every site, so it needs access to all sites.', 'FORBIDDEN', 403);
        }
        $this->ids = [];
        $upTo = $upTo ? AccountingService::parseDate($upTo, 'to') : now()->toDateString();
        $from = $salesFrom ? AccountingService::parseDate($salesFrom, 'from') : Carbon::parse($upTo)->subDays(62)->toDateString();
        $r = ['posted' => 0, 'deferred' => 0, 'blocked' => 0, 'unvalued' => 0, 'remaining' => 0, 'errors' => []];
        foreach (['stock', 'corrections', 'invoices', 'bank', 'payroll', 'giftCards', 'corporate', 'events'] as $step) {
            try {
                $this->$step($r);
            } catch (ApiError $e) {
                $r['errors'][] = "$step: ".$e->getMessage();
            }
        }
        try {
            $this->sales($r, $from, $upTo);
        } catch (ApiError $e) {
            $r['errors'][] = 'sales: '.$e->getMessage();
        }
        Audit::record('ledger.sync', 'journal_entry', null, null, ['posted' => $r['posted'], 'deferred' => $r['deferred'], 'unvalued' => $r['unvalued'], 'remaining' => $r['remaining'], 'sales_from' => $from, 'to' => $upTo]);

        return $r;
    }

    private function cursor(string $key): int
    {
        return (int) Setting::get($key);
    }

    private function advance(string $key, int $id): void
    {
        if ($id > $this->cursor($key)) {
            Setting::put($key, $id);
        }
    }

    // ------------------------------------------------------------ stock

    public const STOCK_COUNTER = ['receipt' => 'grni', 'return_out' => 'grni', 'return_void' => 'grni', 'waste' => 'waste', 'adjustment' => 'stock_variance', 'count' => 'stock_variance', 'sale' => 'cogs', 'revaluation' => 'revaluation'];

    private function stock(array &$r): void
    {
        $cur = $this->cursor('gl_stock_cursor');
        $rows = StockLedger::where('id', '>', $cur)->orderBy('id')->limit(self::BATCH)->get();
        foreach ($rows as $row) {
            $v = $row->type === 'revaluation' ? (int) $row->value_delta_cents : ($row->unit_cost_cents === null ? null : (int) round((float) $row->qty * (int) $row->unit_cost_cents));
            if ($v === null && (float) $row->qty != 0.0) {
                $r['unvalued']++;
            }
            if ($v) {
                $counter = $row->counter_account_id ? (int) $row->counter_account_id : $this->acct(self::STOCK_COUNTER[$row->type] ?? 'production_clearing');
                $inv = $this->acct('inventory');
                $a = abs($v);
                $this->put($r, self::localDate($row->created_at, $row->site_id), 'Stock '.$row->type.' #'.$row->id, [
                    ['account' => $inv, 'debit' => $v > 0 ? $a : 0, 'credit' => $v < 0 ? $a : 0, 'site' => $row->site_id],
                    ['account' => $counter, 'debit' => $v < 0 ? $a : 0, 'credit' => $v > 0 ? $a : 0, 'site' => $row->site_id],
                ], ['site_id' => $row->site_id, 'source_type' => 'stock_ledger', 'source_id' => $row->id, 'source_event' => 'move']);
            }
            $this->advance('gl_stock_cursor', $row->id);
        }
        $r['remaining'] += max(0, StockLedger::where('id', '>', $this->cursor('gl_stock_cursor'))->count());
    }

    private function corrections(array &$r): void
    {
        $rows = CostCorrection::where('id', '>', $this->cursor('gl_corr_cursor'))->orderBy('id')->limit(self::BATCH)->get();
        foreach ($rows as $c) {
            $orig = StockLedger::find($c->ledger_id);
            $counter = $this->acct(self::STOCK_COUNTER[$orig?->type] ?? 'production_clearing');
            $a = abs((int) $c->delta_cents);
            $pos = (int) $c->delta_cents > 0;                          // extra cost found: expense up, inventory down
            $this->put($r, self::localDate($c->created_at, $c->site_id), 'Cost correction #'.$c->id, [
                ['account' => $counter, 'debit' => $pos ? $a : 0, 'credit' => $pos ? 0 : $a, 'site' => $c->site_id],
                ['account' => $this->acct('inventory'), 'debit' => $pos ? 0 : $a, 'credit' => $pos ? $a : 0, 'site' => $c->site_id],
            ], ['site_id' => $c->site_id, 'source_type' => 'cost_correction', 'source_id' => $c->id, 'source_event' => 'post']);
            $this->advance('gl_corr_cursor', $c->id);
        }
    }

    // ------------------------------------------------------------ supplier invoices

    private function invoices(array &$r): void
    {
        $done = fn ($q) => $q->select(DB::raw(1))->from('journal_entries')->whereColumn('journal_entries.source_id', 'supplier_invoices.id')->where('source_type', 'supplier_invoice')->where('source_event', 'approved');
        foreach (SupplierInvoice::where('status', 'approved')->whereNotExists($done)->orderBy('id')->limit(self::BATCH)->get() as $inv) {
            $received = 0;
            $price = 0;
            foreach (DB::table('supplier_invoice_lines')->join('purchase_order_lines', 'purchase_order_lines.id', '=', 'supplier_invoice_lines.purchase_order_line_id')->where('supplier_invoice_id', $inv->id)
                ->get(['supplier_invoice_lines.qty as q', 'supplier_invoice_lines.unit_cost_cents as invc', 'purchase_order_lines.unit_cost_cents as poc']) as $l) {
                $received += (int) round((float) $l->q * (int) $l->poc);
                $price += (int) round((float) $l->q * ((int) $l->invc - (int) $l->poc));
            }
            $stated = (int) $inv->stated_total_cents;
            if ((int) $inv->taxable_cents === 0 && $stated > 0) {
                app(TaxService::class)->stampInvoice($inv);
            }
            $vat = min(max(0, (int) $inv->tax_cents), $stated);        // the VAT inside the stated total is recoverable: it goes to its own account, not into cost
            // Adjustments with the expense treatment (a rebate, a delivery allowance) go to their own account; those spread over stock stay in
            // the price differences, where the matching stock revaluation offsets them.
            $adjLines = [];
            $adjExpense = 0;
            foreach (\App\Models\PurchaseAdjustment::with('item')->where('supplier_invoice_id', $inv->id)->where('approval_status', 'approved')->get() as $a) {
                if ($a->item->treatment === 'expense' && $a->item->account_key) {
                    $adjExpense += (int) $a->amount_cents;
                    $adjLines[] = ['account' => $this->acct($a->item->account_key), 'debit' => max(0, (int) $a->amount_cents), 'credit' => max(0, -(int) $a->amount_cents), 'site' => $inv->site_id, 'memo' => $a->item->name];
                }
            }
            $variance = $stated - $vat - $received - $adjExpense;     // price differences plus anything on the paper invoice that is not on the lines
            $this->put($r, self::localDate($inv->approved_at ?? $inv->updated_at, $inv->site_id), 'Supplier invoice '.$inv->invoice_no, array_merge([
                ['account' => $this->acct('grni'), 'debit' => $received, 'credit' => 0, 'site' => $inv->site_id],
                ['account' => $this->acct('vat_in'), 'debit' => $vat, 'credit' => 0, 'site' => $inv->site_id, 'memo' => 'VAT on supplier invoice'],
                ['account' => $this->acct('price_variance'), 'debit' => max(0, $variance), 'credit' => max(0, -$variance), 'site' => $inv->site_id, 'memo' => $price !== $variance ? 'includes amounts not on the lines' : null],
                ['account' => $this->acct('ap'), 'debit' => 0, 'credit' => $stated, 'site' => $inv->site_id],
            ], $adjLines), ['site_id' => $inv->site_id, 'source_type' => 'supplier_invoice', 'source_id' => $inv->id, 'source_event' => 'approved']);
        }
    }

    /**
     * Invoices posted before input VAT had its own account carried the VAT in the price-difference line. For each one, move the VAT across with a
     * separate entry (Dr input VAT, Cr price differences). Safe to run again: each invoice is done once, and one already posted with VAT is skipped.
     *
     * @return int invoices corrected
     */
    public function reclassInputVat(): int
    {
        $vatIn = $this->acct('vat_in');
        $n = 0;
        foreach (SupplierInvoice::where('status', 'approved')->where('tax_cents', '>', 0)->orderBy('id')->get() as $inv) {
            $orig = JournalEntry::where('source_type', 'supplier_invoice')->where('source_id', $inv->id)->where('source_event', 'approved')->first();
            if (! $orig || JournalEntry::where('source_type', 'supplier_invoice')->where('source_id', $inv->id)->where('source_event', 'vat_reclass')->exists()
                || DB::table('journal_lines')->where('journal_entry_id', $orig->id)->where('gl_account_id', $vatIn)->exists()) {
                continue;
            }
            $date = AccountingService::isClosed($orig->entry_date->toDateString()) ? now()->toDateString() : $orig->entry_date->toDateString();
            $vat = (int) $inv->tax_cents;
            app(AccountingService::class)->post($date, 'Input VAT on supplier invoice '.$inv->invoice_no.' (moved out of price differences)', [
                ['account' => $vatIn, 'debit' => $vat, 'credit' => 0, 'site' => $inv->site_id],
                ['account' => $this->acct('price_variance'), 'debit' => 0, 'credit' => $vat, 'site' => $inv->site_id],
            ], ['site_id' => $inv->site_id, 'source_type' => 'supplier_invoice', 'source_id' => $inv->id, 'source_event' => 'vat_reclass']);
            $n++;
        }

        return $n;
    }

    // ------------------------------------------------------------ cash and bank

    private function bank(array &$r): void
    {
        $rows = AccountEntry::where('id', '>', $this->cursor('gl_acct_cursor'))->orderBy('id')->limit(self::BATCH)->get();
        foreach ($rows as $e) {
            $fa = FinancialAccount::find($e->financial_account_id);
            $bank = ChartService::forFinancial($fa)->id;
            $amt = (int) $e->amount_cents;
            $a = abs($amt);
            $date = self::localDate($e->created_at, $fa->site_id);
            $meta = ['site_id' => $fa->site_id, 'source_type' => 'account_entry', 'source_id' => $e->id, 'source_event' => 'post'];
            if ($e->type === 'reversal' && $e->reverses_id) {
                $orig = JournalEntry::where('source_type', 'account_entry')->where('source_id', $e->reverses_id)->where('source_event', 'post')->first();
                if ($orig) {
                    $lines = $orig->lines->map(fn ($l) => ['account' => $l->gl_account_id, 'debit' => $l->credit_cents, 'credit' => $l->debit_cents, 'site' => $l->site_id, 'memo' => $l->memo])->all();
                    $this->put($r, $date, 'Reversal of '.$orig->number.': '.$orig->description, $lines, $meta + ['reverses_id' => $orig->id]);
                }
                $this->advance('gl_acct_cursor', $e->id);

                continue;
            }
            if ($a > 0) {
                $lines = $this->bankLines($e, $fa, $bank, $amt, $a);
                $this->put($r, $date, ucfirst(str_replace('_', ' ', $e->type)).' on '.$fa->name.($e->reference ? ' ('.$e->reference.')' : ''), $lines, $meta);
            }
            $this->advance('gl_acct_cursor', $e->id);
        }
    }

    /** @return list<array<string, mixed>> */
    private function bankLines(AccountEntry $e, FinancialAccount $fa, int $bank, int $amt, int $a): array
    {
        $site = $fa->site_id;
        $in = $amt > 0;
        $mk = fn (int $acct, bool $debit, int $x, ?int $s = null) => ['account' => $acct, 'debit' => $debit ? $x : 0, 'credit' => $debit ? 0 : $x, 'site' => $s ?? $site];
        if ($e->type === 'expense' && ! $in) {
            $x = Expense::find($e->ref_id);
            $tax = min((int) ($x?->tax_cents ?? 0), $a);

            return [$mk(ChartService::forCategory($x?->expense_category_id)->id, true, $a - $tax, $x?->site_id ?? $site), $mk($this->acct('vat_in'), true, $tax, $x?->site_id ?? $site), $mk($bank, false, $a)];
        }
        if (in_array($e->type, ['voucher', 'bill_payment'], true) && ! $in) {
            $x = $e->type === 'voucher' ? \App\Models\PettyVoucher::find($e->ref_id) : \App\Models\RecurringBill::with('payment')->find($e->ref_id);
            $cat = $e->type === 'voucher' ? $x?->expense_category_id : $x?->payment?->expense_category_id;
            $tax = min((int) ($e->type === 'voucher' ? ($x?->tax_cents ?? 0) : 0), $a);
            $xs = $e->type === 'voucher' ? ($x?->site_id ?? $site) : ($x?->payment?->site_id ?? $site);

            return [$mk(ChartService::forCategory($cat)->id, true, $a - $tax, $xs), $mk($this->acct('vat_in'), true, $tax, $xs), $mk($bank, false, $a)];
        }
        if ($e->type === 'safe_payment' && ! $in) {   // paid out of a safe for a category of expense
            return [$mk(ChartService::forCategory($e->ref_id ? (int) $e->ref_id : null)->id, true, $a), $mk($bank, false, $a)];
        }
        $counter = match ($e->type) {
            'opening' => $this->acct('opening'),
            'shift_deposit' => $this->acct('cash_clearing'),   // a shift's cash put in a safe or banked clears the cash-in-transit the shift posted
            'supplier_payment' => $this->acct('ap'),
            'payroll' => $this->acct('net_pay'),
            'transfer_in', 'transfer_out' => $this->acct('transfers_clearing'),
            'customer_payment' => $this->acct('customer_receivable'),
            'event_payment' => $this->acct('event_deposits'),
            'ticket_sale' => $this->acct('event_revenue'),             // entrance tickets are income when sold (VAT is not split out)
            default => $this->acct('suspense'),                        // deposits, withdrawals and anything unknown: classified later by a journal
        };

        return [$mk($bank, $in, $a), $mk($counter, ! $in, $a)];
    }

    // ------------------------------------------------------------ payroll

    private function payroll(array &$r): void
    {
        foreach (PayrollRun::whereIn('status', ['approved', 'paid', 'voided'])->whereNotNull('approved_at')->orderBy('id')->get() as $run) {
            $accr = JournalEntry::where('source_type', 'payroll_run')->where('source_id', $run->id)->where('source_event', 'accrued')->first();
            if (! $accr) {
                $s = Payslip::where('payroll_run_id', $run->id)->selectRaw('coalesce(sum(net_cents),0) net, coalesce(sum(paye_cents),0) paye, coalesce(sum(nssf_employee_cents),0) nssf_e, coalesce(sum(nssf_employer_cents),0) nssf_r,
                    coalesce(sum(shif_cents),0) shif, coalesce(sum(housing_employee_cents),0) hou_e, coalesce(sum(housing_employer_cents),0) hou_r, coalesce(sum(other_deductions_cents),0) other')->first();
                $salaries = (int) ($s->net + $s->paye + $s->nssf_e + $s->shif + $s->hou_e + $s->other);   // what the staff earned, derived so the entry always balances
                $employer = (int) ($s->nssf_r + $s->hou_r);
                $accr = $this->put($r, $run->period_end->toDateString(), 'Payroll '.$run->number, [
                    ['account' => $this->acct('salaries'), 'debit' => $salaries, 'credit' => 0],
                    ['account' => $this->acct('employer_costs'), 'debit' => $employer, 'credit' => 0],
                    ['account' => $this->acct('paye'), 'debit' => 0, 'credit' => (int) $s->paye],
                    ['account' => $this->acct('nssf'), 'debit' => 0, 'credit' => (int) ($s->nssf_e + $s->nssf_r)],
                    ['account' => $this->acct('shif'), 'debit' => 0, 'credit' => (int) $s->shif],
                    ['account' => $this->acct('housing'), 'debit' => 0, 'credit' => (int) ($s->hou_e + $s->hou_r)],
                    ['account' => $this->acct('other_ded'), 'debit' => 0, 'credit' => (int) $s->other],
                    ['account' => $this->acct('net_pay'), 'debit' => 0, 'credit' => (int) $s->net],
                ], ['source_type' => 'payroll_run', 'source_id' => $run->id, 'source_event' => 'accrued']);
            }
            if ($run->status === 'voided' && $accr && ! JournalEntry::where('source_type', 'payroll_run')->where('source_id', $run->id)->where('source_event', 'void')->exists()) {
                $lines = $accr->lines->map(fn ($l) => ['account' => $l->gl_account_id, 'debit' => $l->credit_cents, 'credit' => $l->debit_cents, 'site' => $l->site_id])->all();
                $this->put($r, now()->toDateString(), 'Void of payroll '.$run->number, $lines, ['source_type' => 'payroll_run', 'source_id' => $run->id, 'source_event' => 'void', 'reverses_id' => $accr->id]);
            }
        }
    }

    // ------------------------------------------------------------ gift cards and customer accounts

    /** Money held on gift cards is owed to the holders: loads raise the liability, redemptions lower it (the till's gift-card tender is cleared against it). */
    private function giftCards(array &$r): void
    {
        foreach (GiftCardLedger::where('id', '>', $this->cursor('gl_gift_cursor'))->orderBy('id')->limit(self::BATCH)->get() as $g) {
            $s = (int) $g->amount_cents;
            if ($s !== 0) {
                $counter = $this->acct(in_array($g->type, ['adjust', 'expire'], true) ? 'breakage' : 'other_clearing');
                $liab = $this->acct('gift_card_liability');
                $a = abs($s);
                $this->put($r, self::localDate($g->created_at, $g->site_id), 'Gift card '.$g->type.' #'.$g->id, [
                    ['account' => $s > 0 ? $counter : $liab, 'debit' => $a, 'credit' => 0, 'site' => $g->site_id],
                    ['account' => $s > 0 ? $liab : $counter, 'debit' => 0, 'credit' => $a, 'site' => $g->site_id],
                ], ['site_id' => $g->site_id, 'source_type' => 'gift_card_ledger', 'source_id' => $g->id, 'source_event' => 'post']);
            }
            $this->advance('gl_gift_cursor', $g->id);
        }
    }

    /** Charges to corporate accounts: owed to us, taken off the till's account tender. Payments reach the books through the bank entry they create. */
    private function corporate(array &$r): void
    {
        foreach (CustomerLedger::where('id', '>', $this->cursor('gl_corp_cursor'))->orderBy('id')->limit(self::BATCH)->get() as $e) {
            if (in_array($e->ref_type, ['event', 'ar_invoice', 'ar_credit', 'ar_void'], true)) {
                $this->advance('gl_corp_cursor', $e->id);             // an event or customer invoice (or its credit note or void) posts itself, with its revenue and VAT
                continue;
            }
            $s = (int) $e->amount_cents;
            $date = self::localDate($e->created_at, $e->site_id);
            $meta = ['site_id' => $e->site_id, 'source_type' => 'customer_ledger', 'source_id' => $e->id, 'source_event' => 'post'];
            $rec = $this->acct('customer_receivable');
            $a = abs($s);
            if ($e->type === 'payment') {
                // the bank entry made with it posts Dr bank, Cr receivable
            } elseif ($e->type === 'reversal') {
                $orig = CustomerLedger::find($e->reverses_id);
                $je = $orig && $orig->type !== 'payment' ? JournalEntry::where('source_type', 'customer_ledger')->where('source_id', $orig->id)->where('source_event', 'post')->first() : null;
                if ($je) {
                    $lines = $je->lines->map(fn ($l) => ['account' => $l->gl_account_id, 'debit' => $l->credit_cents, 'credit' => $l->debit_cents, 'site' => $l->site_id])->all();
                    $this->put($r, $date, 'Reversal of '.$je->number.': '.$je->description, $lines, $meta + ['reverses_id' => $je->id]);
                }
            } elseif ($a > 0) {
                $other = match ($e->type) {
                    'credit' => $this->acct('discounts'),
                    'adjustment' => $this->acct('suspense'),
                    default => $this->acct('other_clearing'),          // charge and refund
                };
                $this->put($r, $date, 'Customer account '.$e->type.' #'.$e->id.($e->reference ? ' ('.$e->reference.')' : ''), [
                    ['account' => $s > 0 ? $rec : $other, 'debit' => $a, 'credit' => 0, 'site' => $e->site_id],
                    ['account' => $s > 0 ? $other : $rec, 'debit' => 0, 'credit' => $a, 'site' => $e->site_id],
                ], $meta);
            }
            $this->advance('gl_corp_cursor', $e->id);
        }
    }

    // ------------------------------------------------------------ events

    /** Forfeited deposits become income; each event invoice moves the held deposits and the account charge into revenue and VAT. Money in and out goes through the bank step. */
    private function events(array &$r): void
    {
        foreach (EventLedger::where('id', '>', $this->cursor('gl_event_cursor'))->orderBy('id')->limit(self::BATCH)->get() as $g) {
            if ($g->type === 'forfeit' && (int) $g->amount_cents !== 0) {
                $a = abs((int) $g->amount_cents);
                $this->put($r, self::localDate($g->created_at, $g->site_id), 'Event deposit kept #'.$g->id, [
                    ['account' => $this->acct('event_deposits'), 'debit' => $a, 'credit' => 0, 'site' => $g->site_id],
                    ['account' => $this->acct('breakage'), 'debit' => 0, 'credit' => $a, 'site' => $g->site_id],
                ], ['site_id' => $g->site_id, 'source_type' => 'event_ledger', 'source_id' => $g->id, 'source_event' => 'forfeit']);
            }
            $this->advance('gl_event_cursor', $g->id);
        }
        $done = DB::table('journal_entries')->where('source_type', 'event_invoice')->where('source_event', 'issued')->pluck('source_id');
        foreach (EventInvoice::whereNotIn('id', $done)->orderBy('id')->limit(self::BATCH)->get() as $i) {
            $lines = [['account' => $this->acct('event_revenue'), 'debit' => 0, 'credit' => (int) $i->subtotal_cents, 'site' => $i->site_id]];
            if ($i->tax_cents > 0) {
                $lines[] = ['account' => $this->acct('vat_out'), 'debit' => 0, 'credit' => (int) $i->tax_cents, 'site' => $i->site_id];
            }
            if ($i->deposits_applied_cents > 0) {
                $lines[] = ['account' => $this->acct('event_deposits'), 'debit' => (int) $i->deposits_applied_cents, 'credit' => 0, 'site' => $i->site_id];
            }
            if ($i->charged_to_account_cents > 0) {
                $lines[] = ['account' => $this->acct('customer_receivable'), 'debit' => (int) $i->charged_to_account_cents, 'credit' => 0, 'site' => $i->site_id];
            }
            $this->put($r, $i->invoice_date->toDateString(), 'Event invoice '.$i->number, $lines, ['site_id' => $i->site_id, 'source_type' => 'event_invoice', 'source_id' => $i->id, 'source_event' => 'issued']);
        }
    }

    // ------------------------------------------------------------ sales

    private static function tender(?string $method, ?string $label): string
    {
        $m = strtolower(trim(($method ?? '').' '.($label ?? '')));

        return match (true) {
            str_contains($m, 'cash') => 'cash_clearing',
            (bool) preg_match('/mpesa|m-pesa|mobile|wallet|airtel|momo/', $m) => 'mobile_clearing',
            (bool) preg_match('/card|visa|master|amex|pos/', $m) => 'card_clearing',
            default => 'other_clearing',
        };
    }

    private function sales(array &$r, string $from, string $to): void
    {
        // what each closed day should look like in the ledger: per site and date, a debit-minus-credit total per account key
        $target = [];
        $sales = DB::table('sales')->where('status', 'closed')->whereNotNull('business_date')->whereBetween('business_date', [$from, $to])
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('shifts')->whereColumn('shifts.site_id', 'sales.site_id')->whereColumn('shifts.pos_shift_id', 'sales.pos_shift_id'))   // a till shift's sales are posted when the shift is accepted
            ->get(['id', 'site_id', 'pos_order_id', 'business_date', 'total_cents', 'tax_cents', 'discount_cents', 'refunded_cents']);
        $orderDay = [];
        foreach ($sales as $s) {
            $f = $s->total_cents > 0 ? max(0, ($s->total_cents - $s->refunded_cents) / $s->total_cents) : 1;
            $net = (int) $s->total_cents - (int) $s->refunded_cents;
            $tax = (int) round($s->tax_cents * $f);
            $disc = (int) round($s->discount_cents * $f);
            $k = $s->site_id.'|'.substr((string) $s->business_date, 0, 10);
            $orderDay[$s->site_id.'|'.$s->pos_order_id] = $k;
            $t = &$target[$k];
            $t['sales'] = ($t['sales'] ?? 0) - ($net - $tax + $disc);
            $t['discounts'] = ($t['discounts'] ?? 0) + $disc;
            $t['vat_out'] = ($t['vat_out'] ?? 0) - $tax;
            $t['other_clearing'] = ($t['other_clearing'] ?? 0) + $net;          // everything owed to us; payments below move it to the right tender
            unset($t);
        }
        $pays = collect();
        foreach (array_chunk($sales->pluck('pos_order_id')->all(), 500) as $ids) {
            $pays = $pays->concat(DB::table('sale_payments')->whereIn('pos_order_id', $ids)->get(['site_id', 'pos_order_id', 'method', 'tender_label', 'amount_cents', 'refunded_cents']));
        }
        foreach ($pays as $p) {
            $k = $orderDay[$p->site_id.'|'.$p->pos_order_id] ?? null;
            if (! $k) {
                continue;
            }
            $net = (int) $p->amount_cents - (int) $p->refunded_cents;
            $acct = self::tender($p->method, $p->tender_label);
            $target[$k][$acct] = ($target[$k][$acct] ?? 0) + $net;
            $target[$k]['other_clearing'] -= $net;
        }
        // what is already posted for the window
        $posted = [];
        $evCount = [];
        $q = DB::table('journal_lines')->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')->join('gl_accounts', 'gl_accounts.id', '=', 'journal_lines.gl_account_id')
            ->where('journal_entries.source_type', 'sales_day')->where('journal_entries.status', 'posted')->where('journal_entries.source_event', '>=', $from)
            ->get(['journal_entries.source_id as site', 'journal_entries.source_event as ev', 'gl_accounts.system_key as k', 'journal_lines.debit_cents as d', 'journal_lines.credit_cents as c']);
        foreach ($q as $l) {
            $day = substr((string) $l->ev, 0, 10);
            $posted[$l->site.'|'.$day][$l->k] = ($posted[$l->site.'|'.$day][$l->k] ?? 0) + $l->d - $l->c;
        }
        foreach (DB::table('journal_entries')->where('source_type', 'sales_day')->where('source_event', '>=', $from)->get(['source_id', 'source_event']) as $e) {
            $evCount[$e->source_id.'|'.substr((string) $e->source_event, 0, 10)] = ($evCount[$e->source_id.'|'.substr((string) $e->source_event, 0, 10)] ?? 0) + 1;
        }
        ksort($target);
        foreach (array_unique(array_merge(array_keys($target), array_keys($posted))) as $k) {
            [$site, $day] = explode('|', $k);
            $site = (int) $site;
            $delta = [];
            foreach (array_unique(array_merge(array_keys($target[$k] ?? []), array_keys($posted[$k] ?? []))) as $key) {
                $d = ($target[$k][$key] ?? 0) - ($posted[$k][$key] ?? 0);
                if ($d !== 0) {
                    $delta[$key] = $d;
                }
            }
            if (! $delta) {
                continue;
            }
            $lines = [];
            foreach ($delta as $key => $d) {
                $lines[] = ['account' => $this->acct($key), 'debit' => $d > 0 ? $d : 0, 'credit' => $d < 0 ? -$d : 0, 'site' => $site];
            }
            $n = $evCount[$k] ?? 0;
            $this->put($r, $day, ($n ? 'Change to sales of ' : 'Sales of ').$day, $lines, ['site_id' => $site, 'source_type' => 'sales_day', 'source_id' => $site, 'source_event' => $n ? $day.'#'.($n + 1) : $day]);
        }
    }

    /** How much is waiting to be posted (for the screen). @return array<string, int> */
    public function backlog(): array
    {
        return [
            'stock' => StockLedger::where('id', '>', $this->cursor('gl_stock_cursor'))->count(),
            'bank' => AccountEntry::where('id', '>', $this->cursor('gl_acct_cursor'))->count(),
            'gift_cards' => GiftCardLedger::where('id', '>', $this->cursor('gl_gift_cursor'))->count(),
            'event_money' => EventLedger::where('id', '>', $this->cursor('gl_event_cursor'))->count() + EventInvoice::whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entries')->whereColumn('journal_entries.source_id', 'event_invoices.id')->where('source_type', 'event_invoice')->where('source_event', 'issued'))->count(),
            'customer_accounts' => CustomerLedger::where('id', '>', $this->cursor('gl_corp_cursor'))->count(),
            'corrections' => CostCorrection::where('id', '>', $this->cursor('gl_corr_cursor'))->count(),
            'invoices' => SupplierInvoice::where('status', 'approved')->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('journal_entries')->whereColumn('journal_entries.source_id', 'supplier_invoices.id')->where('source_type', 'supplier_invoice')->where('source_event', 'approved'))->count(),
        ];
    }
}
