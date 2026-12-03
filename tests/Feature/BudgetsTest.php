<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Services\AccountingService;
use App\Services\BudgetService;
use App\Services\ChartService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Budgets, variance, forecasts and what-if. */
class BudgetsTest extends TestCase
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

    private function h_post(string $date, string $debit, string $credit, string $amount): void
    {
        app(AccountingService::class)->manual($this->poster ??= $this->user('accountant'), $date, 'Test', 'r', [['account' => $debit, 'debit' => $amount, 'credit' => ''], ['account' => $credit, 'debit' => '', 'credit' => $amount]]);
    }

    private $poster;

    private function budget(): Budget
    {
        $svc = app(BudgetService::class);
        $author = $this->user('accountant');
        $b = $svc->save($author, null, ['name' => 'Main '.now()->year, 'fiscal_year' => now()->year - 1, 'kind' => 'operating']);
        $svc->saveGrid($author, $b, [
            ['account' => ChartService::byKey('expenses_general')->id, 'months' => array_fill(1, 12, '100.00')],
            ['account' => ChartService::byKey('sales')->id, 'months' => array_fill(1, 12, '1000.00')],
        ]);

        return $b->fresh();
    }

    public function test_approval_is_by_another_person_and_locks_the_figures(): void
    {
        $svc = app(BudgetService::class);
        $b = $this->budget();
        $author = \App\Models\User::find($b->created_by);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->approve($author, $b)));
        $svc->approve($this->user('accountant'), $b);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->saveGrid($author, $b->fresh(), [])));
        $v = $svc->revise($this->user('accountant'), $b->fresh(), 'Rent changed');
        $this->assertSame(2, (int) $v->version);
        $this->assertSame('draft', $v->status);
    }

    public function test_grid_rejects_wrong_accounts_and_duplicates(): void
    {
        $svc = app(BudgetService::class);
        $b = $this->budget();
        $u = \App\Models\User::find($b->created_by);
        $asset = ChartService::byKey('plant_equipment')->id;
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveGrid($u, $b, [['account' => $asset, 'months' => [1 => '5']]])));
        $e = ChartService::byKey('expenses_general')->id;
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveGrid($u, $b, [['account' => $e, 'months' => [1 => '5']], ['account' => $e, 'months' => [2 => '5']]])));
    }

    public function test_variance_against_posted_actuals(): void
    {
        $svc = app(BudgetService::class);
        $b = $this->budget();
        $y = $b->fiscal_year;
        $this->h_post("$y-01-15", '6100', '1900', '130.00');                       // spent 130 against a budget of 100 in January
        $acc = $this->user('accountant');
        $v = $svc->variance($acc, $b, "$y-01");
        $row = collect($v['rows'])->firstWhere('code', ChartService::byKey('expenses_general')->code);
        $this->assertSame(10000, $row['budget_ytd']);
        $this->assertSame(13000, $row['actual_ytd']);
        $this->assertSame(-3000, $row['variance']);                              // overspend is unfavourable
        $this->assertSame(120000, $row['budget_year']);
    }

    public function test_generate_from_last_year_with_uplift(): void
    {
        $svc = app(BudgetService::class);
        $author = $this->user('accountant');
        $this->h_post(now()->subYears(2)->format('Y').'-03-10', '6100', '1900', '200.00');
        $b = $svc->save($author, null, ['name' => 'Next', 'fiscal_year' => now()->year - 1, 'kind' => 'operating']);
        $n = $svc->generate($author, $b, now()->year - 2, 10.0);
        $this->assertSame(1, $n);
        $this->assertSame(22000, (int) $b->lines()->where('period', $b->fiscal_year.'-03')->sum('amount_cents'));
    }

    public function test_forecast_methods_and_what_if(): void
    {
        $svc = app(BudgetService::class);
        $b = $this->budget();                                                   // last year: all twelve months are actual
        $acc = $this->user('accountant');
        $f = $svc->forecast($acc, $b, 'budget');
        $this->assertSame($b->fiscal_year.'-12', $f['actual_through']);
        $w = $svc->whatIf($f, ['revenue' => 10]);
        $this->assertSame($w['base']['profit'], $w['scenario']['profit']);      // a past year cannot be changed

        $next = $svc->save($acc, null, ['name' => 'Future', 'fiscal_year' => now()->year + 1, 'kind' => 'operating']);
        $svc->saveGrid($acc, $next, [['account' => ChartService::byKey('sales')->id, 'months' => array_fill(1, 12, '1000.00')], ['account' => ChartService::byKey('expenses_general')->id, 'months' => array_fill(1, 12, '400.00')]]);
        $f = $svc->forecast($acc, $next->fresh(), 'budget');
        $this->assertNull($f['actual_through']);
        $this->assertSame(12 * 60000, array_sum($f['profit']));
        $w = $svc->whatIf($f, ['revenue' => -10, 'opex' => 25]);
        $this->assertSame(12 * (90000 - 50000), $w['scenario']['profit']);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->forecast($acc, $svc->save($acc, null, ['name' => 'Capex', 'fiscal_year' => now()->year, 'kind' => 'capex']), 'budget')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveScenario($acc, $next, 'Bad', ['revenue' => 5000])));
    }

    public function test_limited_users_only_see_their_own_branch_budgets(): void
    {
        [$a] = $this->site('BUA');
        [$b2] = $this->site('BUB');
        $svc = app(BudgetService::class);
        $owner = $this->user('accountant');
        $mine = $svc->save($owner, null, ['name' => 'Mine', 'fiscal_year' => now()->year, 'kind' => 'operating', 'site_id' => $a->id]);
        $other = $svc->save($owner, null, ['name' => 'Other', 'fiscal_year' => now()->year, 'kind' => 'operating', 'site_id' => $b2->id]);
        $whole = $svc->save($owner, null, ['name' => 'Whole', 'fiscal_year' => now()->year, 'kind' => 'operating']);
        $lim = $this->user('accountant', ['all_sites' => false]);
        $lim->sites()->attach($a->id);
        $names = $svc->listFor($lim)->pluck('name')->all();
        $this->assertSame(['Mine'], $names);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->visible($lim, $other)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->visible($lim, $whole)));
        $this->assertSame('OK', $this->code(fn () => $svc->visible($lim, $mine)));
    }
}
