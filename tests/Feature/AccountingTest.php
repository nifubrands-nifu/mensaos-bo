<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\AccountingService;
use App\Services\ChartService;
use App\Services\ExpenseService;
use App\Services\FinanceService;
use App\Services\HrService;
use App\Services\InvoiceService;
use App\Services\LedgerReportService;
use App\Services\PayrollService;
use App\Services\PostingService;
use App\Services\PurchasingService;
use App\Services\StatutoryRateService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14e: double-entry ledger, posting from the business documents, periods, statements. */
class AccountingTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function gl(): AccountingService
    {
        return app(AccountingService::class);
    }

    private function h_id(string $key): int
    {
        return ChartService::byKey($key)->id;
    }

    /** Balance on the account's natural side, from posted entries only. */
    private function bal(string $key): int
    {
        return app(ChartService::class)->balanceCents(ChartService::byKey($key));
    }

    private function pair(int $debit, int $credit, int $cents, ?int $site = null): array
    {
        return [['account' => $debit, 'debit' => $cents, 'credit' => 0, 'site' => $site], ['account' => $credit, 'debit' => 0, 'credit' => $cents, 'site' => $site]];
    }

    private function manualLines(string $dr, string $cr, string $amount = '100.00'): array
    {
        return [['account' => $dr, 'debit' => $amount, 'credit' => ''], ['account' => $cr, 'debit' => '', 'credit' => $amount]];
    }

    private function item(string $code): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => 'kg']);
    }

    // ------------------------------------------------------------ the entry rules

    public function test_an_entry_must_balance_and_nothing_is_kept_when_it_does_not(): void
    {
        $gl = $this->gl();
        $d = now()->toDateString();
        $before = JournalEntry::count();
        $one = [['account' => $this->h_id('cogs'), 'debit' => 500, 'credit' => 0]];
        $this->assertSame('UNBALANCED', $this->code(fn () => $gl->post($d, 'x', $one)));
        $uneven = [['account' => $this->h_id('cogs'), 'debit' => 500, 'credit' => 0], ['account' => $this->h_id('ap'), 'debit' => 0, 'credit' => 499]];
        $this->assertSame('UNBALANCED', $this->code(fn () => $gl->post($d, 'x', $uneven)));
        $both = [['account' => $this->h_id('cogs'), 'debit' => 5, 'credit' => 5], ['account' => $this->h_id('ap'), 'debit' => 0, 'credit' => 0]];
        $this->assertSame('UNBALANCED', $this->code(fn () => $gl->post($d, 'x', $both)));
        $this->assertSame('BAD_ACCOUNT', $this->code(fn () => $gl->post($d, 'x', $this->pair($this->h_id('cogs'), 999999, 5))));
        $this->assertSame($before, JournalEntry::count());
        $this->assertNull($gl->post($d, 'nothing', [['account' => $this->h_id('cogs'), 'debit' => 0, 'credit' => 0]]));
    }

    public function test_the_same_source_event_posts_once(): void
    {
        $lines = $this->pair($this->h_id('inventory'), $this->h_id('grni'), 700);
        $meta = ['source_type' => 'stock_ledger', 'source_id' => 5, 'source_event' => 'move'];
        $a = $this->gl()->post(now()->toDateString(), 'first', $lines, $meta);
        $b = $this->gl()->post(now()->toDateString(), 'again', $lines, $meta);
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, JournalEntry::where('source_type', 'stock_ledger')->count());
        $this->assertSame(700, $this->bal('inventory'));
    }

    // ------------------------------------------------------------ manual journals

    public function test_manual_journal_validation_and_roles(): void
    {
        $acc = $this->user('accountant');
        $gl = $this->gl();
        $d = now()->toDateString();
        $ok = $gl->manual($acc, $d, 'Bank charges', 'Statement', $this->manualLines('6100', '1900', '25.50'));
        $this->assertSame('posted', $ok->status);
        $this->assertSame(2550, $this->bal('expenses_general'));
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, 'x', '', $this->manualLines('6100', '1900'))));          // reason
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, '', 'r', $this->manualLines('6100', '1900'))));            // description
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, now()->addDays(5)->toDateString(), 'x', 'r', $this->manualLines('6100', '1900'))));
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, '2026-02-31', 'x', 'r', $this->manualLines('6100', '1900'))));
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, 'x', 'r', [['account' => '6100', 'debit' => '5', 'credit' => '']])));   // one line
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, 'x', 'r', $this->manualLines('9999', '1900'))));            // unknown account
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, 'x', 'r', [['account' => '6100', 'debit' => '5', 'credit' => '5'], ['account' => '1900', 'debit' => '', 'credit' => '']])));
        $this->assertSame('INVALID', $this->code(fn () => $gl->manual($acc, $d, 'x', 'r', $this->manualLines('6100', '1900', '12.345'))));
        $this->assertSame('UNBALANCED', $this->code(fn () => $gl->manual($acc, $d, 'x', 'r', [['account' => '6100', 'debit' => '5'], ['account' => '1900', 'credit' => '4']])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $gl->manual($this->user('manager'), $d, 'x', 'r', $this->manualLines('6100', '1900'))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $gl->manual($this->user('viewer'), $d, 'x', 'r', $this->manualLines('6100', '1900'))));
        $this->assertDatabaseHas('audit_log', ['action' => 'journal.create']);
    }

    public function test_a_user_limited_to_one_site_must_book_to_that_site(): void
    {
        [$mine] = $this->site('AAA');
        [$other] = $this->site('BBB');
        $u = $this->user('accountant', ['all_sites' => false]);
        $u->sites()->attach($mine->id);
        $d = now()->toDateString();
        $lines = fn ($site) => [['account' => '6100', 'debit' => '10', 'credit' => '', 'site' => $site], ['account' => '1900', 'debit' => '', 'credit' => '10', 'site' => $site]];
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->manual($u, $d, 'x', 'r', $lines($other->id))));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->manual($u, $d, 'x', 'r', $lines(null))));
        $e = $this->gl()->manual($u, $d, 'x', 'r', $lines($mine->id));
        $this->assertSame('posted', $e->status);
        $boss = $this->user('owner');
        $b = $this->gl()->manual($boss, $d, 'other site', 'r', $lines($other->id));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->reverse($u, $b, 'no')));        // not theirs
        $this->actingAs($u)->get(route('accounting.show', $b))->assertForbidden();
        $this->get(route('accounting.index'))->assertOk()->assertSee($e->number)->assertDontSee($b->number);
    }

    public function test_second_approver_policy_holds_a_journal_until_someone_else_decides(): void
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('accountant');
        $b = $this->user('accountant');
        $e = $this->gl()->manual($a, now()->toDateString(), 'Accrual', 'Month end', $this->manualLines('6100', '1900', '80'));
        $this->assertSame('pending', $e->status);
        $this->assertSame(0, $this->bal('expenses_general'));                                           // not counted yet
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $this->gl()->decide($a, $e, 'approve')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->decide($this->user('manager'), $e, 'approve')));
        $this->assertSame('INVALID', $this->code(fn () => $this->gl()->decide($b, $e, 'reject')));          // needs a reason
        $this->gl()->decide($b, $e, 'approve');
        $this->assertSame('posted', $e->refresh()->status);
        $this->assertSame($b->id, $e->decided_by);
        $this->assertSame(8000, $this->bal('expenses_general'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->decide($b, $e, 'reject', 'late')));
        $r = $this->gl()->manual($a, now()->toDateString(), 'Wrong', 'oops', $this->manualLines('6100', '1900', '5'));
        $this->gl()->decide($b, $r, 'reject', 'Not needed');
        $this->assertSame('rejected', $r->refresh()->status);
        $this->assertSame(8000, $this->bal('expenses_general'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->reverse($a, $r, 'x')));        // only posted entries reverse
    }

    public function test_reversal_mirrors_once_and_a_reversal_cannot_be_reversed(): void
    {
        $a = $this->user('accountant');
        $e = $this->gl()->manual($a, now()->toDateString(), 'Fee', 'Statement', $this->manualLines('6100', '1900', '40'));
        $this->assertSame('INVALID', $this->code(fn () => $this->gl()->reverse($a, $e, ' ')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->reverse($this->user('manager'), $e, 'x')));
        $r = $this->gl()->reverse($a, $e, 'Wrong account');
        $this->assertSame($e->id, $r->reverses_id);
        $this->assertSame(0, $this->bal('expenses_general'));
        $this->assertSame(0, $this->bal('suspense'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->reverse($a, $e, 'again')));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->reverse($a, $r, 'undo')));
        $this->assertSame(2, JournalEntry::count());
    }

    // ------------------------------------------------------------ periods

    public function test_closed_months_refuse_postings_and_reopen_is_newest_first_with_a_reason(): void
    {
        $a = $this->user('accountant');
        $m1 = now()->startOfMonth()->subMonths(2)->format('Y-m');
        $m2 = now()->startOfMonth()->subMonth()->format('Y-m');
        $day = fn ($m) => $m.'-10';
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->close($a, now()->format('Y-m'))));            // not ended
        $this->assertSame('INVALID', $this->code(fn () => $this->gl()->close($a, '2026-13')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $this->gl()->close($this->user('manager'), $m1)));
        $this->gl()->close($a, $m1);
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->close($a, $m1)));
        $this->assertSame('PERIOD_CLOSED', $this->code(fn () => $this->gl()->manual($a, $day($m1), 'x', 'r', $this->manualLines('6100', '1900'))));
        $this->assertSame('PERIOD_CLOSED', $this->code(fn () => $this->gl()->post($day($m1), 'x', $this->pair($this->h_id('cogs'), $this->h_id('ap'), 5))));
        $this->gl()->manual($a, $day($m2), 'Fine', 'r', $this->manualLines('6100', '1900'));                                // the next month is still open
        $this->gl()->close($a, $m2);
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->reopen($a, $m1, 'x')));                           // newest first
        $this->assertSame('INVALID', $this->code(fn () => $this->gl()->reopen($a, $m2, ' ')));
        $this->gl()->reopen($a, $m2, 'Missed an accrual');
        $this->gl()->reopen($a, $m1, 'Auditor request');
        $this->assertSame('OK', $this->code(fn () => $this->gl()->manual($a, $day($m1), 'Now fine', 'r', $this->manualLines('6100', '1900'))));
        $this->assertDatabaseHas('audit_log', ['action' => 'period.close']);
        $this->assertDatabaseHas('audit_log', ['action' => 'period.reopen']);
    }

    public function test_a_month_with_a_journal_waiting_cannot_close(): void
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('accountant');
        $m = now()->startOfMonth()->subMonth()->format('Y-m');
        $e = $this->gl()->manual($a, $m.'-15', 'Late', 'r', $this->manualLines('6100', '1900'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->gl()->close($a, $m)));
        $b = $this->user('accountant');
        $this->gl()->decide($b, $e, 'approve');
        $this->assertSame('OK', $this->code(fn () => $this->gl()->close($a, $m)));
        $late = $this->gl()->manual($a, now()->toDateString(), 'x', 'r', $this->manualLines('6100', '1900'));              // a journal made earlier cannot be approved into a closed month
        $this->assertSame('pending', $late->status);
        $old = JournalEntry::create(['entry_date' => $m.'-20', 'description' => 'old', 'status' => 'pending', 'prepared_by' => $a->id]);
        $this->assertSame('PERIOD_CLOSED', $this->code(fn () => $this->gl()->decide($b, $old, 'approve')));
    }

    // ------------------------------------------------------------ posting from the business

    public function test_stock_movements_post_at_their_cost_once(): void
    {
        [$s] = $this->site('AAA');
        $flour = $this->item('FLOUR');
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 100]);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => -2, 'type' => 'waste']);
        $o = $this->user('owner');
        $r = app(PostingService::class)->sync($o);
        $this->assertSame(2, $r['posted']);
        $this->assertSame(800, $this->bal('inventory'));
        $this->assertSame(1000, $this->bal('grni'));
        $this->assertSame(200, $this->bal('waste'));
        $this->assertSame(0, app(PostingService::class)->sync($o)['posted']);                       // again: nothing new
        $this->assertSame(2, JournalEntry::where('source_type', 'stock_ledger')->count());
        $chk = app(LedgerReportService::class)->checks($o);
        $this->assertSame(0, $chk['checks'][0]['diff']);                                            // ledger inventory equals the stock valuation
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => 4, 'type' => 'count', 'unit_cost_cents' => 100]);
        app(PostingService::class)->sync($o);
        $this->assertSame(1200, $this->bal('inventory'));
        $this->assertSame(-400, $this->bal('stock_variance'));                                      // a surplus lowers the cost
    }

    public function test_stock_with_no_cost_is_skipped_and_reported_not_invented(): void
    {
        [$s] = $this->site('AAA');
        $x = $this->item('MYSTERY');
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $x->id, 'qty' => -3, 'type' => 'waste']);   // no balance, no cost known
        $r = app(PostingService::class)->sync($this->user('owner'));
        $this->assertSame(1, $r['unvalued']);
        $this->assertSame(0, $r['posted']);
        $this->assertSame(0, $this->bal('inventory'));
    }

    public function test_a_movement_from_a_closed_month_posts_into_this_month_with_a_note(): void
    {
        [$s] = $this->site('AAA');
        $x = $this->item('OLDIE');
        $m = now()->startOfMonth()->subMonth();
        $row = StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $x->id, 'qty' => 5, 'type' => 'receipt', 'unit_cost_cents' => 100]);
        StockLedger::whereKey($row->id)->update(['created_at' => $m->copy()->day(10)->toDateTimeString()]);
        $this->gl()->close($this->user('accountant'), $m->format('Y-m'));
        $r = app(PostingService::class)->sync($this->user('owner'));
        $this->assertSame(1, $r['deferred']);
        $e = JournalEntry::where('source_type', 'stock_ledger')->first();
        $this->assertSame(now()->toDateString(), $e->entry_date->toDateString());
        $this->assertStringContainsString('closed', $e->description);
    }

    public function test_bank_expense_and_opening_postings(): void
    {
        $acc = $this->user('accountant');
        $claimant = $this->user('manager');
        [$site] = $this->site('EXP');
        $svc = app(ExpenseService::class);
        $cat = $svc->saveCategory($acc, null, 'Cleaning', true);
        $fa = app(FinanceService::class)->saveAccount($acc, null, ['name' => 'Petty cash', 'kind' => 'petty', 'currency' => 'KES', 'opening' => '500', 'is_active' => '1']);
        $e = $svc->save($claimant, null, ['site_id' => $site->id, 'expense_category_id' => $cat->id, 'description' => 'Mop', 'expense_date' => now()->toDateString(), 'amount' => '120.50', 'tax' => '16.62', 'receipt_ref' => 'R-1']);
        $svc->act($claimant, $e, 'submit');
        $svc->act($acc, $e->refresh(), 'approve');
        $svc->act($acc, $e->refresh(), 'pay', null, $fa->id, 'PAY-1');
        $o = $this->user('owner');
        $this->assertSame(2, app(PostingService::class)->sync($o)['posted']);
        $bank = ChartService::forFinancial($fa);
        $this->assertSame(50000 - 12050, app(ChartService::class)->balanceCents($bank));
        $this->assertSame(1662, $this->bal('vat_in'));
        $this->assertSame(10388, app(ChartService::class)->balanceCents(ChartService::forCategory($cat->id)));
        $this->assertSame(50000, $this->bal('opening'));
        // the books agree with the account
        $diff = collect(app(LedgerReportService::class)->checks($o)['checks'])->firstWhere('label', 'Account: Petty cash')['diff'];
        $this->assertSame(0, $diff);
        // voiding the paid claim reverses the posting
        $svc->act($acc, $e->refresh(), 'void', 'Duplicate claim');
        $this->assertSame(1, app(PostingService::class)->sync($o)['posted']);
        $this->assertSame(50000, app(ChartService::class)->balanceCents($bank));
        $this->assertSame(0, $this->bal('vat_in'));
        $this->assertSame(0, app(ChartService::class)->balanceCents(ChartService::forCategory($cat->id)));
    }

    public function test_supplier_invoice_clears_goods_received_and_books_the_price_difference(): void
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('manager');
        $b = $this->user('manager');
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30, 'vat_exempt' => true]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $line = $po->lines()->first();
        $p->receive($b, $po, 'k1', [$line->id => '12'], 'DN-1', null);
        $inv = app(InvoiceService::class)->enter($a, $po->refresh(), 'INV-1', now()->toDateString(), '21.60', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.80']]);
        $o = $this->user('owner');
        app(PostingService::class)->sync($o);
        $this->assertSame(1800, $this->bal('inventory'));
        $this->assertSame(1800, $this->bal('grni'));
        $this->assertSame(0, JournalEntry::where('source_type', 'supplier_invoice')->count());      // not approved yet: nothing owed
        app(InvoiceService::class)->act($b, $inv, 'approve', 'Price agreed by phone');
        $this->assertSame(1, app(PostingService::class)->sync($o)['posted']);
        $this->assertSame(0, $this->bal('grni'));
        $this->assertSame(360, $this->bal('price_variance'));
        $this->assertSame(2160, $this->bal('ap'));
        $this->assertSame(0, app(PostingService::class)->sync($o)['posted']);
    }

    public function test_sales_post_by_day_and_later_changes_post_as_a_difference(): void
    {
        [$s] = $this->site('AAA');
        $day = now()->toDateString();
        $sale = Sale::create(['site_id' => $s->id, 'pos_order_id' => 1, 'status' => 'closed', 'business_date' => $day, 'closed_at' => now(), 'currency' => 'KES', 'subtotal_cents' => 10000, 'tax_cents' => 1600, 'total_cents' => 11600, 'paid_cents' => 11600]);
        SalePayment::create(['site_id' => $s->id, 'pos_payment_id' => 1, 'pos_order_id' => 1, 'method' => 'cash', 'amount_cents' => 11600]);
        $mpesa = Sale::create(['site_id' => $s->id, 'pos_order_id' => 2, 'status' => 'closed', 'business_date' => $day, 'closed_at' => now(), 'currency' => 'KES', 'total_cents' => 2320, 'tax_cents' => 320, 'paid_cents' => 2320]);
        SalePayment::create(['site_id' => $s->id, 'pos_payment_id' => 2, 'pos_order_id' => 2, 'method' => 'wallet', 'tender_label' => 'M-Pesa', 'amount_cents' => 2320]);
        Sale::create(['site_id' => $s->id, 'pos_order_id' => 3, 'status' => 'voided', 'business_date' => $day, 'total_cents' => 9999, 'tax_cents' => 0]);
        $o = $this->user('owner');
        $svc = app(PostingService::class);
        $this->assertSame(1, $svc->sync($o)['posted']);
        $this->assertSame(10000 + 2000, $this->bal('sales'));
        $this->assertSame(1920, $this->bal('vat_out'));
        $this->assertSame(11600, $this->bal('cash_clearing'));
        $this->assertSame(2320, $this->bal('mobile_clearing'));
        $this->assertSame(0, $this->bal('other_clearing'));
        $this->assertSame(0, $svc->sync($o)['posted']);
        // an order is refunded in full after the day was posted, and another is paid only in part
        $sale->update(['refunded_cents' => 11600]);
        SalePayment::where('pos_payment_id', 1)->update(['refunded_cents' => 11600]);
        $mpesa->update(['paid_cents' => 1000]);
        SalePayment::where('pos_payment_id', 2)->update(['amount_cents' => 1000]);
        $this->assertSame(1, $svc->sync($o)['posted']);
        $this->assertSame(2000, $this->bal('sales'));
        $this->assertSame(320, $this->bal('vat_out'));
        $this->assertSame(0, $this->bal('cash_clearing'));
        $this->assertSame(1000, $this->bal('mobile_clearing'));
        $this->assertSame(1320, $this->bal('other_clearing'));                                     // sold but not paid
        $this->assertCount(2, JournalEntry::where('source_type', 'sales_day')->get());
        $this->assertSame(0, $svc->sync($o)['posted']);
        $this->assertSame(0, $svc->sync($o)['posted']);
    }

    public function test_an_approved_payroll_accrues_and_paying_it_clears_net_pay(): void
    {
        Setting::put('require_second_approver', true);
        $prep = $this->user('payroll');
        $boss = $this->user('owner');
        [$site] = $this->site('AAA', 'Africa/Nairobi');
        $hr = app(HrService::class);
        $title = $hr->saveTitle($boss, null, ['name' => 'Cook']);
        $emp = $hr->save($boss, null, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'email' => 'amina@example.com', 'job_title_id' => $title->id, 'site_id' => $site->id, 'start_date' => now()->subMonths(4)->startOfMonth()->toDateString()]);
        $hr->act($boss, $emp, 'activate');
        $rates = app(StatutoryRateService::class);
        foreach (['paye' => ['bands' => "1000000,10\n,20", 'personal_relief' => 0, 'insurance_relief_rate_pct' => 0, 'insurance_relief_cap' => 0], 'nssf' => ['employee_rate_pct' => 6, 'employer_rate_pct' => 6], 'shif' => ['rate_pct' => 2.75, 'min_amount' => 0], 'housing_levy' => ['employee_rate_pct' => 1.5, 'employer_rate_pct' => 1.5]] as $kind => $f) {
            $rates->approve($boss, $rates->save($prep, null, $kind, '2020-01-01', $f, 'Test notice'));
        }
        $month = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $pay = app(PayrollService::class);
        $pay->setProfile($prep, $emp->refresh(), ['effective_from' => $month, 'pay_type' => 'monthly', 'base' => '10000', 'currency' => 'KES']);
        $run = $pay->createRun($prep, $month);
        $pay->calculate($prep, $run);
        $o = $this->user('owner');
        $this->assertSame(0, JournalEntry::count());
        app(PostingService::class)->sync($o);
        $this->assertSame(0, JournalEntry::where('source_type', 'payroll_run')->count());           // a draft run is not an expense yet
        $pay->act($boss, $run->refresh(), 'approve');
        $this->assertSame(1, app(PostingService::class)->sync($o)['posted']);
        $s = \App\Models\Payslip::where('payroll_run_id', $run->id)->first();
        $this->assertSame($s->net_cents, $this->bal('net_pay'));
        $this->assertSame($s->paye_cents, $this->bal('paye'));
        $this->assertSame($s->nssf_employee_cents + $s->nssf_employer_cents, $this->bal('nssf'));
        $this->assertSame($s->housing_employee_cents + $s->housing_employer_cents, $this->bal('housing'));
        $this->assertSame($s->nssf_employer_cents + $s->housing_employer_cents, $this->bal('employer_costs'));
        $this->assertGreaterThan(0, $this->bal('salaries'));
        $fa = app(FinanceService::class)->saveAccount($boss, null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '100000', 'is_active' => '1']);
        $pay->act($boss, $run->refresh(), 'pay', null, $fa->id, 'PR-1');
        app(PostingService::class)->sync($o);
        $this->assertSame(0, $this->bal('net_pay'));                                                // what staff were owed has been paid out
        $pay->act($boss, $run->refresh(), 'void', 'Wrong period');
        app(PostingService::class)->sync($o);
        $this->assertSame(0, $this->bal('salaries'));
        $this->assertSame(0, $this->bal('paye'));
        $this->assertSame(0, $this->bal('net_pay'));
        $this->assertSame(0, app(PostingService::class)->sync($o)['posted']);
    }

    public function test_only_users_with_every_site_can_post_to_the_ledger(): void
    {
        [$s] = $this->site('AAA');
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(PostingService::class)->sync($this->user('manager'))));       // no accounting.post
        $scoped = $this->user('accountant', ['all_sites' => false]);
        $scoped->sites()->attach($s->id);
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(PostingService::class)->sync($scoped)));
        $this->assertSame('INVALID', $this->code(fn () => app(PostingService::class)->sync($this->user('owner'), '2026-02-31')));
    }

    // ------------------------------------------------------------ statements

    private function books(): array
    {
        [$s] = $this->site('AAA');
        $acc = $this->user('accountant');
        $o = $this->user('owner');
        $flour = $this->item('FLOUR');
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 100]);
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => -2, 'type' => 'waste']);
        $fa = app(FinanceService::class)->saveAccount($acc, null, ['name' => 'Bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '500', 'is_active' => '1', 'site_id' => $s->id]);
        app(FinanceService::class)->record($acc, $fa->id, 'deposit', '116', 'SLIP-1', null);
        $sale = Sale::create(['site_id' => $s->id, 'pos_order_id' => 1, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'total_cents' => 11600, 'tax_cents' => 1600, 'paid_cents' => 11600]);
        SalePayment::create(['site_id' => $s->id, 'pos_payment_id' => 1, 'pos_order_id' => 1, 'method' => 'cash', 'amount_cents' => 11600]);
        app(PostingService::class)->sync($o);

        return [$s, $acc, $o, $fa];
    }

    public function test_the_statements_agree_with_each_other(): void
    {
        [$s, , $o] = $this->books();
        $rep = app(LedgerReportService::class);
        $today = now()->toDateString();
        $tb = $rep->trialBalance($o, $today);
        $this->assertTrue($tb['balanced']);
        $this->assertSame($tb['debit'], $tb['credit']);
        $pl = $rep->profitLoss($o, now()->startOfMonth()->toDateString(), $today);
        $this->assertSame(10000, $pl['totals']['revenue']);
        $this->assertSame(200, $pl['totals']['cogs']);                                                // the waste
        $this->assertSame(9800, $pl['totals']['gross']);
        $this->assertSame(9800, $pl['totals']['net']);
        $bs = $rep->balanceSheet($o, $today);
        $this->assertTrue($bs['balanced']);
        $this->assertSame($bs['assets'], $bs['liabilities'] + $bs['equity']);
        $this->assertSame(800 + 11600 + 61600 - 11600, $bs['assets']);                         // stock, takings, bank, less the deposit's other side held in suspense
        $cf = $rep->cashFlow($o, now()->startOfMonth()->toDateString(), $today);
        $this->assertTrue($cf['reconciles']);
        $this->assertSame(0, $cf['opening']);
        $this->assertSame(50000 + 11600, $cf['closing']);
        $this->assertSame($cf['closing'], $cf['opening'] + $cf['net']);
        // a period with nothing in it has no flow and the opening carries over
        $later = $rep->cashFlow($o, now()->addDay()->toDateString(), now()->addDays(2)->toDateString());
        $this->assertSame(61600, $later['opening']);
        $this->assertSame(0, $later['net']);
        $this->assertSame('INVALID', $this->code(fn () => $rep->profitLoss($o, '2026-12-31', '2026-01-01')));
        // one site
        $only = $rep->profitLoss($o, now()->startOfMonth()->toDateString(), $today, $s->id);
        $this->assertSame(10000, $only['totals']['revenue']);
        $ledger = $rep->ledger($o, ChartService::byKey('sales')->id, now()->startOfMonth()->toDateString(), $today);
        $this->assertSame(10000, $ledger['closing']);
        $this->assertSame('INVALID', $this->code(fn () => $rep->ledger($o, 999999, $today, $today)));
    }

    public function test_cash_flow_classifies_by_cash_flow_item_and_unclassified_is_shown(): void
    {
        [, $acc, $o, $fa] = $this->books();
        $rep = app(LedgerReportService::class);
        $today = now()->toDateString();
        $names = fn ($cf) => collect($cf['sections'])->flatMap(fn ($s) => collect($s[1])->pluck('amount', 'name'))->all();
        $before = $names($rep->cashFlow($o, $today, $today));
        $this->assertSame(50000, $before['Not classified'] ?? 0);                                    // the opening balance has no item
        $this->assertSame(11600, $before['Other operating cash flows']);                             // the deposit sits in suspense, which is "other operating"
        $item = \App\Models\CfItem::where('code', 'FIN-EQ')->first();
        app(ChartService::class)->save($acc, GlAccount::where('system_key', 'opening')->first(), ['code' => '3100', 'name' => 'Opening balances', 'type' => 'equity', 'class' => '', 'cf_item_id' => $item->id]);
        $after = $names($rep->cashFlow($o, $today, $today));
        $this->assertSame(50000, $after['Owner contributions and drawings']);
        $this->assertArrayNotHasKey('Not classified', $after);
    }

    public function test_statement_access_is_by_permission_and_site(): void
    {
        [$s] = $this->books();
        [$other] = $this->site('BBB');
        $rep = app(LedgerReportService::class);
        $today = now()->toDateString();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $rep->trialBalance($this->user('viewer'), $today)));
        $mgr = $this->user('manager');                                                               // may read the books, not change them
        $this->assertTrue($rep->trialBalance($mgr, $today)['balanced']);
        $scoped = $this->user('accountant', ['all_sites' => false]);
        $scoped->sites()->attach($other->id);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $rep->profitLoss($scoped, $today, $today, $s->id)));
        $this->assertSame(0, $rep->profitLoss($scoped, now()->startOfMonth()->toDateString(), $today)['totals']['revenue']);   // sees only BBB's lines
        $this->assertSame('FORBIDDEN', $this->code(fn () => $rep->checks($scoped)));
    }

    // ------------------------------------------------------------ chart of accounts

    public function test_chart_rules(): void
    {
        $acc = $this->user('accountant');
        $svc = app(ChartService::class);
        $in = ['code' => '6999', 'name' => 'Rent', 'type' => 'expense', 'class' => 'opex', 'cf_item_id' => ''];
        $rent = $svc->save($acc, null, $in);
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, $in)));                                // duplicate code
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['code' => '!', 'name' => 'x', 'type' => 'expense'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['code' => '6300', 'name' => 'x', 'type' => 'mystery'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($acc, null, ['code' => '6300', 'name' => 'x', 'type' => 'expense', 'cf_item_id' => 9999])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('manager'), null, ['code' => '6300', 'name' => 'x', 'type' => 'expense'])));
        $sys = ChartService::byKey('ap');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($acc, $sys, ['code' => '2000', 'name' => 'AP', 'type' => 'asset'])));   // system accounts keep their type
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($acc, $sys, ['code' => '2000', 'name' => 'AP', 'type' => 'liability', 'is_active' => false])));
        $this->assertSame('OK', $this->code(fn () => $svc->save($acc, $sys, ['code' => '2001', 'name' => 'Trade creditors', 'type' => 'liability', 'is_active' => true])));   // renumber and rename are fine
        $this->gl()->manual($acc, now()->toDateString(), 'Rent', 'r', $this->manualLines('6999', '1900', '300'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($acc, $rent->refresh(), ['code' => '6999', 'name' => 'Rent', 'type' => 'asset'])));    // has postings
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->save($acc, $rent, ['code' => '6999', 'name' => 'Rent', 'type' => 'expense', 'is_active' => false])));   // has a balance
        $this->assertSame('OK', $this->code(fn () => $svc->saveCf($acc, null, ['code' => 'op-rent', 'name' => 'Rent paid', 'section' => 'operating'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveCf($acc, null, ['code' => 'OP-RENT', 'name' => 'Again', 'section' => 'operating'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveCf($acc, null, ['code' => 'X-1', 'name' => 'Odd', 'section' => 'sideways'])));
        $this->assertDatabaseHas('audit_log', ['action' => 'gl_account.create']);
    }

    // ------------------------------------------------------------ screens

    public function test_screens_render_guard_and_export(): void
    {
        [$s, $acc, $o] = $this->books();
        $this->actingAs($o);
        foreach (['accounting.index', 'accounting.chart', 'accounting.cf', 'accounting.periods', 'accounting.new'] as $r) {
            $this->get(route($r))->assertOk();
        }
        foreach (array_keys(LedgerReportService::TYPES) as $t) {
            $this->get(route('accounting.report', $t))->assertOk();
        }
        $this->get(route('accounting.report', ['type' => 'ledger', 'account' => ChartService::byKey('sales')->id, 'from' => '2000-01-01']))->assertOk()->assertSee('Sales');
        $this->get(route('accounting.report', ['type' => 'trial_balance', 'csv' => 1]))->assertOk()->assertSee('Inventory');
        $this->get(route('accounting.report', 'nonsense'))->assertNotFound();
        $this->get(route('accounting.report', ['type' => 'profit_loss', 'from' => '2026-12-31', 'to' => '2026-01-01']))->assertSessionHasErrors('form');
        $e = JournalEntry::first();
        $this->get(route('accounting.show', $e))->assertOk()->assertSee($e->number);
        $this->post(route('accounting.store'), ['date' => now()->toDateString(), 'description' => 'Test', 'reason' => 'Because', 'lines' => $this->manualLines('6100', '1900', '9.00')])->assertRedirect();
        $this->post(route('accounting.store'), ['date' => now()->toDateString(), 'description' => 'Bad', 'reason' => 'Because', 'lines' => $this->manualLines('6100', '1900', '0')])->assertSessionHasErrors('form');
        $this->post(route('accounting.sync'), [])->assertRedirect(route('accounting.index'));
        $this->get(route('accounting.index', ['source' => 'manual']))->assertOk()->assertSee('Test');
        $this->get(route('modules.index'))->assertOk()->assertSee('Chart of Accounts')->assertSee('Trial Balance');
        // a manager reads, never writes; a viewer sees nothing
        $m = $this->user('manager');
        $this->actingAs($m)->get(route('accounting.report', 'trial_balance'))->assertOk();
        $this->post(route('accounting.sync'))->assertForbidden();
        $this->post(route('accounting.store'), [])->assertForbidden();
        $this->post(route('accounting.periods.close'), ['period' => '2020-01'])->assertForbidden();
        $this->post(route('accounting.chart.save'), [])->assertForbidden();
        $this->actingAs($this->user('viewer'))->get(route('accounting.index'))->assertForbidden();
        $this->get(route('accounting.report', 'trial_balance'))->assertForbidden();
        $this->actingAs($acc)->post(route('accounting.periods.close'), ['period' => now()->format('Y-m')])->assertSessionHasErrors('form');
    }
}
