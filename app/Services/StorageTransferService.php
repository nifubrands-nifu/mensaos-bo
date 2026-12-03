<?php

namespace App\Services;

use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\StorageTransfer;
use App\Models\User;
use App\Services\Concerns\StockDocument;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/** Moving stock between two storages of the same site (kitchen to bar, store to kitchen). Posts at once; the cost travels with the stock; void moves it back. */
class StorageTransferService
{
    use StockDocument;

    /** @param list<array{stock_item_id: mixed, qty: mixed}> $lines */
    public function transfer(User $by, int $siteId, mixed $fromId, mixed $toId, array $lines, ?string $note = null, ?string $idem = null, ?int $requisitionId = null): StorageTransfer
    {
        $this->allow($by, 'stock.transfer', $siteId);
        if ($idem && ($dup = StorageTransfer::where('idem', $idem)->first())) {
            return $dup;
        }
        $from = $this->storageOf($siteId, $fromId, 'from_storage_id');
        $to = $this->storageOf($siteId, $toId, 'to_storage_id');
        $from->id === $to->id && $this->fail('to_storage_id', 'Choose two different storages.');
        $rows = $this->itemRows($lines);
        if ($from->purpose === 'revenue') {
            throw new ApiError($from->name.' is a revenue storage: its stock leaves only by sale, write-off or a return transfer.', 'REVENUE_STORAGE', 422);
        }
        if ($to->purpose === 'revenue' && ! $requisitionId && ! $by->allows('stock.issue_direct')) {
            throw new ApiError('Stock goes to '.$to->name.' (a revenue storage) against an approved requisition. Ask for one, or have someone with the right to issue directly do it.', 'REQUISITION_NEEDED', 403);
        }

        if ($requisitionId) {
            $q = \App\Models\StorageRequisition::find($requisitionId);
            if (! $q || $q->status !== 'approved' || (int) $q->from_storage_id !== $from->id || (int) $q->to_storage_id !== $to->id) {
                throw new ApiError('That requisition is not approved for this transfer.', 'REQUISITION_NEEDED', 422);
            }
            $ok = $q->lines->where('qty_approved', '>', 0)->pluck('qty_approved', 'stock_item_id');
            foreach ($rows as $x) {
                if ($x['qty'] > (float) ($ok[$x['item']->id] ?? 0) + 0.0005) {
                    $this->fail('lines', $x['item']->name.' is more than the requisition approved.');
                }
            }
        }

        return $this->move($by, $siteId, $from, $to, $rows, $note, $idem, 'transfer', null, $requisitionId);
    }

    /**
     * Send stock back: from where it went (a revenue storage, or any storage) to the storage it came from or another cost storage. The quantity is
     * limited to what that transfer sent and has not already been sent back; it travels at its original cost.
     *
     * @param  list<array{stock_item_id: mixed, qty: mixed}>  $lines
     */
    public function returnStock(User $by, StorageTransfer $orig, mixed $toId, array $lines, ?string $note = null): StorageTransfer
    {
        $this->allow($by, 'stock.transfer', $orig->site_id);
        $orig->status === 'posted' && $orig->type === 'transfer' || throw new ApiError('Only a posted transfer can be sent back.', 'BAD_STATE', 409);
        $from = Storage::findOrFail($orig->to_storage_id);
        $to = ($toId === null || $toId === '') ? Storage::findOrFail($orig->from_storage_id) : $this->storageOf($orig->site_id, $toId, 'to_storage_id');
        $to->purpose === 'cost' || $this->fail('to_storage_id', 'Stock is returned to a cost storage.');
        $from->id === $to->id && $this->fail('to_storage_id', 'Choose a different storage.');
        $rows = $this->itemRows($lines);
        $sent = $orig->lines->pluck('qty', 'stock_item_id');
        $back = [];
        foreach (StorageTransfer::where('returns_transfer_id', $orig->id)->where('status', 'posted')->with('lines')->get() as $r) {
            foreach ($r->lines as $l) {
                $back[$l->stock_item_id] = ($back[$l->stock_item_id] ?? 0) + (float) $l->qty;
            }
        }
        foreach ($rows as $x) {
            $left = round((float) ($sent[$x['item']->id] ?? 0) - ($back[$x['item']->id] ?? 0), 3);
            if ($x['qty'] > $left + 0.0005) {
                $this->fail('lines', $x['item']->name.': only '.max(0, $left).' of what that transfer sent can still be sent back.');
            }
        }

        return $this->move($by, $orig->site_id, $from, $to, $rows, $note, null, 'return', $orig->id, null);
    }

