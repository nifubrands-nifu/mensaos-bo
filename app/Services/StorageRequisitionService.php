<?php

namespace App\Services;

use App\Models\StorageRequisition;
use App\Models\User;
use App\Services\Concerns\StockDocument;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/**
 * A revenue storage (a bar counter, the restaurant) asking a cost storage of the same site for stock. Requested, then approved (possibly for less) or
 * rejected, then issued, which makes the storage transfer. Anyone with the right to issue directly can transfer without one.
 */
class StorageRequisitionService
{
    use StockDocument;

    /** @param list<array{stock_item_id: mixed, qty: mixed}> $lines */
    public function request(User $by, int $siteId, mixed $fromId, mixed $toId, array $lines, ?string $note = null): StorageRequisition
    {
        $this->allow($by, 'stock.requisition', $siteId);
        $from = $this->storageOf($siteId, $fromId, 'from_storage_id');
        $to = $this->storageOf($siteId, $toId, 'to_storage_id');
        $to->purpose === 'revenue' || $this->fail('to_storage_id', 'A requisition asks for stock for a revenue storage. Cost storages are filled by transfer.');
        $from->purpose === 'cost' || $this->fail('from_storage_id', 'Stock is asked from a cost storage.');
        $rows = $this->itemRows($lines);

        return DB::transaction(function () use ($by, $siteId, $from, $to, $rows, $note) {
            $r = StorageRequisition::create(['site_id' => $siteId, 'from_storage_id' => $from->id, 'to_storage_id' => $to->id, 'status' => 'requested', 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $by->id]);
            $r->update(['number' => 'SRQ-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT)]);
            foreach ($rows as $x) {
                $r->lines()->create(['stock_item_id' => $x['item']->id, 'qty_requested' => $x['qty']]);
            }
            Audit::record('storage_requisition.request', 'storage_requisition', $r->id, null, ['number' => $r->number, 'from' => $from->code, 'to' => $to->code, 'lines' => count($rows)], $note, $siteId);

            return $r;
        });
    }

    /**
     * A requisition made directly on a till's kitchen screen: the kitchen (a revenue storage) asks a cost storage for stock, with no Back Office user.
     * The person is named in the note; the Back Office approves and issues it as any other. A repeat of the same key returns the first.
     *
     * @param list<array{stock_item_id: mixed, qty: mixed}> $lines
     */
    public function requestFromTill(int $siteId, mixed $fromId, mixed $toId, array $lines, string $by, string $key): StorageRequisition
    {
        $dup = StorageRequisition::where('site_id', $siteId)->where('note', 'like', '%['.mb_substr($key, 0, 40).']')->first();
        if ($dup) {
            return $dup;
        }
        $from = $this->storageOf($siteId, $fromId, 'from_storage_id');
        $to = $this->storageOf($siteId, $toId, 'to_storage_id');
        $to->purpose === 'revenue' || $this->fail('to_storage_id', 'A requisition asks for stock for a revenue storage. Cost storages are filled by transfer.');
        $from->purpose === 'cost' || $this->fail('from_storage_id', 'Stock is asked from a cost storage.');
        $rows = $this->itemRows($lines);

        return DB::transaction(function () use ($siteId, $from, $to, $rows, $by, $key) {
            $r = StorageRequisition::create(['site_id' => $siteId, 'from_storage_id' => $from->id, 'to_storage_id' => $to->id, 'status' => 'requested', 'note' => mb_substr('Kitchen screen, '.mb_substr(trim($by), 0, 60).' ['.mb_substr($key, 0, 40).']', 0, 255)]);
            $r->update(['number' => 'SRQ-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT)]);
            foreach ($rows as $x) {
                $r->lines()->create(['stock_item_id' => $x['item']->id, 'qty_requested' => $x['qty']]);
            }
            Audit::record('storage_requisition.request', 'storage_requisition', $r->id, null, ['number' => $r->number, 'from' => $from->code, 'to' => $to->code, 'lines' => count($rows), 'by' => $by, 'source' => 'kitchen screen'], null, $siteId);

            return $r;
        });
    }

    /** @param array<int|string, mixed> $approved line id => quantity approved (blank = as asked) */
    public function approve(User $by, StorageRequisition $r, array $approved = [], ?string $reason = null): StorageRequisition
    {
        $this->allow($by, 'stock.requisition', $r->site_id);

        return DB::transaction(function () use ($by, $r, $approved, $reason) {
            $r = StorageRequisition::lockForUpdate()->findOrFail($r->id);
            $r->status === 'requested' || throw new ApiError("A {$r->status} requisition cannot be approved.", 'BAD_STATE', 409);
            $less = false;
            $any = false;
            foreach ($r->lines as $l) {
                $q = $approved[$l->id] ?? '';
                $q = $q === '' || $q === null ? $l->qty_requested : $q;
                if (! is_numeric($q) || (float) $q < 0 || (float) $q > (float) $l->qty_requested + 0.0005) {
                    $this->fail('qty', 'Approved quantities are zero up to the quantity asked for.');
                }
                $q = round((float) $q, 3);
                $less = $less || $q < (float) $l->qty_requested - 0.0005;
                $any = $any || $q > 0;
                $l->update(['qty_approved' => $q]);
            }
            $any || $this->fail('qty', 'Approve at least one line, or reject the requisition.');
            $less && trim((string) $reason) === '' && $this->fail('reason', 'Give a reason for approving less than was asked.');
            $r->update(['status' => 'approved', 'decided_by' => $by->id, 'decided_at' => now(), 'status_reason' => trim((string) $reason) ?: null]);
            Audit::record('storage_requisition.approve', 'storage_requisition', $r->id, ['status' => 'requested'], ['status' => 'approved', 'less' => $less], $reason, $r->site_id);

            return $r;
        });
    }

    /** reject (requested) or cancel (requested or approved, before issue), with a reason. */
    public function close(User $by, StorageRequisition $r, string $action, string $reason): StorageRequisition
    {
        in_array($action, ['reject', 'cancel'], true) || throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        $this->allow($by, 'stock.requisition', $r->site_id);
        $reason = $this->needReason($reason);

        return DB::transaction(function () use ($by, $r, $action, $reason) {
            $r = StorageRequisition::lockForUpdate()->findOrFail($r->id);
            $ok = $action === 'reject' ? ['requested'] : ['requested', 'approved'];
            in_array($r->status, $ok, true) || throw new ApiError("A {$r->status} requisition cannot be {$action}ed.", 'BAD_STATE', 409);
            $to = $action === 'reject' ? 'rejected' : 'cancelled';
            $r->update(['status' => $to, 'status_reason' => $reason, 'decided_by' => $by->id, 'decided_at' => now()]);
            Audit::record("storage_requisition.$action", 'storage_requisition', $r->id, null, ['status' => $to], $reason, $r->site_id);

            return $r;
        });
    }

    /** Make the transfer for what was approved. */
    public function issue(User $by, StorageRequisition $r): StorageRequisition
    {
        $this->allow($by, 'stock.requisition', $r->site_id);
        $this->allow($by, 'stock.transfer', $r->site_id);

        return DB::transaction(function () use ($by, $r) {
            $r = StorageRequisition::lockForUpdate()->findOrFail($r->id);
            $r->status === 'approved' || throw new ApiError("A {$r->status} requisition cannot be issued.", 'BAD_STATE', 409);
            $lines = $r->lines->where('qty_approved', '>', 0)->map(fn ($l) => ['stock_item_id' => $l->stock_item_id, 'qty' => $l->qty_approved])->values()->all();
            $t = app(StorageTransferService::class)->transfer($by, $r->site_id, $r->from_storage_id, $r->to_storage_id, $lines, 'Requisition '.$r->number, null, $r->id);
            $r->update(['status' => 'issued', 'transfer_id' => $t->id]);
            Audit::record('storage_requisition.issue', 'storage_requisition', $r->id, ['status' => 'approved'], ['status' => 'issued', 'transfer' => $t->number], null, $r->site_id);

            return $r;
        });
    }

    public function recent(User $u, int $limit = 80)
    {
        $ids = $u->siteIds();

        return StorageRequisition::with('lines')->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->orderByDesc('id')->limit($limit)->get();
    }
}
