<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Site;
use App\Models\StockTakeRule;
use App\Models\Storage;
use App\Models\User;
use App\Services\StockTakePlanService;
use Illuminate\Http\Request;

/** Stock taking is set up here before the stock app can start a count: shifts, how many counts in each, and who is responsible. */
class StockTakePlanController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly StockTakePlanService $plan) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $rules = StockTakeRule::with('users:id,name')->whereIn('site_id', $sites->pluck('id'))->orderBy('site_id')->orderBy('starts_at')->get();
        $edit = $r->filled('edit') ? $rules->firstWhere('id', (int) $r->input('edit')) : null;
        $site = $edit?->site_id ?? (int) $r->input('site', $sites->first()?->id);
        $people = User::where('is_active', true)->orderBy('name')->get()->filter(fn (User $p) => $p->allows('stock.adjust') && $p->canSeeSite($site))->values();

        return view('stocktake.plan', ['sites' => $sites, 'rules' => $rules, 'edit' => $edit, 'site' => $site, 'people' => $people, 'siteNames' => $sites->pluck('name', 'id'),
            'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'today' => collect($this->plan->compliance($u))->keyBy('id'),
            'days' => [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun']]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            $rule = $r->filled('id') ? StockTakeRule::findOrFail($r->input('id')) : null;
            $this->plan->save($r->user(), $rule, $r->all() + ['is_active' => $rule ? $rule->is_active : true]);

            return redirect()->route('stocktake.plan', ['site' => $r->input('site_id')])->with('ok', 'Stock take shift saved.');
        });
    }

    public function toggle(Request $r, StockTakeRule $rule)
    {
        return $this->guard(function () use ($r, $rule) {
            $this->plan->setActive($r->user(), $rule, ! $rule->is_active);

            return back()->with('ok', $rule->is_active ? 'Switched on.' : 'Switched off.');
        });
    }

    public function destroy(Request $r, StockTakeRule $rule)
    {
        return $this->guard(function () use ($r, $rule) {
            $this->plan->delete($r->user(), $rule);

            return redirect()->route('stocktake.plan')->with('ok', 'Shift deleted.');
        });
    }
}