    private function move(User $by, int $siteId, Storage $from, Storage $to, array $rows, ?string $note, ?string $idem, string $type, ?int $returnsId, ?int $requisitionId): StorageTransfer
    {

        return DB::transaction(function () use ($by, $siteId, $from, $to, $rows, $note, $idem, $type, $returnsId, $requisitionId) {
            $this->checkOut($by, $from, collect($rows)->mapWithKeys(fn ($x) => [$x['item']->id => $x['qty']])->all());
            $t = StorageTransfer::create(['number' => DocumentNumbers::next('STR', $siteId), 'site_id' => $siteId, 'from_storage_id' => $from->id, 'to_storage_id' => $to->id, 'status' => 'posted', 'type' => $type, 'returns_transfer_id' => $returnsId, 'requisition_id' => $requisitionId, 'idem' => $idem ?: null,
                'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'user_id' => $by->id]);
            $policy = app(ConsumptionPolicyService::class);
            foreach ($rows as $x) {
                $expense = $type === 'transfer' ? $policy->expenseAccountFor($to->id, $x['item']) : null;     // consumed on issue: it leaves stock and is charged to an expense
                if ($expense) {
                    $out = StockLedger::create(['site_id' => $siteId, 'storage_id' => $from->id, 'stock_item_id' => $x['item']->id, 'qty' => -$x['qty'], 'type' => 'issue_expense', 'counter_account_id' => $expense, 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'user_id' => $by->id]);
                } else {
                    $out = StockLedger::create(['site_id' => $siteId, 'storage_id' => $from->id, 'stock_item_id' => $x['item']->id, 'qty' => -$x['qty'], 'type' => 'transfer_out', 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'user_id' => $by->id]);
                    StockLedger::create(['site_id' => $siteId, 'storage_id' => $to->id, 'stock_item_id' => $x['item']->id, 'qty' => $x['qty'], 'unit_cost_cents' => $out->unit_cost_cents, 'type' => 'transfer_in', 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'user_id' => $by->id]);
                }
                $t->lines()->create(['stock_item_id' => $x['item']->id, 'qty' => $x['qty'], 'cost_unit_cents' => $out->unit_cost_cents, 'expensed_account_id' => $expense]);
            }
            Audit::record($type === 'return' ? 'storage_transfer.return' : 'storage_transfer.post', 'storage_transfer', $t->id, null, ['number' => $t->number, 'from' => $from->code, 'to' => $to->code, 'lines' => count($rows)], $note, $siteId);

            return $t;
        });
    }

    public function void(User $by, StorageTransfer $t, string $reason): StorageTransfer
    {
        $this->allow($by, 'stock.transfer', $t->site_id);
        $reason = $this->needReason($reason);

        return DB::transaction(function () use ($by, $t, $reason) {
            $t = StorageTransfer::lockForUpdate()->findOrFail($t->id);
            $t->status === 'posted' || throw new ApiError('This transfer is already voided.', 'BAD_STATE', 409);
            $from = Storage::findOrFail($t->from_storage_id);
            $to = Storage::findOrFail($t->to_storage_id);
            $this->checkOut($by, $to, $t->lines->whereNull('expensed_account_id')->mapWithKeys(fn ($l) => [$l->stock_item_id => $l->qty])->all());
            foreach ($t->lines as $l) {
                $cost = $l->cost_unit_cents === null ? null : (int) round($l->cost_unit_cents);
                if ($l->expensed_account_id) {          // it was expensed on issue: put it back in the source and reverse the charge
                    StockLedger::create(['site_id' => $t->site_id, 'storage_id' => $from->id, 'stock_item_id' => $l->stock_item_id, 'qty' => $l->qty, 'unit_cost_cents' => $cost, 'type' => 'issue_expense', 'counter_account_id' => $l->expensed_account_id, 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'reason' => $reason, 'user_id' => $by->id]);

                    continue;
                }
                StockLedger::create(['site_id' => $t->site_id, 'storage_id' => $to->id, 'stock_item_id' => $l->stock_item_id, 'qty' => -$l->qty, 'type' => 'transfer_out', 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'reason' => $reason, 'user_id' => $by->id]);
                StockLedger::create(['site_id' => $t->site_id, 'storage_id' => $from->id, 'stock_item_id' => $l->stock_item_id, 'qty' => $l->qty, 'unit_cost_cents' => $cost,
                    'type' => 'transfer_in', 'ref_type' => 'storage_transfer', 'ref_id' => $t->id, 'reason' => $reason, 'user_id' => $by->id]);
            }
            $t->update(['status' => 'voided', 'voided_by' => $by->id, 'void_reason' => $reason]);
            Audit::record('storage_transfer.void', 'storage_transfer', $t->id, ['status' => 'posted'], ['status' => 'voided'], $reason, $t->site_id);

            return $t;
        });
    }

    public function recent(User $u, int $limit = 60)
    {
        $ids = $u->siteIds();

        return StorageTransfer::with('lines')->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit($limit)->get();
    }
}
