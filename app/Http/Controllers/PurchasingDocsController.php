<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\CostCorrection;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\Site;
use App\Models\StockItem;
use App\Models\Storage;
use App\Models\StorageTransfer;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\WriteOff;
use App\Services\CostReconcileService;
use App\Services\LandedCostService;
use App\Services\StorageTransferService;
use App\Services\SupplierReturnService;
use App\Services\SupplierStatementService;
use App\Services\WriteOffService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Returns to suppliers, write-offs, transfers between storages, landed costs, supplier statements and cost corrections. */
class PurchasingDocsController extends Controller
{
    use GuardsForm;

    private function done(string $msg, callable $fn)
    {
        return $this->guard(function () use ($msg, $fn) {
            $r = $fn();

            return ($r instanceof \Symfony\Component\HttpFoundation\Response ? $r : back())->with('ok', $msg);
        });
    }

    private function common(Request $r): array
    {
        $sites = Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get();

        return ['sites' => $sites, 'storages' => Storage::where('is_active', true)->whereIn('site_id', $sites->pluck('id'))->orderBy('name')->get(), 'stock' => StockItem::where('is_active', true)->where('item_type', '!=', 'service')->orderBy('name')->get(),
            'items' => StockItem::pluck('name', 'id'), 'siteNames' => Site::pluck('name', 'id'), 'token' => (string) Str::uuid()];
    }

    private function visible(Request $r, int $siteId): void
    {
        abort_unless($r->user()->canSeeSite($siteId), 403);
    }

    private function lines(Request $r): array
    {
        return array_values(array_map(fn ($l) => (array) $l, (array) $r->input('lines', [])));
    }

    // ---- returns
    public function returns(Request $r)
    {
        $ids = $r->user()->siteIds();

        return view('docs.returns', $this->common($r) + ['rows' => SupplierReturn::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit(100)->get(), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(),
            'supplierNames' => Supplier::pluck('name', 'id'), 'can' => $r->user()->allows('purchasing.manage'), 'ret' => null]);
    }

    public function returnShow(Request $r, SupplierReturn $ret)
    {
        $this->visible($r, $ret->site_id);

        return view('docs.return', $this->common($r) + ['ret' => $ret->load('lines'), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'supplierName' => Supplier::whereKey($ret->supplier_id)->value('name'), 'can' => $r->user()->allows('purchasing.manage'), 'canPost' => $r->user()->allows('stock.adjust')]);
    }

    public function returnSave(Request $r, ?SupplierReturn $ret = null)
    {
        return $this->guard(function () use ($r, $ret) {
            $x = app(SupplierReturnService::class)->save($r->user(), $ret, (int) $r->input('site_id', $ret?->site_id), (int) $r->input('supplier_id'), $r->input('storage_id'), $r->input('purchase_order_id'), (string) $r->input('reason', ''), $this->lines($r));

            return redirect()->route('docs.returns.show', $x)->with('ok', 'Saved as a draft.');
        });
    }

    public function returnAct(Request $r, SupplierReturn $ret, string $action)
    {
        return $this->done('Done.', fn () => app(SupplierReturnService::class)->act($r->user(), $ret, $action, $r->input('reason'), $r->input('credit_note_no')));
    }

    // ---- write-offs
    public function writeoffs(Request $r)
    {
        $ids = $r->user()->siteIds();

        return view('docs.writeoffs', $this->common($r) + ['rows' => WriteOff::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit(100)->get(), 'can' => $r->user()->allows('stock.adjust'), 'wo' => null, 'reasons' => WriteOffService::REASONS]);
    }

    public function writeoffShow(Request $r, WriteOff $wo)
    {
        $this->visible($r, $wo->site_id);

        return view('docs.writeoff', $this->common($r) + ['wo' => $wo->load('lines'), 'can' => $r->user()->allows('stock.adjust'), 'reasons' => WriteOffService::REASONS]);
    }

    public function writeoffSave(Request $r, ?WriteOff $wo = null)
    {
        return $this->guard(function () use ($r, $wo) {
            $x = app(WriteOffService::class)->save($r->user(), $wo, (int) $r->input('site_id', $wo?->site_id), $r->input('storage_id'), (string) $r->input('reason_code', ''), $r->input('note'), $this->lines($r));

            return redirect()->route('docs.writeoffs.show', $x)->with('ok', 'Saved as a draft.');
        });
    }

    public function writeoffAct(Request $r, WriteOff $wo, string $action)
    {
        return $this->done('Done.', fn () => app(WriteOffService::class)->act($r->user(), $wo, $action, $r->input('reason')));
    }

