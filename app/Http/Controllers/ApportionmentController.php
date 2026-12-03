<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\DisassemblyTemplate;
use App\Models\ProductionOrder;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\ApportionmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Cutting one item into several: cutting plans, runs from the kitchen into the commissary, yield and cost shares. */
class ApportionmentController extends Controller
{
    use GuardsForm;

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $svc = app(ApportionmentService::class);
        $templates = DisassemblyTemplate::with('lines')->orderByDesc('is_active')->orderBy('name')->get();
        $runs = ProductionOrder::with(['lines', 'waste'])->where('kind', 'apportion')->whereNotNull('template_id')->whereIn('site_id', $sites->pluck('id'))->orderByDesc('id')->limit(40)->get();

        return view('apportion.index', ['sites' => $sites, 'templates' => $templates, 'pick' => $templates->firstWhere('id', (int) $r->query('template')), 'runs' => $runs, 'variance' => $runs->mapWithKeys(fn ($o) => [$o->id => $svc->variance($o)]),
            'stock' => StockItem::where('is_active', true)->where('item_type', '!=', 'service')->orderBy('name')->get(), 'items' => StockItem::pluck('name', 'id'), 'units' => StockItem::pluck('unit', 'id'),
            'storages' => Storage::where('is_active', true)->where('purpose', 'cost')->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'bases' => ApportionmentService::BASES, 'token' => (string) Str::uuid(), 'canPost' => $u->allows('stock.adjust')]);
    }

    public function save(Request $r)
    {
        return $this->guard(function () use ($r) {
            app(ApportionmentService::class)->saveTemplate($r->user(), $r->filled('template_id') ? DisassemblyTemplate::findOrFail((int) $r->input('template_id')) : null, $r->all());

            return back()->with('ok', 'Cutting plan saved.');
        });
    }

    public function toggle(Request $r, DisassemblyTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            app(ApportionmentService::class)->toggleTemplate($r->user(), $template);

            return back()->with('ok', 'Updated.');
        });
    }

    public function run(Request $r, DisassemblyTemplate $template)
    {
        return $this->guard(function () use ($r, $template) {
            $t = trim((string) $r->input('token', ''));
            $o = app(ApportionmentService::class)->runTemplate($r->user(), $template, (int) $r->input('site_id'), $r->input('storage_id'), $r->input('source_storage_id'), $r->input('qty_in'), (array) $r->input('actual', []), $r->input('note'), $t === '' ? null : 'apr:'.mb_substr($t, 0, 70));

            return redirect()->route('apportion.index')->with('ok', 'Posted '.$o->number.'. Yield '.($o->yield_pct === null ? 'n/a' : $o->yield_pct.'%').'.');
        });
    }
}
