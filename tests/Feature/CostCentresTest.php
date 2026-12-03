<?php

namespace Tests\Feature;

use App\Models\Dimension;
use App\Models\GlAccount;
use App\Services\AccountingService;
use App\Services\CentreReportService;
use App\Services\CentreService;
use App\Services\ChartService;
use App\Services\FinanceReportService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Overhead allocation and the centre income statements. */
class CostCentresTest extends TestCase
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

    /** @return array{0: Dimension, 1: Dimension} restaurant 600.00 and bar 400.00 of sales, and 100.00 of general expenses with no centre */
    private function ledger(): array
    {
        $acc = $this->user('accountant');
        $rest = Dimension::create(['kind' => 'revenue_centre', 'code' => 'RST', 'name' => 'Restaurant']);
        $bar = Dimension::create(['kind' => 'revenue_centre', 'code' => 'BAR', 'name' => 'Bar']);
        $gl = app(AccountingService::class);
        $gl->manual($acc, now()->toDateString(), 'Sales', 'r', [['account' => '1900', 'debit' => '1000.00', 'credit' => ''], ['account' => '4000', 'debit' => '', 'credit' => '600.00', 'revenue_centre' => $rest->id], ['account' => '4000', 'debit' => '', 'credit' => '400.00', 'revenue_centre' => $bar->id]]);
        $gl->manual($acc, now()->toDateString(), 'Rent', 'r', [['account' => '6100', 'debit' => '100.00', 'credit' => ''], ['account' => '1900', 'debit' => '', 'credit' => '100.00']]);

        return [$rest, $bar];
    }

    private function rule(array $over = []): \App\Models\AllocationRule
    {
        return app(CentreService::class)->saveRule($this->user('accountant'), null, $over + ['name' => 'Rent by revenue', 'target_col' => 'revenue_centre_id', 'basis' => 'revenue', 'source_account_ids' => [ChartService::byKey('expenses_general')->id], 'is_active' => true]);
    }

    public function test_split_adds_up_exactly(): void
    {
        $this->assertSame(100, array_sum(CentreService::split(100, [1 => 1.0, 2 => 1.0, 3 => 1.0])));
        $this->assertSame([1 => 34, 2 => 33, 3 => 33], CentreService::split(100, [1 => 1.0, 2 => 1.0, 3 => 1.0]));
        $this->assertSame([], CentreService::split(0, [1 => 1.0]));
        $this->assertSame([], CentreService::split(100, []));
    }

    public function test_overhead_is_shared_by_revenue_and_the_report_adds_up_to_the_ledger(): void
    {
        [$rest, $bar] = $this->ledger();
        $acc = $this->user('accountant');
        $this->rule();
        $x = app(CentreService::class)->run($acc, now()->format('Y-m'));
        $this->assertSame(10000, $x['allocated']);
        $res = app(FinanceReportService::class)->run($acc, 'profit_centre_report', []);
        $by = collect($res['rows'])->keyBy('centre');
        $this->assertSame(60000, $by['RST · Restaurant']['revenue']);
        $this->assertSame(6000, $by['RST · Restaurant']['allocated']);
        $this->assertSame(54000, $by['RST · Restaurant']['profit']);
        $this->assertSame(36000, $by['BAR · Bar']['profit']);
        $this->assertSame(90000, $by['Total']['profit']);                                 // revenue 1000 less rent 100: the ledger's profit
        $this->assertFalse($by->has('Overhead not yet allocated'));
        $again = app(CentreService::class)->run($acc, now()->format('Y-m'));              // a second run replaces, never doubles
        $this->assertSame(10000, $again['allocated']);
        $this->assertSame(2, \DB::table('allocation_results')->count());
    }

    public function test_unrun_months_show_as_overhead_not_yet_allocated(): void
    {
        $this->ledger();
        $this->rule();
        $res = app(FinanceReportService::class)->run($this->user('accountant'), 'profit_centre_report', []);
        $by = collect($res['rows'])->keyBy('centre');
        $this->assertSame(10000, $by['Overhead not yet allocated']['allocated']);
        $this->assertSame(90000, $by['Total']['profit']);                                 // still ties to the ledger
    }

    public function test_fixed_weights_and_equal_shares(): void
    {
        [$rest, $bar] = $this->ledger();
        $acc = $this->user('accountant');
        $svc = app(CentreService::class);
        $this->rule(['basis' => 'fixed', 'weights' => [$rest->id => 3, $bar->id => 1]]);
        $svc->run($acc, now()->format('Y-m'));
        $this->assertSame(7500, (int) \DB::table('allocation_results')->where('target_id', $rest->id)->value('amount_cents'));
        $this->assertSame(2500, (int) \DB::table('allocation_results')->where('target_id', $bar->id)->value('amount_cents'));
    }

    public function test_rules_are_checked(): void
    {
        $this->ledger();
        $acc = $this->user('accountant');
        $svc = app(CentreService::class);
        $this->rule();
        $this->assertSame('INVALID', $this->code(fn () => $this->rule(['name' => 'Again'])));                                  // the same account is shared out twice
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveRule($acc, null, ['name' => 'x', 'target_col' => 'cost_centre_id', 'basis' => 'headcount', 'source_account_ids' => [ChartService::byKey('sales')->id]])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveRule($acc, null, ['name' => 'x', 'target_col' => 'department_id', 'basis' => 'fixed', 'source_account_ids' => [ChartService::byKey('sales')->id]])));   // not an expense account
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveRule($this->user('manager'), null, [])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->run($this->user('manager'), now()->format('Y-m'))));
    }

    public function test_every_centre_report_runs_on_an_empty_ledger(): void
    {
        $acc = $this->user('accountant');
        foreach (array_keys(CentreReportService::TYPES) as $type) {
            $res = app(FinanceReportService::class)->run($acc, $type, []);
            foreach ($res['rows'] as $row) {
                $this->assertEqualsCanonicalizing(array_keys($res['columns']), array_keys($row), $type);
            }
        }
    }
}