    // ---- storage transfers
    public function storageTransfers(Request $r)
    {
        return view('docs.storage_transfers', $this->common($r) + ['rows' => app(StorageTransferService::class)->recent($r->user()), 'can' => $r->user()->allows('stock.transfer'), 'storageNames' => Storage::pluck('name', 'id')]);
    }

    public function storageTransferPost(Request $r)
    {
        return $this->done('Transfer posted.', fn () => app(StorageTransferService::class)->transfer($r->user(), (int) $r->input('site_id'), $r->input('from_storage_id'), $r->input('to_storage_id'), $this->lines($r), $r->input('note'), $r->filled('token') ? 'str:'.mb_substr((string) $r->input('token'), 0, 70) : null));
    }

    public function storageTransferReturn(Request $r, StorageTransfer $transfer)
    {
        $this->visible($r, $transfer->site_id);

        return $this->done('Stock sent back.', fn () => app(StorageTransferService::class)->returnStock($r->user(), $transfer, $r->input('to_storage_id'), array_values(array_filter($this->lines($r), fn ($l) => ($l['qty'] ?? '') !== '')), $r->input('note')));
    }

    public function storageTransferVoid(Request $r, StorageTransfer $transfer)
    {
        return $this->done('Transfer voided.', fn () => app(StorageTransferService::class)->void($r->user(), $transfer, (string) $r->input('reason', '')));
    }

    // ---- landed costs
    public function landed(Request $r)
    {
        $ids = $r->user()->siteIds();
        $receipts = GoodsReceipt::when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit(60)->get();
        $rc = $r->filled('receipt') ? $receipts->firstWhere('id', (int) $r->input('receipt')) ?? GoodsReceipt::find((int) $r->input('receipt')) : null;
        $rc && $this->visible($r, $rc->site_id);

        return view('docs.landed', ['receipts' => $receipts, 'rc' => $rc, 'costs' => $rc ? LandedCost::with('lines')->where('goods_receipt_id', $rc->id)->orderByDesc('id')->get() : collect(), 'bases' => LandedCostService::BASES, 'can' => $r->user()->allows('purchasing.manage'),
            'po' => $rc ? \App\Models\PurchaseOrder::find($rc->purchase_order_id) : null, 'rcLines' => $rc ? \Illuminate\Support\Facades\DB::table('goods_receipt_lines')->where('goods_receipt_id', $rc->id)->get() : collect(), 'items' => StockItem::pluck('name', 'id')]);
    }

    public function landedAdd(Request $r)
    {
        return $this->done('Landed cost added.', fn () => app(LandedCostService::class)->add($r->user(), GoodsReceipt::findOrFail((int) $r->input('receipt')), (string) $r->input('label', ''), $r->input('amount'), (string) $r->input('basis', ''), $r->input('note')));
    }

    public function landedVoid(Request $r, LandedCost $cost)
    {
        return $this->done('Landed cost voided.', fn () => app(LandedCostService::class)->void($r->user(), $cost, (string) $r->input('reason', '')));
    }

    // ---- statements
    public function statement(Request $r)
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('from')) ? $r->input('from') : now()->startOfMonth()->toDateString();
        $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $r->input('to')) ? $r->input('to') : now()->toDateString();
        $sup = $r->filled('supplier') ? Supplier::find((int) $r->input('supplier')) : null;
        $svc = app(SupplierStatementService::class);
        $st = $sup ? $svc->statement($r->user(), $sup, $from, $to) : null;
        if ($sup && $r->boolean('csv')) {
            return response($svc->csv($st, $sup), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="statement-'.Str::slug($sup->name).'.csv"']);
        }

        return view('docs.statement', ['suppliers' => Supplier::orderBy('name')->get(), 'sup' => $sup, 'st' => $st, 'from' => $from, 'to' => $to]);
    }

    // ---- cost corrections
    public function corrections(Request $r)
    {
        $svc = app(CostReconcileService::class);

        return view('docs.corrections', ['pending' => $svc->pending($r->user()), 'history' => $svc->history($r->user()), 'items' => StockItem::pluck('name', 'id'), 'canRun' => $r->user()->allows('purchasing.approve'), 'siteNames' => Site::pluck('name', 'id')]);
    }

    public function correctionsRun(Request $r)
    {
        return $this->guard(function () use ($r) {
            $x = app(CostReconcileService::class)->run($r->user());

            return back()->with('ok', "{$x['corrected']} movement(s) corrected, cost of sales ".($x['delta_cents'] >= 0 ? '+' : '').number_format($x['delta_cents'] / 100, 2).". {$x['waiting']} still waiting for a real cost.");
        });
    }
}
