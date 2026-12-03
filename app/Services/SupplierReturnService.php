<?php

namespace App\Services;

use App\Models\StockLedger;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use App\Services\Concerns\StockDocument;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/** Goods sent back to a supplier: draft, post (stock leaves at its average cost, the credit is fixed), void (stock returns at that cost) or cancel a draft. */
class SupplierReturnService
{
    use StockDocument;

    /** @param list<array{stock_item_id: mixed, qty: mixed, credit_price: mixed}> $lines */
    public function save(User $by, ?SupplierReturn $r, int $siteId, int $supplierId, mixed $storageId, mixed $poId, string $reason, array $lines): SupplierReturn
    {
        $this->allow($by, 'purchasing.manage', $siteId);
        $sup = Supplier::find($supplierId) ?? $this->fail('supplier_id', 'Choose a supplier.');
        $st = $this->storageOf($siteId, $storageId);
        $reason = $this->needReason($reason);
        $po = ($poId === null || $poId === '') ? null : (int) $poId;
        if ($po && ! DB::table('purchase_orders')->where('id', $po)->where('supplier_id', $sup->id)->where('site_id', $siteId)->exists()) {
            $this->fail('purchase_order_id', 'That order is not this supplier\'s at this site.');
        }
        $rows = $this->itemRows($lines);

        return DB::transaction(function () use ($by, $r, $siteId, $sup, $st, $po, $reason, $rows) {
            if ($r) {
                $r = SupplierReturn::lockForUpdate()->findOrFail($r->id);
                $this->allow($by, 'purchasing.manage', $r->site_id);
                $r->status === 'draft' || throw new ApiError('Only a draft can be edited.', 'BAD_STATE', 409);
                $r->update(['site_id' => $siteId, 'supplier_id' => $sup->id, 'storage_id' => $st->id, 'purchase_order_id' => $po, 'reason' => $reason]);
                $r->lines()->delete();
            } else {
                $r = SupplierReturn::create(['number' => DocumentNumbers::next('RTS', $siteId), 'site_id' => $siteId, 'supplier_id' => $sup->id, 'storage_id' => $st->id, 'purchase_order_id' => $po, 'status' => 'draft', 'reason' => $reason, 'created_by' => $by->id]);
            }
            foreach ($rows as $x) {
                $p = $x['row']['credit_price'] ?? '';
                if ($p === '' || $p === null) {
                    $c = CostingService::unitCost($st->id, $x['item']->id);
                    $credit = (int) round($c ?? 0);
                } elseif (! is_numeric($p) || (float) $p < 0 || (float) $p > 100000000) {
                    $this->fail('lines', "{$x['item']->name}: enter the credit price (zero or more).");
                } else {
                    $credit = (int) round((float) $p * 100);
                }
                $r->lines()->create(['stock_item_id' => $x['item']->id, 'qty' => $x['qty'], 'credit_unit_cents' => $credit]);
            }
            Audit::record($r->wasRecentlyCreated ? 'return.create' : 'return.update', 'supplier_return', $r->id, null, ['number' => $r->number, 'lines' => count($rows)], null, $siteId);

            return $r->load('lines');
        });
    }

    /** post | cancel | void */
    public function act(User $by, SupplierReturn $r, string $action, ?string $reason = null, ?string $creditNote = null): SupplierReturn
    {
        in_array($action, ['post', 'cancel', 'void'], true) || throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        $this->allow($by, 'purchasing.manage', $r->site_id);
        $action === 'post' || $reason = $this->needReason($reason);
        $action !== 'cancel' && $this->allow($by, 'stock.adjust');

        return DB::transaction(function () use ($by, $r, $action, $reason, $creditNote) {
            $r = SupplierReturn::lockForUpdate()->findOrFail($r->id);
            $from = ['post' => 'draft', 'cancel' => 'draft', 'void' => 'posted'][$action];
            if ($r->status !== $from) {
                throw new ApiError("A {$r->status} return cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            $st = \App\Models\Storage::findOrFail($r->storage_id);
            $lines = $r->lines;
            if ($action === 'post') {
                $this->secondPerson($by, $r->created_by, 'return');
                $need = $lines->mapWithKeys(fn ($l) => [$l->stock_item_id => $l->qty])->all();
                $this->checkOut($by, $st, $need);
                $credit = 0;
                foreach ($lines as $l) {
                    $row = StockLedger::create(['site_id' => $r->site_id, 'storage_id' => $st->id, 'stock_item_id' => $l->stock_item_id, 'qty' => -$l->qty, 'type' => 'return_out', 'ref_type' => 'supplier_return', 'ref_id' => $r->id, 'reason' => $r->reason, 'user_id' => $by->id]);
                    $l->update(['cost_unit_cents' => $row->unit_cost_cents]);
                    $credit += (int) round($l->qty * $l->credit_unit_cents);
                }
                $r->update(['status' => 'posted', 'credit_cents' => $credit, 'posted_by' => $by->id, 'posted_at' => now(), 'credit_note_no' => $creditNote ? mb_substr(trim($creditNote), 0, 60) : null]);
            } elseif ($action === 'void') {
                foreach ($lines as $l) {
                    StockLedger::create(['site_id' => $r->site_id, 'storage_id' => $st->id, 'stock_item_id' => $l->stock_item_id, 'qty' => $l->qty, 'unit_cost_cents' => $l->cost_unit_cents === null ? null : (int) round($l->cost_unit_cents),
                        'type' => 'return_void', 'ref_type' => 'supplier_return', 'ref_id' => $r->id, 'reason' => $reason, 'user_id' => $by->id]);
                }
                $r->update(['status' => 'voided', 'status_reason' => $reason]);
            } else {
                $r->update(['status' => 'cancelled', 'status_reason' => $reason]);
            }
            Audit::record("return.$action", 'supplier_return', $r->id, ['status' => $from], ['status' => $r->status, 'credit_cents' => $r->credit_cents], $reason, $r->site_id);

            return $r;
        });
    }
}
