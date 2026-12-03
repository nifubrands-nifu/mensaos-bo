<?php

namespace App\Http\Controllers;

use App\Services\ChartService;
use App\Models\AuditEntry;
use App\Models\PurchaseOrder;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Services\PurchasingService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Suppliers, stock items, purchase orders (with approval and receiving), and stock on hand. */
class PurchasingController extends Controller
{
    public function __construct(private readonly PurchasingService $svc) {}

    private function guard(callable $fn)
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors(['form' => collect($e->errors())->flatten()->first()]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['form' => $e->getMessage()]);
        }
    }

    public function suppliers(Request $r)
    {
        return view('purchasing.suppliers', ['rows' => Supplier::orderBy('name')->get(), 'edit' => $r->filled('edit') ? Supplier::find($r->input('edit')) : null, 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    public function saveSupplier(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveSupplier($r->user(), $r->filled('id') ? Supplier::findOrFail($r->input('id')) : null, $r->all() + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('purchasing.suppliers')->with('ok', 'Supplier saved.');
        });
    }

    public function items(Request $r)
    {
        $rows = StockItem::orderBy('name')->get();
        $leaves = [];
        foreach ($rows as $i) {
            $leaves[(int) $i->stock_group_id][] = ['i' => $i];
        }
        $nodes = \App\Support\TreeRows::build(\App\Models\StockGroup::orderBy('position')->orderBy('name')->get(), $leaves, [], 'No group');

        return view('purchasing.items', ['nodes' => $nodes, 'groups' => $this->groupsFlat(), 'rows' => $rows, 'edit' => $r->filled('edit') ? StockItem::find($r->input('edit')) : null, 'units' => PurchasingService::UNITS, 'canEdit' => $r->user()->allows('purchasing.manage')]);
    }

    /** @return list<array{group: \App\Models\StockGroup, depth: int, path: string}> */
    private function groupsFlat(): array
    {
        return app(\App\Services\ItemMasterService::class)->tree();
    }

    public function saveItem(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->saveStockItem($r->user(), $r->filled('id') ? StockItem::findOrFail($r->input('id')) : null, $r->all() + ['is_active' => $r->boolean('is_active')]);

            return redirect()->route('purchasing.items')->with('ok', 'Stock item saved.');
        });
    }

    public function orders(Request $r)
    {
        $f = \App\Services\OrderListFilter::parse($r->all());
        $q = \App\Services\OrderListFilter::query($f, $r->user()->siteIds())->with(['site', 'supplier', 'lines'])->orderByDesc('id');
        $total = (clone $q)->count();

        return view('purchasing.orders', [
            'rows' => $q->limit(300)->get(), 'total' => $total, 'f' => $f,
            'sites' => Site::visibleTo($r->user())->orderBy('name')->get(),
            'suppliers' => Supplier::orderBy('name')->get(),
            'chips' => \App\Services\OrderListFilter::chips($f, Site::visibleTo($r->user())->pluck('name', 'id')->all(), Supplier::pluck('name', 'id')->all()),
            'canEdit' => $r->user()->allows('purchasing.manage'),
        ]);
    }

    public function form(Request $r, ?PurchaseOrder $order = null)
    {
        if ($order) {
            $this->svc->visible($r->user(), $order);
            abort_unless($order->status === 'draft', 409, 'Only a draft can be edited.');
        }

        return view('purchasing.form', ['po' => $order?->load('lines'), 'sites' => Site::visibleTo($r->user())->orderBy('name')->get(), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(),
            'items' => StockItem::where('is_active', true)->orderBy('name')->get()]);
    }

    public function saveOrder(Request $r, ?PurchaseOrder $order = null)
    {
        return $this->guard(function () use ($r, $order) {
            $lines = array_values(array_map(fn ($l) => (array) $l, (array) $r->input('lines', [])));
            $po = $this->svc->saveOrder($r->user(), $order, (int) $r->input('site_id'), (int) $r->input('supplier_id'), $lines, $r->input('expected_date'), $r->input('notes'));

            return redirect()->route('purchasing.show', $po)->with('ok', 'Saved as a draft.'.($this->svc->warnings ? ' Check the price: '.implode(' ', $this->svc->warnings) : ''));
        });
    }

    public function show(Request $r, PurchaseOrder $order)
    {
        $this->svc->visible($r->user(), $order);
        $order->load(['site', 'supplier', 'lines.item']);
        $history = AuditEntry::where('entity_type', 'purchase_order')->where('entity_id', (string) $order->id)->orderBy('id')->get();
        $receipts = \App\Models\GoodsReceipt::where('purchase_order_id', $order->id)->orderBy('id')->get();

        return view('purchasing.show', ['po' => $order, 'history' => $history, 'receipts' => $receipts, 'key' => (string) Str::uuid(), 'u' => $r->user()]);
    }

    public function act(Request $r, PurchaseOrder $order, string $action)
    {
        return $this->guard(function () use ($r, $order, $action) {
            $this->svc->transition($r->user(), $order, $action, $r->input('reason'));

            return redirect()->route('purchasing.show', $order)->with('ok', 'Done.');
        });
    }

    public function receive(Request $r, PurchaseOrder $order)
    {
        return $this->guard(function () use ($r, $order) {
            $res = $this->svc->receive($r->user(), $order, (string) $r->input('key'), (array) $r->input('qty', []), $r->input('reference'), $r->input('notes'), (array) $r->input('batch', []));

            return redirect()->route('purchasing.show', $order)->with('ok', $res['replayed'] ? 'That delivery was already recorded; nothing was added twice.' : 'Goods received into stock.');
        });
    }

    public function stock(Request $r)
    {
        $sites = Site::visibleTo($r->user())->orderBy('name')->get();
        $siteId = (int) $r->input('site', $sites->first()?->id);
        $rows = $siteId && $sites->contains('id', $siteId) ? $this->svc->onHand($r->user(), $siteId) : [];
        $moves = $rows ? StockLedger::where('site_id', $siteId)->orderByDesc('id')->limit(40)->get() : collect();

        $leaves = [];
        foreach ($rows as $row) {
            $leaves[$row['group_id']][] = $row + ['low_flag' => $row['low'] ? 1 : 0];
        }
        $nodes = \App\Support\TreeRows::build(\App\Models\StockGroup::orderBy('position')->orderBy('name')->get(), $leaves, ['value_cents', 'low_flag'], 'No group');

        return view('purchasing.stock', ['nodes' => $nodes, 'sites' => $sites, 'siteId' => $siteId, 'rows' => $rows, 'moves' => $moves, 'names' => StockItem::pluck('name', 'id'), 'canAdjust' => $r->user()->allows('stock.adjust')]);
    }

    public function move(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->move($r->user(), (int) $r->input('site'), (int) $r->input('stock_item_id'), (string) $r->input('type'), $r->input('qty', ''), (string) $r->input('reason'));

            return redirect()->route('purchasing.stock', ['site' => (int) $r->input('site')])->with('ok', 'Recorded.');
        });
    }

    public function adjustmentItems()
    {
        return view('purchasing.adjitems', ['rows' => \App\Models\PurchaseAdjustmentItem::orderBy('name')->get(), 'accounts' => \App\Support\ChartDefaults::ACCOUNTS ?? []]);
    }

    public function saveAdjustmentItem(Request $r)
    {
        $in = $r->validate([
            'id' => ['nullable', 'integer'], 'code' => ['required', 'string', 'max:40'], 'name' => ['required', 'string', 'max:80'],
            'category' => ['required', 'in:'.implode(',', array_keys(\App\Models\PurchaseAdjustmentItem::CATEGORIES))], 'treatment' => ['required', 'in:inventory,expense'],
            'account_key' => ['nullable', 'string', 'max:40'], 'is_active' => ['nullable'],
        ]);
        if ($in['treatment'] === 'expense') {
            try {
                ChartService::byKey((string) ($in['account_key'] ?? ''));
            } catch (\Throwable) {
                return back()->withInput()->withErrors(['form' => 'An adjustment booked as an expense needs a valid account key (for example expenses_general or price_variance).']);
            }
        }
        $row = ['code' => strtoupper(trim($in['code'])), 'name' => trim($in['name']), 'category' => $in['category'], 'treatment' => $in['treatment'], 'account_key' => $in['treatment'] === 'expense' ? $in['account_key'] : null, 'is_active' => $r->boolean('is_active')];
        if (\App\Models\PurchaseAdjustmentItem::where('code', $row['code'])->when($in['id'] ?? null, fn ($q, $id) => $q->where('id', '!=', $id))->exists()) {
            return back()->withInput()->withErrors(['form' => 'That code is already used.']);
        }
        ($in['id'] ?? null) ? \App\Models\PurchaseAdjustmentItem::findOrFail($in['id'])->update($row) : \App\Models\PurchaseAdjustmentItem::create($row);

        return back()->with('ok', 'Saved.');
    }
}
