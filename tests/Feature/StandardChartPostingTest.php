<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Models\Shift;
use App\Models\ShiftReconciliation;
use App\Models\Site;
use App\Models\StaffCharge;
use App\Models\StaffChargeDeduction;
use App\Services\ChartService;
use App\Services\ShiftDeskService;
use App\Services\ShiftPostingService;
use App\Services\StaffChargeService;
use App\Support\ApiError;
use App\Support\ChartDefaults;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** The standard Kenyan chart, the sales posting when a till shift is accepted, undoing it, and staff charges taken through payroll. */
class StandardChartPostingTest extends TestCase
{
    private int $pay = 0;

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

    private function shift(Site $site, int $id, array $over = []): Shift
    {
        return Shift::create($over + ['site_id' => $site->id, 'pos_shift_id' => $id, 'cashier' => 'Kerry', 'status' => 'closed', 'opened_at' => now()->subHours(8), 'closed_at' => now()->subHour(), 'opening_cents' => 0,
            'expected_cents' => 0, 'counted_cents' => 0, 'variance_cents' => 0, 'count_result' => 'exact', 'count_attempts' => 1, 'counts' => []]);
    }

    /** A receipt with one line per [category, cents]; tax and discount given in cents. */
    private function sale(Site $site, Shift $sh, int $order, array $lines, string $tender, int $tax = 0, int $disc = 0): Sale
    {
        $sub = array_sum(array_column($lines, 1));
        $total = $sub - $disc;
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => $order, 'status' => 'closed', 'waiter' => 'Kerry', 'pos_shift_id' => $sh->pos_shift_id, 'closed_at' => now()->subHours(2), 'business_date' => now()->toDateString(),
            'subtotal_cents' => $sub, 'discount_cents' => $disc, 'tax_cents' => $tax, 'total_cents' => $total, 'paid_cents' => $total]);
        SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => ++$this->pay, 'pos_order_id' => $order, 'method' => str_contains($tender, ':') ? 'house' : strtolower($tender), 'tender_label' => $tender, 'amount_cents' => $total, 'pos_shift_id' => $sh->pos_shift_id, 'paid_at' => now()->subHours(2)]);
        foreach ($lines as [$cat, $c]) {
            SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => 'Item', 'category' => $cat, 'qty' => 1, 'unit_cents' => $c, 'total_cents' => $c]);
        }

        return $s;
    }

    private function net(JournalEntry $je): array
    {
        return $je->lines->groupBy(fn ($l) => GlAccount::find($l->gl_account_id)->system_key)->map(fn ($g) => (int) $g->sum('debit_cents') - (int) $g->sum('credit_cents'))->all();
    }

    private function accept(Shift $sh, $m): JournalEntry
    {
        $svc = app(ShiftDeskService::class);
        foreach ($svc->checklist($sh)['modes'] as $l) {
            $l['skip'] || $svc->verifyMode($m, $sh, $l['label'], ['action' => 'match']);
        }
        $svc->verifyCash($m, $sh, ['action' => 'verify']);
        $svc->accept($m, $sh, null);

        return JournalEntry::where('source_type', ShiftPostingService::SOURCE)->where('source_id', $sh->id)->firstOrFail();
    }

    public function test_the_standard_chart_is_complete_unique_and_editable(): void
    {
        $this->site('AAA');
        $codes = array_column(ChartDefaults::ACCOUNTS, 0);
        $this->assertSame(count($codes), count(array_unique($codes)), 'no two standard accounts share a code');
        foreach (['food_sales', 'alcohol_sales', 'service_charge_income', 'complimentary', 'till_surplus', 'staff_receivable', 'till_writeoff', 'bank_charges', 'income_tax', 'depreciation', 'retained_earnings', 'stock_food'] as $k) {
            $this->assertNotNull(GlAccount::where('system_key', $k)->first(), "$k is in the chart");
        }
        $this->assertSame('expense', GlAccount::where('system_key', 'complimentary')->value('type'));
        $this->assertSame('liability', GlAccount::where('system_key', 'till_surplus')->value('type'));
        // the store can rename one and it keeps its key
        GlAccount::where('system_key', 'food_sales')->update(['name' => 'Restaurant sales']);
        $this->assertSame('Restaurant sales', ChartService::byKey('food_sales')->name);
    }

    public function test_a_missing_standard_account_is_made_on_demand_even_when_its_code_is_taken(): void
    {
        $this->site('AAA');
        $a = GlAccount::where('system_key', 'packaging')->firstOrFail();
        $code = $a->code;
        $a->delete();
        GlAccount::create(['code' => $code, 'name' => 'Something the store made', 'type' => 'expense', 'class' => 'opex', 'is_active' => true]);
        $made = ChartService::byKey('packaging');
        $this->assertSame('packaging', $made->system_key);
        $this->assertSame($code.'.1', $made->code);
    }

    public function test_the_profit_and_loss_splits_other_income_finance_costs_and_tax_and_the_books_balance(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('owner');
        $sh = $this->shift($site, 1);
        $this->sale($site, $sh, 1, [['Food', 100000]], 'Cash');
        $je = $this->accept($sh, $this->user('manager'));
        $this->assertSame(0, array_sum($this->net($je)), 'debits equal credits');
        $pl = app(\App\Services\LedgerReportService::class)->profitLoss($m, now()->startOfMonth()->toDateString(), now()->toDateString());
        $this->assertSame(100000, $pl['totals']['revenue']);
        $this->assertSame(100000, $pl['totals']['net']);
        $this->assertArrayHasKey('finance', $pl['totals']);
    }

    public function test_accepting_a_shift_posts_its_sales_to_the_standard_accounts(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $sh = $this->shift($site, 10, ['expected_cents' => 50000, 'counted_cents' => 50000]);
        $this->sale($site, $sh, 1, [['Main food', 50000]], 'Cash');                                   // food, cash
        $this->sale($site, $sh, 2, [['Beer', 30000], ['Soft drinks', 20000]], 'M-Pesa', 0, 5000);    // bar + beverage, 50.00 discount
        $this->sale($site, $sh, 3, [['Food', 11600]], 'Visa card', 1600);                              // 16.00 VAT inside
        $je = $this->accept($sh, $m);
        $n = $this->net($je);
        $this->assertSame(0, array_sum($n));
        $this->assertSame(50000, $n['cash_clearing']);
        $this->assertSame(45000, $n['mobile_clearing']);
        $this->assertSame(11600, $n['card_clearing']);
        $this->assertSame(5000, $n['discounts']);
        $this->assertSame(-1600, $n['vat_out']);
        $this->assertSame(-(50000 + 10000), $n['food_sales'], 'food: 500.00 plus 100.00 net of VAT');
        $this->assertSame(-30000, $n['alcohol_sales']);
        $this->assertSame(-20000, $n['beverage_sales']);
        $this->assertSame(1, JournalEntry::where('source_type', ShiftPostingService::SOURCE)->count(), 'posted once');
    }

    public function test_complimentary_and_staff_bills_hit_their_own_accounts_and_a_surplus_is_held(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $jane = Employee::create(['first_name' => 'Jane', 'last_name' => 'Doe', 'display_name' => 'Jane Doe', 'status' => 'active']);
        $sh = $this->shift($site, 11, ['expected_cents' => 10000, 'counted_cents' => 12000, 'variance_cents' => 2000, 'count_result' => 'over', 'surplus_cents' => 2000]);
        $this->sale($site, $sh, 1, [['Food', 30000]], 'Complimentary');
        $this->sale($site, $sh, 2, [['Food', 40000]], 'Staff to pay: Jane Doe');
        $this->sale($site, $sh, 3, [['Food', 10000]], 'Cash');
        $svc = app(ShiftDeskService::class);
        $svc->verifyCash($m, $sh, ['action' => 'verify', 'reason' => 'counted twice, extra 20.00 in the drawer']);
        $svc->accept($m, $sh, null);
        $n = $this->net(JournalEntry::where('source_type', ShiftPostingService::SOURCE)->firstOrFail());
        $this->assertSame(30000, $n['complimentary']);
        $this->assertSame(40000, $n['staff_receivable']);
        $this->assertSame(10000 + 2000, $n['cash_clearing'], 'cash sales plus the surplus');
        $this->assertSame(-2000, $n['till_surplus']);
        $this->assertSame(-80000, $n['food_sales']);
        $c = StaffCharge::where('source', 'staff_bill')->firstOrFail();
        $this->assertSame([$jane->id, 40000, 'open'], [$c->employee_id, $c->amount_cents, $c->status]);
    }

    public function test_the_daily_sync_leaves_the_sales_of_till_shifts_to_the_acceptance(): void
    {
        [$site] = $this->site('AAA');
        $sh = $this->shift($site, 12);
        $this->sale($site, $sh, 1, [['Food', 20000]], 'Cash');
        $res = app(\App\Services\PostingService::class)->sync($this->user('owner'));
        $this->assertSame(0, JournalEntry::where('source_type', 'sales_day')->count(), 'not posted before the shift is accepted');
        $this->assertSame([], $res['errors']);
    }

    public function test_reopening_a_shift_reverses_its_sales_and_it_can_be_accepted_again(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $sh = $this->shift($site, 13);
        $this->sale($site, $sh, 1, [['Food', 20000]], 'Cash');
        $je = $this->accept($sh, $m);
        $svc = app(ShiftDeskService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->reopen($m, $sh, '')));
        $svc->reopen($m, $sh, 'wrong shift');
        $this->assertSame('pending', $sh->fresh()->review_status);
        $this->assertNotNull(JournalEntry::where('reverses_id', $je->id)->first());
        $this->assertNull(app(ShiftPostingService::class)->standing($sh));
        $svc->accept($m, $sh->fresh(), null);
        $this->assertSame(2, JournalEntry::where('source_type', ShiftPostingService::SOURCE)->where('source_id', $sh->id)->count());
        $this->assertNotNull(app(ShiftPostingService::class)->standing($sh));
        $svc->reopen($m, $sh->fresh(), 'again');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->reopen($m, $sh->fresh(), 'twice')), 'only an accepted shift can be reopened');
    }

    public function test_a_decision_can_be_undone_and_made_again(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $jane = Employee::create(['first_name' => 'Jane', 'last_name' => 'Doe', 'display_name' => 'Jane Doe', 'status' => 'active']);
        $sh = $this->shift($site, 14);
        $this->sale($site, $sh, 1, [['Food', 100000]], 'M-Pesa');
        $svc = app(ShiftDeskService::class);
        $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'staff', 'received' => '900', 'employee_id' => $jane->id, 'reason' => 'short']);
        $rec = ShiftReconciliation::firstOrFail();
        $je = JournalEntry::findOrFail($rec->journal_entry_id);
        $this->assertSame('INVALID', $this->code(fn () => $svc->undoDecision($m, $sh, $rec->id, '')));
        $svc->undoDecision($m, $sh, $rec->id, 'typed the wrong amount');
        $this->assertSame(0, ShiftReconciliation::count());
        $this->assertSame('voided', StaffCharge::firstOrFail()->status);
        $this->assertNotNull(JournalEntry::where('reverses_id', $je->id)->first());
        $svc->verifyMode($m, $sh, 'M-Pesa', ['action' => 'match']);                                  // can be decided again
        $this->assertSame('verified', ShiftReconciliation::firstOrFail()->outcome);
    }

    public function test_an_undone_cash_write_off_rides_back_to_the_till(): void
    {
        [$site, $token] = $this->site('AAA');
        $m = $this->user('manager');
        $sh = $this->shift($site, 15, ['expected_cents' => 10000, 'counted_cents' => 9000, 'variance_cents' => -1000, 'count_result' => 'short', 'shortage_cents' => 1000]);
        $svc = app(ShiftDeskService::class);
        $svc->verifyCash($m, $sh, ['action' => 'writeoff', 'reason' => 'till error']);
        $rec = ShiftReconciliation::firstOrFail();
        $svc->undoDecision($m, $sh, $rec->id, 'was not an error');
        $this->assertDatabaseHas('till_reinstatements', ['site_id' => $site->id, 'pos_shift_id' => 15, 'reconciliation_id' => $rec->id, 'amount_cents' => 1000]);
        $r = $this->withToken($token)->postJson('/api/v1/sync/heartbeat', ['terminal' => 'T1'])->assertOk();
        $this->assertSame([['id' => 1, 'pos_shift_id' => 15, 'amount_cents' => 1000, 'writeoff_id' => $rec->id]], $r->json('till_reinstates'));
    }

    public function test_staff_charges_are_taken_through_payroll_recovered_on_approval_and_restored_on_void(): void
    {
        [$site] = $this->site('AAA');
        $m = $this->user('manager');
        $jane = Employee::create(['first_name' => 'Jane', 'last_name' => 'Doe', 'display_name' => 'Jane Doe', 'status' => 'active']);
        $c = StaffCharge::create(['site_id' => $site->id, 'employee_id' => $jane->id, 'amount_cents' => 50000, 'source' => 'till_shift', 'reason' => 'Till shortage']);
        $run = PayrollRun::create(['number' => 'PR-1', 'period_start' => now()->startOfMonth()->toDateString(), 'period_end' => now()->endOfMonth()->toDateString(), 'currency' => 'KES', 'status' => 'draft', 'created_by' => $this->user('owner')->id]);
        $svc = app(StaffChargeService::class);
        $owner = $this->user('owner');
        $this->assertSame('INVALID', $this->code(fn () => $svc->deduct($owner, $run, $c->id, '600')), 'more than is owed');
        $d = $svc->deduct($owner, $run, $c->id, '200');
        $this->assertSame(30000, StaffChargeService::free($c->fresh()));
        $svc->undo($owner, $d);                                                                       // undo
        $this->assertSame(50000, StaffChargeService::free($c->fresh()));
        $svc->deduct($owner, $run, $c->id, '200');
        $this->assertSame(20000, (int) StaffChargeDeduction::where('status', 'planned')->sum('amount_cents'));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->waive($owner, $c->id, 'forgiven')), 'planned in payroll: undo that first');
        $svc->recover($owner, $run);
        $c->refresh();
        $this->assertSame([20000, 'open'], [$c->recovered_cents, $c->status]);
        $net = $this->net(JournalEntry::where('source_type', 'staff_charge_recovery')->firstOrFail());
        $this->assertSame([20000, -20000], [$net['other_ded'], $net['staff_receivable']]);
        $svc->restore($owner, $run);
        $this->assertSame(0, (int) $c->fresh()->recovered_cents);
        $svc->waive($owner, $c->id, 'goodwill');
        $this->assertSame('waived', $c->fresh()->status);
        $w = $this->net(JournalEntry::where('source_type', 'staff_charge_waiver')->firstOrFail());
        $this->assertSame(50000, $w['till_writeoff']);
    }
}
