<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\ConfigEntry;
use App\Models\Setting;
use App\Models\Site;
use App\Services\RecipeCostingService;
use Illuminate\Http\Request;

/** Recipe costing, selling price analysis, menu engineering and cost alerts. */
class CostingController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly RecipeCostingService $svc) {}

    public function index(Request $r)
    {
        $rows = collect($this->svc->overview($r->input('q')));
        $costed = $rows->filter(fn ($x) => $x['total_cents'] !== null);
        $priced = $costed->filter(fn ($x) => $x['food_cost_pct'] !== null);
        $over = $priced->filter(fn ($x) => $x['food_cost_pct'] > $x['target_pct']);
        $filter = in_array($r->input('f'), ['over', 'noprice', 'incomplete'], true) ? $r->input('f') : null;
        $show = match ($filter) {
            'over' => $over,
            'noprice' => $costed->filter(fn ($x) => $x['food_cost_pct'] === null),
            'incomplete' => $rows->filter(fn ($x) => ! $x['complete']),
            default => $rows,
        };

        return view('costing.index', ['rows' => $show->values(), 'q' => (string) $r->input('q', ''), 'filter' => $filter, 'u' => $r->user(),
            'sum' => ['items' => $rows->count(), 'avg_fc' => $priced->isEmpty() ? null : round($priced->avg('food_cost_pct'), 1), 'over' => $over->count(), 'incomplete' => $rows->filter(fn ($x) => ! $x['complete'])->count(),
                'avg_margin' => $priced->isEmpty() ? null : round($priced->avg('margin_cents'), 2), 'alerts' => collect($this->svc->alerts())->where('alert', true)->count()],
            'basis' => Setting::get('costing_basis') === 'supplier' ? 'supplier' : 'average']);
    }

    public function sheet(Request $r, string $sku)
    {
        $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($sku)])->firstOrFail();
        $sizes = app(\App\Services\RecipeService::class)->sizesOf($item->code) ?: [null];
        $size = $r->filled('size') && in_array($r->input('size'), $sizes, true) ? $r->input('size') : $sizes[0];
        $s = $this->svc->sheet($item->code, $size);
        abort_if(! $s, 404, 'This item has no recipe yet.');
        // price to try: what-if from the page, else the price list
        $try = $r->filled('price') && is_numeric($r->input('price')) ? (float) $r->input('price') : null;
        $what = $try === null ? null : $this->svc->sheet($item->code, $size, null, $try * 100);

        return view('costing.sheet', ['item' => $item, 's' => $s, 'sizes' => $sizes, 'size' => $size, 'what' => $what, 'try' => $try, 'history' => $this->svc->history($item->code, $size), 'u' => $r->user()]);
    }

    public function save(Request $r, string $sku)
    {
        return $this->guard(function () use ($r, $sku) {
            $this->svc->saveSettings($r->user(), $sku, $r->filled('size') ? (string) $r->input('size') : null, $r->only(['portion_g', 'packaging_cents', 'overhead_pct', 'vat_pct', 'target_food_cost_pct', 'note']));

            return back()->with('ok', 'Costing settings saved and the cost recalculated.');
        });
    }

    public function engineering(Request $r)
    {
        $u = $r->user();
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : now()->subDays(29)->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : now()->toDateString();
        $site = $r->filled('site') ? (int) $r->input('site') : null;

        return view('costing.engineering', ['m' => $this->svc->engineering($u, $from, $to, $site), 'from' => $from, 'to' => $to, 'site' => $site, 'sites' => Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get()]);
    }

    public function alerts(Request $r)
    {
        return view('costing.alerts', ['rows' => $this->svc->alerts((int) min(365, max(1, (int) $r->input('days', 30)))), 'days' => (int) min(365, max(1, (int) $r->input('days', 30))), 'u' => $r->user()]);
    }

    public function recalc(Request $r)
    {
        return $this->guard(function () use ($r) {
            abort_unless($r->user()->allows('purchasing.manage'), 403);
            $n = $this->svc->recalc(null, 'manual', 'Recalculated by '.$r->user()->name);

            return back()->with('ok', "Recalculated every menu item; {$n} cost point".($n === 1 ? '' : 's').' recorded.');
        });
    }

    public function basis(Request $r)
    {
        abort_unless($r->user()->allows('purchasing.manage'), 403);
        Setting::put('costing_basis', $r->input('basis') === 'supplier' ? 'supplier' : 'average');
        $n = $this->svc->recalc(null, 'manual', 'Costing basis changed');

        return back()->with('ok', 'Costing basis saved; '.$n.' cost point'.($n === 1 ? '' : 's').' recorded.');
    }
}
