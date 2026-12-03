<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AllocationRule;
use App\Models\GlAccount;
use App\Models\Site;
use App\Services\CentreService;
use Illuminate\Http\Request;

/** Overhead allocation rules for cost and profit centres. */
class CentreController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly CentreService $svc) {}

    public function index(Request $r)
    {
        $targets = [];
        foreach (array_keys(CentreService::COLUMNS) as $col) {
            $targets[$col] = CentreService::targets($col);
        }
        $period = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $r->query('period')) ? $r->query('period') : now()->subMonthNoOverflow()->format('Y-m');
        $edit = $r->filled('edit') ? AllocationRule::find((int) $r->query('edit')) : null;
        $rules = AllocationRule::orderBy('name')->get();
        $names = GlAccount::pluck('name', 'id');
        $res = \DB::table('allocation_results')->where('period', $period)->selectRaw('allocation_rule_id, sum(amount_cents) as a')->groupBy('allocation_rule_id')->pluck('a', 'allocation_rule_id');

        return view('centres.index', ['rules' => $rules, 'edit' => $edit, 'targets' => $targets, 'cols' => CentreService::COLUMNS, 'bases' => CentreService::BASES, 'accounts' => GlAccount::where('type', 'expense')->where('is_active', true)->orderBy('code')->get(), 'acctNames' => $names,
            'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'period' => $period, 'done' => $res, 'pools' => $rules->mapWithKeys(fn ($x) => [$x->id => $this->svc->pool($x, $period.'-01', date('Y-m-t', strtotime($period.'-01')))])]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->svc->saveRule($r->user(), $r->filled('id') ? AllocationRule::findOrFail((int) $r->input('id')) : null, $r->only(['name', 'target_col', 'basis', 'source_account_ids', 'weights', 'site_id']) + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('centres.index')->with('ok', 'Saved '.$x->name.'.');
        });
    }

    public function run(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = $this->svc->run($r->user(), (string) $r->input('period'));

            return redirect()->route('centres.index', ['period' => $r->input('period')])->with('ok', number_format($x['allocated'] / 100, 2).' shared out by '.$x['rules'].' rule(s); '.number_format($x['unallocated'] / 100, 2).' could not be shared (no targets with a basis value).');
        });
    }
}
