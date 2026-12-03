<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Budget;
use App\Models\BudgetScenario;
use App\Models\GlAccount;
use App\Models\Site;
use App\Services\BudgetService;
use Illuminate\Http\Request;

/** Budgets, budget against actual, forecasts and what-if scenarios. */
class BudgetController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly BudgetService $svc) {}

    public function index(Request $r)
    {
        return view('budgets.index', ['rows' => $this->svc->listFor($r->user()), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'kinds' => BudgetService::KINDS]);
    }

    public function store(Request $r)
    {
        return $this->guard(function () use ($r) {
            $b = $this->svc->save($r->user(), null, $r->only(['name', 'fiscal_year', 'kind', 'site_id']));

            return redirect()->route('budgets.show', $b)->with('ok', 'Budget created. Fill the grid, or generate it from last year.');
        });
    }

    public function show(Request $r, Budget $budget)
    {
        $u = $r->user();
        $this->svc->visible($u, $budget);
        $tab = in_array($r->query('tab'), ['grid', 'variance', 'forecast', 'whatif'], true) ? $r->query('tab') : 'grid';
        if ($budget->kind !== 'operating' && in_array($tab, ['forecast', 'whatif'], true)) {
            $tab = 'grid';
        }
        $d = ['budget' => $budget, 'tab' => $tab, 'kinds' => BudgetService::KINDS];
        if ($tab === 'grid') {
            $types = $budget->kind === 'capex' ? ['asset'] : ['revenue', 'expense'];
            $lines = $budget->lines()->get()->groupBy(fn ($l) => $l->gl_account_id.'|'.$l->department_id);
            $rows = [];
            foreach ($lines as $k => $g) {
                $rows[] = ['account' => (int) $g[0]->gl_account_id, 'department' => $g[0]->department_id, 'months' => $g->mapWithKeys(fn ($l) => [(int) substr($l->period, 5, 2) => number_format($l->amount_cents / 100, 2, '.', '')])->all()];
            }
            $d += ['accounts' => GlAccount::whereIn('type', $types)->where('is_active', true)->orderBy('code')->get(), 'departments' => \DB::table('departments')->orderBy('name')->get(['id', 'name']), 'rows' => $rows];
        } elseif ($tab === 'variance') {
            $d += ['v' => $this->svc->variance($u, $budget, $r->query('upto'))];
        } else {
            $f = $this->svc->forecast($u, $budget, (string) $r->query('method', 'budget'), (float) $r->query('growth', 0));
            $d += ['f' => $f, 'methods' => BudgetService::METHODS, 'buckets' => BudgetService::BUCKETS, 'growth' => (float) $r->query('growth', 0)];
            if ($tab === 'whatif') {
                $adj = [];
                foreach (array_keys(BudgetService::BUCKETS) as $k) {
                    $adj[$k] = is_numeric($r->query('adj.'.$k)) ? (float) $r->query('adj.'.$k) : 0.0;
                }
                if ($r->filled('scenario') && ($sc = BudgetScenario::where('budget_id', $budget->id)->find((int) $r->query('scenario')))) {
                    $adj = $sc->adjustments + $adj;
                }
                $d += ['adj' => $adj, 'w' => $this->svc->whatIf($f, $adj), 'scenarios' => $budget->scenarios()->orderBy('name')->get()];
            }
        }

        return view('budgets.show', $d);
    }

    public function grid(Request $r, Budget $budget)
    {
        return $this->guard(function () use ($r, $budget) {
            $this->svc->saveGrid($r->user(), $budget, array_values((array) $r->input('rows', [])));

            return redirect()->route('budgets.show', $budget)->with('ok', 'Budget saved.');
        });
    }

    public function generate(Request $r, Budget $budget)
    {
        return $this->guard(function () use ($r, $budget) {
            $n = $this->svc->generate($r->user(), $budget, (int) $r->input('base_year', $budget->fiscal_year - 1), (float) $r->input('uplift', 0));

            return redirect()->route('budgets.show', $budget)->with('ok', $n.' line(s) filled from '.(int) $r->input('base_year', $budget->fiscal_year - 1).' actuals. Review and adjust.');
        });
    }

    public function approve(Request $r, Budget $budget)
    {
        return $this->guard(function () use ($r, $budget) {
            $this->svc->approve($r->user(), $budget);

            return back()->with('ok', 'Approved. The figures are locked.');
        });
    }

    public function revise(Request $r, Budget $budget)
    {
        return $this->guard(function () use ($r, $budget) {
            $this->svc->revise($r->user(), $budget, (string) $r->input('reason'));

            return back()->with('ok', 'Back to draft as version '.$budget->fresh()->version.'.');
        });
    }

    public function scenario(Request $r, Budget $budget)
    {
        return $this->guard(function () use ($r, $budget) {
            $s = $this->svc->saveScenario($r->user(), $budget, (string) $r->input('name'), (array) $r->input('adj', []));

            return redirect()->route('budgets.show', ['budget' => $budget, 'tab' => 'whatif', 'scenario' => $s->id])->with('ok', 'Scenario saved.');
        });
    }
}
