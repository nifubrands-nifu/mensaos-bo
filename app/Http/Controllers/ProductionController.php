<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\ProductionOrder;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\ProductionService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Production, cooking, apportion (butchery) and substitution documents. */
class ProductionController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ProductionService $svc) {}

    private function done(string $msg, callable $fn)
    {
        return $this->guard(function () use ($msg, $fn) {
            $fn();

            return back()->with('ok', $msg);
        });
    }

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $site = $r->filled('site') ? (int) $r->input('site') : null;

        return view('production.index', ['sites' => $sites, 'siteId' => $site, 'docs' => $this->svc->recent($u, $site), 'stock' => StockItem::where('is_active', true)->where('item_type', '!=', 'service')->orderBy('name')->get(),
            'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'items' => StockItem::pluck('name', 'id'), 'canPost' => $u->allows('stock.adjust'), 'token' => (string) Str::uuid()]);
    }

    public function produce(Request $r)
    {
        return $this->done('Production posted.', fn () => $this->svc->produce($r->user(), (int) $r->input('site_id'), $r->input('storage_id'), StockItem::findOrFail((int) $r->input('stock_item_id')), $r->input('qty'), $r->input('note'), $this->idem($r), $r->input('source_storage_id')));
    }

    public function convert(Request $r)
    {
        $kind = $r->input('kind') === 'cooking' ? 'cooking' : 'apportion';

        return $this->done(($kind === 'cooking' ? 'Cooking' : 'Apportion').' posted.', fn () => $this->svc->convert($r->user(), $kind, (int) $r->input('site_id'), $r->input('storage_id'), StockItem::findOrFail((int) $r->input('from_item_id')), $r->input('qty_in'),
            array_values((array) $r->input('out', [])), $r->input('basis') === 'share' ? 'share' : 'weight', $r->input('note'), $this->idem($r)));
    }

    public function void(Request $r, ProductionOrder $order)
    {
        return $this->done('Document voided.', fn () => $this->svc->void($r->user(), $order, (string) $r->input('reason', '')));
    }

    public function substitute(Request $r)
    {
        return $this->done('Substitution recorded.', fn () => $this->svc->substitute($r->user(), (int) $r->input('site_id'), $r->input('storage_id'), StockItem::findOrFail((int) $r->input('original_item_id')), StockItem::findOrFail((int) $r->input('substitute_item_id')),
            $r->input('original_qty'), $r->input('substitute_qty'), (string) $r->input('reason', '')));
    }

    private function idem(Request $r): ?string
    {
        $t = trim((string) $r->input('token', ''));

        return $t === '' ? null : 'prd:'.mb_substr($t, 0, 70);
    }
}
