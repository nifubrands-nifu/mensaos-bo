<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Site;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\StockTransfer;
use App\Models\StockTransferLine;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Stock counts (a snapshot, the counting, a second person's approval, then the variances posted to the ledger) and transfers between sites
 * (stock leaves the sender when sent and joins the receiver when received; any shortfall is recorded, never hidden). Everything lands in the
 * append-only stock ledger and the audit log.
 */
class StockControlService
{
    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function site(User $u, int $siteId): Site
    {
        $s = Site::find($siteId);
        if (! $s || ! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }

        return $s;
    }

    public function onHandOf(int $siteId, int $itemId): float
    {
        return round((float) StockLedger::where('site_id', $siteId)->where('stock_item_id', $itemId)->sum('qty'), 3);
    }

    // ---- counts ------------------------------------------------------------------------------------------------------------------

    /** Quantity a count compares with: the storage's balance when the count is for one storage, else the whole site. */
    private function expectedFor(int $siteId, ?int $storageId, int $itemId): float
    {
        return $storageId ? CostingService::qty($storageId, $itemId) : $this->onHandOf($siteId, $itemId);
    }

    /** @param int|string|null $storageId a storage of the site to count on its own; blank counts the whole site */
    public function startCount(User $by, int $siteId, ?string $notes, int|string|null $storageId = null, ?int $ruleId = null, ?string $takeDate = null): StockCount
    {
        $this->need($by, 'stock.adjust');
        $this->site($by, $siteId);
        $storage = ($storageId === null || $storageId === '') ? null : \App\Models\Storage::where('id', (int) $storageId)->where('site_id', $siteId)->where('is_active', true)->first();
        if (($storageId !== null && $storageId !== '') && ! $storage) {
            $this->fail('storage_id', 'Choose one of this site\'s active storages.');
        }

        return DB::transaction(function () use ($by, $siteId, $notes, $storage, $ruleId, $takeDate) {
            // A planned take (several per shift) only waits for an open count to be finished, not for earlier ones to be approved.
            if (StockCount::where('site_id', $siteId)->whereIn('status', $ruleId ? ['open'] : ['open', 'submitted'])->lockForUpdate()->exists()) {
                throw new ApiError('Finish or cancel the count already in progress at this site first.', 'COUNT_IN_PROGRESS', 409);
            }
            $items = StockItem::where('is_active', true)->orderBy('name')->get();
            if ($items->isEmpty()) {
                $this->fail('site', 'There are no stock items to count.');
            }
            $c = StockCount::create(['site_id' => $siteId, 'storage_id' => $storage?->id, 'status' => 'open', 'notes' => $notes ? mb_substr(trim($notes), 0, 255) : null, 'created_by' => $by->id, 'stock_take_rule_id' => $ruleId, 'take_date' => $takeDate]);
            $c->update(['number' => 'CNT-'.str_pad((string) $c->id, 5, '0', STR_PAD_LEFT)]);
            foreach ($items as $i) {
                StockCountLine::create(['stock_count_id' => $c->id, 'stock_item_id' => $i->id, 'expected_qty' => $this->expectedFor($siteId, $storage?->id, $i->id)]);
            }
            Audit::record('count.start', 'stock_count', $c->id, null, ['number' => $c->number, 'items' => $items->count()], null, $siteId);

            return $c;
        });
    }

    /** @param array<int|string, mixed> $counted line id => counted quantity (blank = not counted) */
    public function saveCounts(User $by, StockCount $c, array $counted): StockCount
    {
        $this->need($by, 'stock.adjust');

        return DB::transaction(function () use ($by, $c, $counted) {
            $c = StockCount::lockForUpdate()->findOrFail($c->id);
            $this->site($by, $c->site_id);
            if ($c->status !== 'open') {
                throw new ApiError('Only an open count can be changed.', 'BAD_STATE', 409);
            }
            $lines = StockCountLine::where('stock_count_id', $c->id)->get()->keyBy('id');
            foreach ($counted as $id => $q) {
                $line = $lines[(int) $id] ?? $this->fail('counted', 'A line does not belong to this count.');
                if ($q === '' || $q === null) {
                    $line->update(['counted_qty' => null]);
                    continue;
                }
                if (! is_numeric($q) || (float) $q < 0 || (float) $q > 1000000) {
                    $this->fail('counted', 'Counted quantities are numbers, zero or more.');
                }
                $line->update(['counted_qty' => round((float) $q, 3)]);
            }
            Audit::record('count.save', 'stock_count', $c->id, null, ['counted' => StockCountLine::where('stock_count_id', $c->id)->whereNotNull('counted_qty')->count()], null, $c->site_id);

            return $c;
        });
    }

    /** submit (open → submitted) | reject (submitted → open, reason) | cancel (open/submitted → cancelled, reason) | approve (submitted → approved, posts variances) */
    public function countAction(User $by, StockCount $c, string $action, ?string $reason = null): StockCount
    {
        $this->need($by, 'stock.adjust');
        $reason = trim((string) $reason);
        if (! in_array($action, ['submit', 'reject', 'cancel', 'approve'], true)) {
            throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        }
        if (in_array($action, ['reject', 'cancel'], true) && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        $done = DB::transaction(function () use ($by, $c, $action, $reason) {
            $c = StockCount::lockForUpdate()->findOrFail($c->id);
            $this->site($by, $c->site_id);
            $from = ['submit' => ['open'], 'reject' => ['submitted'], 'cancel' => ['open', 'submitted'], 'approve' => ['submitted']][$action];
            if (! in_array($c->status, $from, true)) {
                throw new ApiError("A {$c->status} count cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            $lines = StockCountLine::where('stock_count_id', $c->id)->get();
            $to = ['submit' => 'submitted', 'reject' => 'open', 'cancel' => 'cancelled', 'approve' => 'approved'][$action];
            if ($action === 'submit' && ! $lines->whereNotNull('counted_qty')->count()) {
                $this->fail('counted', 'Count at least one item first.');
            }
            $posted = 0;
            if (in_array($action, ['reject', 'cancel'], true)) {
                app(StockReconciliationService::class)->reset($by, $c, 'Count '.$action.'ed: '.$reason);   // its case and dispositions no longer stand
            }
            if ($action === 'approve') {
                if (Setting::needsSecond($by) && (int) $c->created_by === $by->id) {
                    throw new ApiError('The person who started the count cannot approve it.', 'SELF_APPROVAL', 403);
                }
                if (app(StockReconciliationService::class)->required($c)) {
                    throw new ApiError('The shortage is more than the tolerance allows. Decide what happens to the excess first: reclassify, write off, charge back, or claim.', 'DECISION_NEEDED', 409);
                }
                $deltas = [];
                foreach ($lines->whereNotNull('counted_qty') as $l) {
                    $d = round($l->counted_qty - $l->expected_qty, 3);
                    if ($d == 0.0) {
                        continue;
                    }
                    if ($this->expectedFor($c->site_id, $c->storage_id, $l->stock_item_id) + $d < -0.0005) {
                        throw new ApiError('Stock moved since this count started, so its result no longer fits. Cancel it and count again.', 'STALE_COUNT', 409);
                    }
                    $deltas[$l->stock_item_id] = $d;
                }
                foreach ($deltas as $itemId => $d) {
                    StockLedger::create(['site_id' => $c->site_id, 'storage_id' => $c->storage_id, 'stock_item_id' => $itemId, 'qty' => $d, 'type' => 'count', 'ref_type' => 'stock_count', 'ref_id' => $c->id, 'reason' => 'Stock count '.$c->number, 'user_id' => $by->id]);
                    $posted++;
                }
            }
            $upd = ['status' => $to, 'status_reason' => $reason ?: null];
            if ($action === 'approve') {
                $upd += ['approved_by' => $by->id, 'approved_at' => now()];
            }
            $before = ['status' => $c->status];
            $c->update($upd);
            if ($action === 'approve') {
                app(StockReconciliationService::class)->onApproved($by, $c->refresh());
            }
            Audit::record("count.$action", 'stock_count', $c->id, $before, ['status' => $to, 'variances_posted' => $posted], $reason ?: null, $c->site_id);

            return $c;
        });
        if ($action === 'submit') {
            \App\Services\Push\Notifier::needsDecision('stock.adjust', $done->site_id, $by->id, 'count.submitted', 'Stock count to approve', $done->number.' was submitted.', ['type' => 'count', 'id' => $done->id]);
        }

        return $done;
    }

    // ---- transfers ---------------------------------------------------------------------------------------------------------------

    private function cleanLines(array $lines): array
    {
        $out = [];
        $seen = [];
        foreach ($lines as $n => $l) {
            if (($l['stock_item_id'] ?? '') === '' && ($l['qty'] ?? '') === '') {
                continue;
            }
            $item = StockItem::find((int) ($l['stock_item_id'] ?? 0));
            if (! $item || ! $item->is_active) {
                $this->fail('lines', 'Line '.($n + 1).': choose an active stock item.');
            }
            if (isset($seen[$item->id])) {
                $this->fail('lines', "Line ".($n + 1).": {$item->name} is already on the transfer.");
            }
            $seen[$item->id] = true;
            if (! is_numeric($l['qty'] ?? null) || (float) $l['qty'] <= 0 || (float) $l['qty'] > 1000000) {
                $this->fail('lines', 'Line '.($n + 1).': the quantity must be more than zero.');
            }
            $out[] = ['stock_item_id' => $item->id, 'qty' => round((float) $l['qty'], 3)];
        }
        if (! $out) {
            $this->fail('lines', 'Add at least one line.');
        }

        return $out;
    }

    public function saveTransfer(User $by, ?StockTransfer $t, int $from, int $to, array $lines, ?string $notes): StockTransfer
    {
        $this->need($by, 'stock.transfer');
        $this->site($by, $from);
        if (! Site::where('id', $to)->where('is_active', true)->exists()) {
            $this->fail('to_site_id', 'Choose the receiving site.');
        }
        if ($from === $to) {
            $this->fail('to_site_id', 'The two sites must be different.');
        }
        $clean = $this->cleanLines($lines);

        return DB::transaction(function () use ($by, $t, $from, $to, $clean, $notes) {
            $data = ['from_site_id' => $from, 'to_site_id' => $to, 'notes' => $notes ? mb_substr(trim($notes), 0, 255) : null];
            if ($t) {
                $t = StockTransfer::lockForUpdate()->findOrFail($t->id);
                $this->site($by, $t->from_site_id);
                if ($t->status !== 'draft') {
                    throw new ApiError('Only a draft can be edited.', 'BAD_STATE', 409);
                }
                $t->update($data);
                $t->lines()->delete();
            } else {
                $t = StockTransfer::create($data + ['status' => 'draft', 'created_by' => $by->id]);
                $t->update(['number' => 'TRF-'.str_pad((string) $t->id, 5, '0', STR_PAD_LEFT)]);
            }
            foreach ($clean as $l) {
                $t->lines()->create($l);
            }
            Audit::record('transfer.save', 'stock_transfer', $t->id, null, ['number' => $t->number, 'lines' => count($clean)], null, $from);

            return $t;
        });
    }

    /** send (draft → sent, stock leaves the sender) | cancel (draft only, reason) */
    public function sendOrCancel(User $by, StockTransfer $t, string $action, ?string $reason = null): StockTransfer
    {
        $this->need($by, 'stock.transfer');
        $reason = trim((string) $reason);
        if (! in_array($action, ['send', 'cancel'], true)) {
            throw new ApiError('Unknown action.', 'BAD_ACTION', 422);
        }
        if ($action === 'cancel' && $reason === '') {
            $this->fail('reason', 'Give a reason.');
        }

        return DB::transaction(function () use ($by, $t, $action, $reason) {
            $t = StockTransfer::lockForUpdate()->findOrFail($t->id);
            $this->site($by, $t->from_site_id);
            if ($t->status !== 'draft') {
                throw new ApiError("A {$t->status} transfer cannot be {$action}ed.", 'BAD_STATE', 409);
            }
            if ($action === 'send') {
                $lines = $t->lines()->with('item')->get();
                foreach ($lines as $l) {
                    $have = $this->onHandOf($t->from_site_id, $l->stock_item_id);
                    if ($have < $l->qty - 0.0005) {
                        throw new ApiError("Only {$have} {$l->item->unit} of {$l->item->name} on hand at the sending site; the transfer needs {$l->qty}.", 'INSUFFICIENT_STOCK', 422);
                    }
                }
                foreach ($lines as $l) {
                    StockLedger::create(['site_id' => $t->from_site_id, 'stock_item_id' => $l->stock_item_id, 'qty' => -$l->qty, 'type' => 'transfer_out', 'ref_type' => 'stock_transfer', 'ref_id' => $t->id, 'reason' => 'Transfer '.$t->number, 'user_id' => $by->id]);
                }
                $t->update(['status' => 'sent', 'sent_by' => $by->id]);
            } else {
                $t->update(['status' => 'cancelled', 'status_reason' => $reason]);
            }
            Audit::record("transfer.$action", 'stock_transfer', $t->id, ['status' => 'draft'], ['status' => $t->status], $reason ?: null, $t->from_site_id);

            return $t;
        });
    }

    /** The receiving site books what arrived (default: all of it). A shortfall is stored on the line and audited. */
    public function receiveTransfer(User $by, StockTransfer $t, array $qtys, ?string $reason = null): StockTransfer
    {
        $this->need($by, 'stock.transfer');

        return DB::transaction(function () use ($by, $t, $qtys, $reason) {
            $t = StockTransfer::lockForUpdate()->findOrFail($t->id);
            $this->site($by, $t->to_site_id);
            if ($t->status !== 'sent') {
                throw new ApiError("A {$t->status} transfer cannot be received.", 'BAD_STATE', 409);
            }
            $short = 0;
            $lines = $t->lines()->get();
            $plan = [];
            foreach ($lines as $l) {
                $q = $qtys[$l->id] ?? '';
                $q = $q === '' || $q === null ? $l->qty : $q;
                if (! is_numeric($q) || (float) $q < 0) {
                    $this->fail('qty', 'Quantities are numbers, zero or more.');
                }
                $q = round((float) $q, 3);
                if ($q > $l->qty) {
                    throw new ApiError("You cannot receive more than was sent ({$l->qty}).", 'OVER_RECEIPT', 422);
                }
                if ($q < $l->qty) {
                    $short++;
                }
                $plan[$l->id] = $q;
            }
            if ($short && trim((string) $reason) === '') {
                $this->fail('reason', 'Some lines arrived short: say why.');
            }
            foreach ($lines as $l) {
                $l->update(['received_qty' => $plan[$l->id]]);
                if ($plan[$l->id] > 0) {
                    $sentCost = StockLedger::where('ref_type', 'stock_transfer')->where('ref_id', $t->id)->where('type', 'transfer_out')->where('stock_item_id', $l->stock_item_id)->value('unit_cost_cents');   // the stock keeps the cost it left with
                    StockLedger::create(['site_id' => $t->to_site_id, 'stock_item_id' => $l->stock_item_id, 'qty' => $plan[$l->id], 'unit_cost_cents' => $sentCost, 'type' => 'transfer_in', 'ref_type' => 'stock_transfer', 'ref_id' => $t->id, 'reason' => 'Transfer '.$t->number, 'user_id' => $by->id]);
                }
            }
            $t->update(['status' => 'received', 'received_by' => $by->id, 'status_reason' => $short ? trim((string) $reason) : null]);
            Audit::record('transfer.receive', 'stock_transfer', $t->id, ['status' => 'sent'], ['status' => 'received', 'short_lines' => $short], $short ? trim((string) $reason) : null, $t->to_site_id);

            return $t;
        });
    }
}
