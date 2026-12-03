<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\StaffCharge;
use App\Models\StockLedger;
use App\Models\Setting;
use App\Services\CostingService;
use App\Services\CustodyService;
use App\Services\PurchasingService;
use App\Services\StockControlService;
use App\Services\StockReconciliationService;
use App\Services\ToleranceService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Custody and handovers, tolerance rules, variance cases, the five dispositions and the charge-back workflow. */
class CustodyToleranceTest extends TestCase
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

    private function emp(string $n): Employee
    {
        return Employee::create(['first_name' => $n, 'last_name' => 'X', 'display_name' => $n.' X', 'status' => 'active']);
    }

    /** Main store with 24 sodas at 50.00; Ann and Ben hold it; one count with 3 bottles missing (150.00). */
    private function world(bool $count = true): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $main = CostingService::defaultStorage($site->id);
        $soda = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'SODA', 'name' => 'Soda', 'unit' => 'bottle']);
        StockLedger::create(['site_id' => $site->id, 'storage_id' => $main->id, 'stock_item_id' => $soda->id, 'qty' => 24, 'type' => 'receipt', 'unit_cost_cents' => 5000]);
        $a = $this->emp('Ann');
        $b = $this->emp('Ben');
        app(CustodyService::class)->setInitial($m, $main, [$a->id, $b->id]);
        $c = null;
        if ($count) {
            $svc = app(StockControlService::class);
            $c = $svc->startCount($m, $site->id, null, $main->id);
            $svc->saveCounts($m, $c, [$c->lines()->first()->id => '21']);
            $svc->countAction($m, $c, 'submit');
            $c = $c->fresh();
        }

        return compact('m', 'site', 'main', 'soda', 'a', 'b', 'c');
    }

    public function test_a_shortage_with_custodians_must_be_decided_before_the_count_is_approved(): void
    {
        ['m' => $m, 'c' => $c] = $this->world();
        $rec = app(StockReconciliationService::class);
        $this->assertSame(15000, $rec->assess($c)['shortage']);
        $this->assertTrue($rec->required($c));
        $this->assertSame('DECISION_NEEDED', $this->code(fn () => app(StockControlService::class)->countAction($m, $c, 'approve')));
        $this->assertSame('INVALID', $this->code(fn () => $rec->dispose($m, $c, 'writeoff', ['reason' => ''])));
        $rec->dispose($m, $c, 'writeoff', ['reason' => 'Breakage found']);
        $this->assertFalse($rec->required($c->fresh()));
        app(StockControlService::class)->countAction($m, $c->fresh(), 'approve');
        $this->assertSame('approved', $c->fresh()->status);
    }

    public function test_a_tolerance_rule_allows_part_of_the_loss_and_bands_the_rest(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'c' => $c] = $this->world();
        $tol = app(ToleranceService::class);
        $rec = app(StockReconciliationService::class);
        $tol->save($m, null, ['name' => 'Cap', 'site_id' => $s->id, 'scope' => 'storage', 'storage_id' => $main->id, 'basis' => 'value_cap', 'allowed' => '100', 'amber_multiple' => '2', 'effective_from' => now()->subDay()->toDateString()]);
        $f = $rec->figures($c);
        $this->assertSame([15000, 10000, 5000, 'amber'], [$f['shortage'], $f['allowed'], $f['excess'], $f['band']]);
        $tol->save($m, null, ['name' => 'Tight', 'site_id' => $s->id, 'scope' => 'storage', 'storage_id' => $main->id, 'basis' => 'value_cap', 'allowed' => '10', 'amber_multiple' => '2', 'effective_from' => now()->toDateString()]);
        $this->assertSame('red', $rec->figures($c)['band'], 'loss is beyond twice the allowance');
    }

    public function test_dispositions_post_to_the_ledger_and_cancelling_reverses_them(): void
    {
        ['m' => $m, 'c' => $c] = $this->world();
        $rec = app(StockReconciliationService::class);
        $d = $rec->dispose($m, $c, 'supplier_claim', ['reason' => 'Short delivery', 'amount' => '100'])[0];
        $this->assertSame([10000, 'posted'], [$d->amount_cents, $d->status]);
        $this->assertNotNull($d->journal_entry_id);
        $this->assertSame(5000, $rec->remaining($rec->caseOf($c)));
        $rec->cancel($m, $d, 'Wrong supplier');
        $this->assertSame('cancelled', $d->fresh()->status);
        $this->assertSame(15000, $rec->remaining($rec->caseOf($c)));
    }

    public function test_a_chargeback_needs_the_rule_told_approval_the_dispute_window_and_then_becomes_a_staff_charge(): void
    {
        ['m' => $m, 'site' => $s, 'main' => $main, 'a' => $a, 'b' => $b, 'c' => $c] = $this->world();
        Setting::put('chargeback_dispute_days', 0);
        $rec = app(StockReconciliationService::class);
        $rule = app(ToleranceService::class)->save($m, null, ['name' => 'Zero', 'site_id' => $s->id, 'scope' => 'storage', 'storage_id' => $main->id, 'basis' => 'value_cap', 'allowed' => '0', 'amber_multiple' => '2', 'effective_from' => now()->subDay()->toDateString()]);
        $this->assertSame('INVALID', $this->code(fn () => $rec->dispose($m, $c, 'chargeback', ['reason' => 'Cases missing'])), 'nobody has been told the rule');
        app(ToleranceService::class)->acknowledge($m, $rule, $a->id);
        app(ToleranceService::class)->acknowledge($m, $rule, $b->id);
        $rows = $rec->dispose($m, $c, 'chargeback', ['reason' => 'Cases missing', 'penalty' => '20']);
        $this->assertCount(2, $rows);
        $this->assertSame(17000 + 0, (int) collect($rows)->sum(fn ($d) => $d->amount_cents + $d->penalty_cents));
        $d = $rows[0];
        $this->assertSame('proposed', $d->status);
        $this->assertSame('BAD_STATE', $this->code(fn () => $rec->release($m, $d)));
        $rec->approve($m, $d);
        $this->assertSame('BAD_STATE', $this->code(fn () => $rec->release($m, $d->fresh())), 'must be acknowledged');
        $rec->acknowledge($m, $d->fresh());
        $rec->release($m, $d->fresh());
        $ch = StaffCharge::where('disposition_id', $d->id)->first();
        $this->assertNotNull($ch);
        $this->assertSame($d->amount_cents + $d->penalty_cents, (int) $ch->amount_cents);
        $rec->cancel($m, $d->fresh(), 'Mistake');
        $this->assertSame('voided', $ch->fresh()->status);
    }

    public function test_a_dispute_stops_release_and_the_monthly_cap_is_enforced(): void
    {
        ['m' => $m, 'c' => $c] = $this->world();
        Setting::put('chargeback_dispute_days', 0);
        $rec = app(StockReconciliationService::class);
        Setting::put('chargeback_cap_cents', 1000);
        $this->assertSame('INVALID', $this->code(fn () => $rec->dispose($m, $c, 'chargeback', ['reason' => 'Missing'])), 'over the monthly limit');
        Setting::put('chargeback_cap_cents', 0);
        $d = $rec->dispose($m, $c, 'chargeback', ['reason' => 'Missing'])[0];
        $rec->approve($m, $d);
        $rec->dispute($m, $d->fresh(), 'I was off that day');
        $this->assertSame('BAD_STATE', $this->code(fn () => $rec->release($m, $d->fresh())));
        $rec->approve($m, $d->fresh());
        $this->assertSame('approved', $d->fresh()->status);
    }

    public function test_a_handover_moves_custody_once_the_count_is_submitted(): void
    {
        ['m' => $m, 'main' => $main, 'a' => $a, 'b' => $b] = $this->world(false);
        $cus = app(CustodyService::class);
        $new = $this->emp('Cy');
        $h = $cus->start($m, $main, [$new->id], 'Shift change');
        $this->assertSame('counting', $h->status);
        $this->assertSame('INVALID', $this->code(fn () => $cus->sign($m, $h)), 'count not yet submitted');
        $this->assertSame('BAD_STATE', $this->code(fn () => $cus->start($m, $main, [$new->id])));
        $svc = app(StockControlService::class);
        $c = \App\Models\StockCount::findOrFail($h->stock_count_id);
        $svc->saveCounts($m, $c, [$c->lines()->first()->id => '24']);
        $svc->countAction($m, $c, 'submit');
        $cus->sign($m, $h->fresh());
        $this->assertSame([$new->id], $cus->custodians($cus->current($main->id)));
        $this->assertNotContains($a->id, $cus->custodians($cus->current($main->id)));
        $this->assertSame('signed', $h->fresh()->status);
    }

    public function test_a_charge_back_can_be_paid_by_the_person_with_no_payroll_and_a_released_charge_can_be_paid_too(): void
    {
        ['m' => $m, 'c' => $c] = $this->world();
        Setting::put('chargeback_dispute_days', 3);
        $rec = app(StockReconciliationService::class);
        $rows = $rec->dispose($m, $c, 'chargeback', ['reason' => 'Missing', 'penalty' => '10']);
        $d = $rows[0];
        $this->assertSame('BAD_STATE', $this->code(fn () => $rec->settle($m, $d, 'cash')), 'must be approved and acknowledged first');
        $rec->approve($m, $d);
        $rec->acknowledge($m, $d->fresh());
        $this->assertSame('INVALID', $this->code(fn () => $rec->settle($m, $d->fresh(), 'cheque')));
        $rec->settle($m, $d->fresh(), 'mpesa', 'QWE123');
        $this->assertSame(['settled', 'mpesa'], [$d->fresh()->status, $d->fresh()->paid_method]);
        $this->assertSame(0, StaffCharge::where('disposition_id', $d->id)->count(), 'payroll never sees it');

        // the other person: released after the window, then pays part directly, then the rest
        Setting::put('chargeback_dispute_days', 0);
        $e = $rows[1];
        $rec->approve($m, $e);
        $rec->acknowledge($m, $e->fresh());
        $rec->release($m, $e->fresh());
        $ch = StaffCharge::where('disposition_id', $e->id)->first();
        $svc = app(\App\Services\StaffChargeService::class);
        $p = $svc->settle($m, $ch->id, 'cash', '20');
        $this->assertSame([2000, 'open'], [(int) $ch->fresh()->recovered_cents, $ch->fresh()->status]);
        $svc->settle($m, $ch->id, 'bank', null);
        $this->assertSame('recovered', $ch->fresh()->status);
        $svc->undoPayment($m, $p->id, 'Wrong employee');
        $this->assertSame('open', $ch->fresh()->status);
    }
}
