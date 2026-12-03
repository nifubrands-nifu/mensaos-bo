<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\ProdBatch;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Services\ProdBatchService;
use Illuminate\Http\Request;

/** Production orders: batches with requisitions, work in progress, labour, overheads, losses, actual cost and transfers. */
class ProdBatchController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly ProdBatchService $svc) {}

    private function act(Request $r, ProdBatch $batch, string $msg, callable $fn)
    {
        return $this->guard(function () use ($r, $batch, $msg, $fn) {
            abort_unless($r->user()->canSeeSite($batch->site_id), 403);
            $fn($r->user(), $batch);

            return back()->with('ok', $msg);
        });
    }

    public function index(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        $site = $r->filled('site') && $u->canSeeSite((int) $r->input('site')) ? (int) $r->input('site') : null;
        $status = in_array($r->input('status'), ['planned', 'requisitioned', 'in_progress', 'completed', 'cancelled'], true) ? $r->input('status') : null;
        $batches = ProdBatch::query()->when($u->siteIds() !== null, fn ($q) => $q->whereIn('site_id', $u->siteIds()))->when($site, fn ($q) => $q->where('site_id', $site))->when($status, fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(200)->get();
        $semis = StockItem::where('item_type', 'semi_finished')->where('is_active', true)->orderBy('name')->get()->filter(fn ($i) => app(\App\Services\RecipeService::class)->versionOn('stock:'.$i->id)?->yield_qty);

        return view('production.batches', ['batches' => $batches, 'sites' => $sites, 'site' => $site, 'status' => $status, 'items' => StockItem::pluck('name', 'id'), 'semis' => $semis->values(),
            'storages' => Storage::where('is_active', true)->where('purpose', 'cost')->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'wip' => $this->svc->wip($u, $site), 'rates' => ProdBatchService::rates(),
            'canMake' => $u->allows('stock.adjust'), 'canRates' => $u->allows('purchasing.manage'), 'siteNames' => Site::pluck('name', 'id')]);
    }

    public function show(Request $r, ProdBatch $batch)
    {
        $u = $r->user();
        abort_unless($u->canSeeSite($batch->site_id), 403);
        $items = StockItem::pluck('name', 'id');
        $units = StockItem::pluck('unit', 'id');
        $storages = Storage::where('is_active', true)->where('purpose', 'cost')->whereIn('site_id', Site::visibleTo($u)->pluck('id'))->orderBy('name')->get();

        return view('production.batch', ['b' => $batch->load(['lines', 'labour', 'overheads', 'waste', 'transfers']), 'items' => $items, 'units' => $units, 'storages' => $storages, 'allStock' => StockItem::where('is_active', true)->where('item_type', '!=', 'service')->orderBy('name')->get(),
            'people' => Employee::orderBy('display_name')->get(['id', 'display_name']), 'storageNames' => Storage::pluck('name', 'id'), 'rates' => ProdBatchService::rates(), 'canMake' => $u->allows('stock.adjust'), 'siteName' => Site::find($batch->site_id)?->name]);
    }

    public function wip(Request $r)
    {
        $u = $r->user();
        $site = $r->filled('site') && $u->canSeeSite((int) $r->input('site')) ? (int) $r->input('site') : null;

        return view('production.wip', ['w' => $this->svc->wip($u, $site), 'items' => StockItem::pluck('name', 'id'), 'sites' => Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get(), 'site' => $site]);
    }

    public function costs(Request $r)
    {
        $u = $r->user();
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : now()->subDays(29)->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : now()->toDateString();
        $site = $r->filled('site') && $u->canSeeSite((int) $r->input('site')) ? (int) $r->input('site') : null;

        return view('production.costs', ['rows' => $this->svc->costReport($u, $from, $to, $site), 'from' => $from, 'to' => $to, 'site' => $site, 'sites' => Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get()]);
    }

    public function create(Request $r)
    {
        return $this->guard(function () use ($r) {
            $b = $this->svc->create($r->user(), (int) $r->input('site_id'), $r->input('storage_id'), $r->input('target_storage_id'), StockItem::findOrFail((int) $r->input('stock_item_id')), $r->input('planned_qty'), $r->input('planned_for'), $r->input('note'));

            return redirect()->route('batches.show', $b)->with('ok', 'Production order '.$b->number.' planned.');
        });
    }

    public function issue(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Ingredients issued to the batch.', fn ($u, $b) => $this->svc->issue($u, $b, array_filter((array) $r->input('qty', []), fn ($v) => $v !== null && $v !== '')));
    }

    public function addLine(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Ingredient added. Issue it to take it from stock.', fn ($u, $b) => $this->svc->addLine($u, $b, StockItem::findOrFail((int) $r->input('stock_item_id')), $r->input('qty')));
    }

    public function returnLine(Request $r, ProdBatch $batch, int $line)
    {
        return $this->act($r, $batch, 'Returned to stock.', fn ($u, $b) => $this->svc->returnUnused($u, $b, $line, $r->input('qty')));
    }

    public function start(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Batch started.', fn ($u, $b) => $this->svc->start($u, $b));
    }

    public function labour(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Labour recorded.', fn ($u, $b) => $this->svc->addLabour($u, $b, $r->input('employee_id'), $r->input('name'), $r->input('minutes'), $r->input('rate')));
    }

    public function overhead(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Overhead recorded.', fn ($u, $b) => $this->svc->addOverhead($u, $b, (string) $r->input('label'), $r->input('amount')));
    }

    public function waste(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Loss recorded.', fn ($u, $b) => $this->svc->addWaste($u, $b, $r->input('line_id'), $r->input('qty'), (string) $r->input('stage'), (string) $r->input('reason')));
    }

    public function complete(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Batch completed and the finished goods are in stock at their actual cost.', fn ($u, $b) => $this->svc->complete($u, $b, $r->input('actual_qty'), $r->input('note')));
    }

    public function cancel(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Batch cancelled and unused ingredients returned.', fn ($u, $b) => $this->svc->cancel($u, $b, (string) $r->input('reason')));
    }

    public function transfer(Request $r, ProdBatch $batch)
    {
        return $this->act($r, $batch, 'Transferred.', fn ($u, $b) => $this->svc->transfer($u, $b, $r->input('to_storage_id'), $r->input('qty'), $r->input('note')));
    }

    public function rates(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveRates($r->user(), $r->only(['labour', 'overhead_pct', 'overhead_per_hour', 'tolerance']));

            return back()->with('ok', 'Standing rates saved.');
        });
    }
}
