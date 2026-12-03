<?php

namespace App\Services;

use App\Models\ProdBatch;
use App\Models\ProdBatchLabour;
use App\Models\ProdBatchLine;
use App\Models\ProdBatchOverhead;
use App\Models\ProdBatchTransfer;
use App\Models\ProdBatchWaste;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Food production accounting: a production order is planned from a semi-finished item's recipe, its ingredients are requisitioned out of
 * stock into work in progress, labour and overheads are added while it runs, losses are recorded, and on completion the good output goes
 * into stock at the batch's ACTUAL cost (materials + labour + overheads, spread over the good units). Finished goods can then be
 * transferred to another storage or site.
 *
 *   planned -> requisitioned (ingredients issued) -> in_progress (cooking started) -> completed | cancelled
 *
 * While a batch is open, the value of what was issued plus labour and overheads so far is work in progress (see wip()).
 */
class ProdBatchService
{
    private const STAGES = ['prep', 'cooking', 'handling', 'spoilage', 'other'];

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function allow(User $u, int $siteId, string $perm = 'stock.adjust'): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        if (! $u->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
    }

    private function qty(mixed $v, string $field): float
    {
        if (! is_numeric($v) || (float) $v <= 0 || (float) $v > 1000000) {
            $this->fail($field, 'Enter a quantity (more than zero).');
        }

        return round((float) $v, 3);
    }

    private function money(mixed $v, string $field, float $max = 100000000): float
    {
        if (! is_numeric($v) || (float) $v < 0 || (float) $v > $max) {
            $this->fail($field, 'Enter an amount (zero or more).');
        }

        return round((float) $v, 2);
    }

    private function costStorage(int $siteId, mixed $id, string $field): Storage
    {
        $st = ($id === null || $id === '') ? CostingService::defaultStorage($siteId) : (Storage::where('id', (int) $id)->where('site_id', $siteId)->where('is_active', true)->first() ?? $this->fail($field, 'Choose one of this site\'s active storages.'));
        $st->purpose === 'cost' || throw new ApiError($st->name.' is a revenue storage: production does not take from or put into it.', 'REVENUE_STORAGE', 422);

        return $st;
    }

    private function open(ProdBatch $b): void
    {
        in_array($b->status, ['planned', 'requisitioned', 'in_progress'], true) || throw new ApiError("This batch is {$b->status}.", 'BATCH_CLOSED', 422);
    }

    private function lock(ProdBatch $b): ProdBatch
    {
        return ProdBatch::lockForUpdate()->findOrFail($b->id);
    }

    private function checkOut(User $u, Storage $st, StockItem $i, float $q): void
    {
        $have = (float) (StockBalance::where('storage_id', $st->id)->where('stock_item_id', $i->id)->lockForUpdate()->value('qty') ?? 0);
        if ($have - $q < -0.0005 && ! (Setting::get('negative_stock') === 'allow' && $u->allows('stock.negative'))) {
            throw new ApiError("Only {$have} {$i->unit} of {$i->name} in {$st->name}; that needs {$q}.", 'BELOW_ZERO', 422);
        }
    }

    // ------------------------------------------------------------------ plan

    /** Plan a batch of `$qty` of a semi-finished item from the recipe in force. The standard cost per unit is kept to compare with the actual. */
    public function create(User $by, int $siteId, mixed $sourceStorage, mixed $targetStorage, StockItem $item, mixed $qty, ?string $plannedFor = null, ?string $note = null): ProdBatch
    {
        $this->allow($by, $siteId);
        $q = $this->qty($qty, 'planned_qty');
        $v = app(RecipeService::class)->versionOn('stock:'.$item->id);
        if (! $v || ! $v->yield_qty || $v->lines->isEmpty()) {
            throw new ApiError("{$item->name} has no production recipe yet.", 'NO_RECIPE', 422);
        }
        $src = $this->costStorage($siteId, $sourceStorage, 'storage_id');
        $dst = $this->costStorage($siteId, $targetStorage, 'target_storage_id');
        if ($plannedFor !== null && $plannedFor !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $plannedFor)) {
            $this->fail('planned_for', 'Enter a date.');
        }

        return DB::transaction(function () use ($by, $siteId, $src, $dst, $item, $q, $v, $plannedFor, $note) {
            $factor = $q / (float) $v->yield_qty;
            $std = app(RecipeService::class)->facts($v->lines->all(), 1 / (float) $v->yield_qty, null)['cost'];   // what the recipe says one unit costs today
            $b = ProdBatch::create(['number' => 'PB-'.Str::upper(Str::random(10)), 'site_id' => $siteId, 'storage_id' => $src->id, 'target_storage_id' => $dst->id, 'stock_item_id' => $item->id, 'recipe_version_id' => $v->id,
                'status' => 'planned', 'planned_for' => $plannedFor ?: null, 'planned_qty' => $q, 'expected_qty' => $q, 'standard_unit_cost_cents' => $std === null ? null : round($std, 4), 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $by->id]);
            $b->update(['number' => 'PB-'.str_pad((string) $b->id, 6, '0', STR_PAD_LEFT)]);
            $need = [];
            foreach ($v->lines as $l) {
                $need[$l->stock_item_id] = ($need[$l->stock_item_id] ?? 0) + round($l->qty * $factor, 3);
            }
            foreach ($need as $id => $n) {
                ProdBatchLine::create(['prod_batch_id' => $b->id, 'stock_item_id' => $id, 'planned_qty' => $n]);
            }
            Audit::record('batch.create', 'prod_batch', $b->id, null, ['item' => $item->code, 'qty' => $q], $note, $siteId);

            return $b;
        });
    }

    // ------------------------------------------------------------------ requisition (stock -> work in progress)

    /**
     * Issue ingredients. `$qtys` is line id => quantity; empty means everything still to issue. Each issue is a stock movement out of the batch's source storage
     * at the average cost of the day, and that cost becomes the line's cost.
     *
     * @param  array<int|string, mixed>  $qtys
     */
    public function issue(User $by, ProdBatch $batch, array $qtys = []): ProdBatch
    {
        $this->allow($by, $batch->site_id);

        return DB::transaction(function () use ($by, $batch, $qtys) {
            $b = $this->lock($batch);
            $this->open($b);
            $src = Storage::findOrFail($b->storage_id);
            $any = false;
            foreach (ProdBatchLine::where('prod_batch_id', $b->id)->lockForUpdate()->get() as $l) {
                $want = $qtys ? ($qtys[$l->id] ?? null) : max(0, round((float) $l->planned_qty - (float) $l->issued_qty, 3));
                if ($want === null || $want === '' || (float) $want <= 0) {
                    continue;
                }
                $n = $this->qty($want, 'qty');
                if ((float) $l->issued_qty + $n > max((float) $l->planned_qty, 0.001) * 1.5 + 0.0005) {
                    $this->fail('qty', 'That is more than half again above what the recipe needs. Add it as an extra ingredient if it is really needed.');
                }
                $i = StockItem::findOrFail($l->stock_item_id);
                $this->checkOut($by, $src, $i, $n);
                $row = StockLedger::create(['site_id' => $b->site_id, 'storage_id' => $src->id, 'stock_item_id' => $i->id, 'qty' => -$n, 'type' => 'production_use', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'user_id' => $by->id]);
                $l->update(['issued_qty' => (float) $l->issued_qty + $n, 'cost_cents' => (float) $l->cost_cents + (float) ($row->unit_cost_cents ?? 0) * $n]);
                $any = true;
            }
            $any || $this->fail('qty', 'Nothing to issue.');
            if ($b->status === 'planned') {
                $b->update(['status' => 'requisitioned']);
            }
            $this->refresh($b);
            Audit::record('batch.issue', 'prod_batch', $b->id, null, ['lines' => $qtys ?: 'all remaining'], null, $b->site_id);

            return $b->fresh();
        });
    }

    /** An ingredient that is not in the recipe (or not enough of it): add it to the batch with a quantity, then issue it. */
    public function addLine(User $by, ProdBatch $batch, StockItem $item, mixed $qty): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $q = $this->qty($qty, 'qty');

        return DB::transaction(function () use ($by, $batch, $item, $q) {
            $b = $this->lock($batch);
            $this->open($b);
            $l = ProdBatchLine::where('prod_batch_id', $b->id)->where('stock_item_id', $item->id)->first() ?? ProdBatchLine::create(['prod_batch_id' => $b->id, 'stock_item_id' => $item->id, 'planned_qty' => 0]);
            $l->update(['planned_qty' => (float) $l->planned_qty + $q]);
            Audit::record('batch.line', 'prod_batch', $b->id, null, ['item' => $item->code, 'qty' => $q], null, $b->site_id);

            return $b;
        });
    }

    /** Put unused ingredient back into the source storage at the cost it left at. */
    public function returnUnused(User $by, ProdBatch $batch, int $lineId, mixed $qty): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $q = $this->qty($qty, 'qty');

        return DB::transaction(function () use ($by, $batch, $lineId, $q) {
            $b = $this->lock($batch);
            $this->open($b);
            $l = ProdBatchLine::where('prod_batch_id', $b->id)->where('id', $lineId)->lockForUpdate()->firstOrFail();
            $held = (float) $l->issued_qty - (float) $l->returned_qty - (float) $l->wasted_qty;
            if ($q > $held + 0.0005) {
                $this->fail('qty', "Only {$held} is held for this batch.");
            }
            $avg = $this->avgHeld($l);
            StockLedger::create(['site_id' => $b->site_id, 'storage_id' => $b->storage_id, 'stock_item_id' => $l->stock_item_id, 'qty' => $q, 'unit_cost_cents' => (int) round($avg), 'type' => 'production_return', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'user_id' => $by->id]);
            $l->update(['returned_qty' => (float) $l->returned_qty + $q, 'cost_cents' => max(0, (float) $l->cost_cents - $avg * $q)]);
            $this->refresh($b);
            Audit::record('batch.return', 'prod_batch', $b->id, null, ['item' => $l->stock_item_id, 'qty' => $q], null, $b->site_id);

            return $b->fresh();
        });
    }

    /** Average cost of what the line still holds (not yet returned or wasted). */
    private function avgHeld(ProdBatchLine $l): float
    {
        $held = (float) $l->issued_qty - (float) $l->returned_qty - (float) $l->wasted_qty;
        $gone = (float) $l->issued_qty - (float) $l->returned_qty;

        return $gone > 0 ? (float) $l->cost_cents / $gone : 0.0;
    }

    public function start(User $by, ProdBatch $batch): ProdBatch
    {
        $this->allow($by, $batch->site_id);

        return DB::transaction(function () use ($by, $batch) {
            $b = $this->lock($batch);
            in_array($b->status, ['planned', 'requisitioned'], true) || throw new ApiError("This batch is {$b->status}.", 'BATCH_STATE', 422);
            ProdBatchLine::where('prod_batch_id', $b->id)->where('issued_qty', '>', 0)->exists() || $this->fail('status', 'Issue the ingredients first.');
            $b->update(['status' => 'in_progress', 'started_at' => now()]);
            Audit::record('batch.start', 'prod_batch', $b->id, ['status' => 'requisitioned'], ['status' => 'in_progress'], null, $b->site_id);

            return $b;
        });
    }

    // ------------------------------------------------------------------ labour, overheads, losses

    public function addLabour(User $by, ProdBatch $batch, mixed $employeeId, ?string $name, mixed $minutes, mixed $ratePerHour): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        if (! is_numeric($minutes) || (int) $minutes < 1 || (int) $minutes > 24 * 60) {
            $this->fail('minutes', 'Enter the minutes worked (1 to 1440).');
        }
        $emp = $employeeId ? \App\Models\Employee::find((int) $employeeId) : null;
        $who = trim((string) ($emp?->display_name ?? $name));
        $who === '' && $this->fail('name', 'Say who did the work.');
        $rate = ($ratePerHour === null || $ratePerHour === '') ? (float) (Setting::get('prod_labour_rate_cents') ?? 0) : $this->money($ratePerHour, 'rate');
        $rate > 0 || $this->fail('rate', 'Enter the hourly rate (or set a standing rate on the batches page).');

        return DB::transaction(function () use ($by, $batch, $emp, $who, $minutes, $rate) {
            $b = $this->lock($batch);
            $this->open($b);
            $cost = round((int) $minutes / 60 * $rate, 2);
            ProdBatchLabour::create(['prod_batch_id' => $b->id, 'employee_id' => $emp?->id, 'name' => mb_substr($who, 0, 120), 'minutes' => (int) $minutes, 'rate_cents_per_hour' => $rate, 'cost_cents' => $cost, 'created_by' => $by->id]);
            $this->refresh($b);
            Audit::record('batch.labour', 'prod_batch', $b->id, null, ['who' => $who, 'minutes' => (int) $minutes, 'cost_cents' => $cost], null, $b->site_id);

            return $b->fresh();
        });
    }

    public function addOverhead(User $by, ProdBatch $batch, string $label, mixed $amountCents): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $label = trim($label);
        $label === '' && $this->fail('label', 'Say what the cost is (gas, electricity, equipment…).');
        $amt = $this->money($amountCents, 'amount');
        $amt > 0 || $this->fail('amount', 'Enter an amount.');

        return DB::transaction(function () use ($by, $batch, $label, $amt) {
            $b = $this->lock($batch);
            $this->open($b);
            ProdBatchOverhead::create(['prod_batch_id' => $b->id, 'label' => mb_substr($label, 0, 120), 'amount_cents' => $amt, 'basis' => 'manual', 'created_by' => $by->id]);
            $this->refresh($b);
            Audit::record('batch.overhead', 'prod_batch', $b->id, null, ['label' => $label, 'amount_cents' => $amt], null, $b->site_id);

            return $b->fresh();
        });
    }

    /**
     * A loss. With an ingredient (one the batch holds) the lost part is taken off what the batch holds, but its cost stays in the batch, so the good units carry it.
     * Without an ingredient it is the product itself lost at the end (spoiled, dropped, over-portioned); it only reduces the good quantity you report on completion.
     */
    public function addWaste(User $by, ProdBatch $batch, mixed $lineId, mixed $qty, string $stage, string $reason): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $q = $this->qty($qty, 'qty');
        in_array($stage, self::STAGES, true) || $this->fail('stage', 'Choose where the loss happened.');
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');

        return DB::transaction(function () use ($by, $batch, $lineId, $q, $stage, $reason) {
            $b = $this->lock($batch);
            $this->open($b);
            $cost = 0.0;
            $itemId = null;
            if ($lineId !== null && $lineId !== '') {
                $l = ProdBatchLine::where('prod_batch_id', $b->id)->where('id', (int) $lineId)->lockForUpdate()->firstOrFail();
                $held = (float) $l->issued_qty - (float) $l->returned_qty - (float) $l->wasted_qty;
                $q > $held + 0.0005 && $this->fail('qty', "Only {$held} of that is held for this batch.");
                $cost = round($this->avgHeld($l) * $q, 2);
                $l->update(['wasted_qty' => (float) $l->wasted_qty + $q]);
                $itemId = $l->stock_item_id;
            }
            ProdBatchWaste::create(['prod_batch_id' => $b->id, 'stock_item_id' => $itemId, 'qty' => $q, 'stage' => $stage, 'reason' => mb_substr($reason, 0, 255), 'cost_cents' => $cost, 'created_by' => $by->id]);
            $this->refresh($b);
            Audit::record('batch.waste', 'prod_batch', $b->id, null, ['item' => $itemId, 'qty' => $q, 'stage' => $stage, 'cost_cents' => $cost], $reason, $b->site_id);

            return $b->fresh();
        });
    }

    /** Re-add up what the batch has cost so far (this is the work in progress while it is open). */
    private function refresh(ProdBatch $b): void
    {
        $material = (float) ProdBatchLine::where('prod_batch_id', $b->id)->sum('cost_cents');
        $labour = (float) ProdBatchLabour::where('prod_batch_id', $b->id)->sum('cost_cents');
        $over = (float) ProdBatchOverhead::where('prod_batch_id', $b->id)->sum('amount_cents');
        $waste = (float) ProdBatchWaste::where('prod_batch_id', $b->id)->sum('cost_cents');
        $b->update(['material_cents' => round($material, 2), 'labour_cents' => round($labour, 2), 'overhead_cents' => round($over, 2), 'waste_cents' => round($waste, 2), 'total_cents' => round($material + $labour + $over, 2)]);
    }

    // ------------------------------------------------------------------ finish

    /**
     * Complete the batch: standing overhead rates are added (a percentage of materials, and an amount per labour hour), the good output goes into the target
     * storage at actual cost per unit, and the yield is compared with what the recipe expected.
     */
    public function complete(User $by, ProdBatch $batch, mixed $actualQty, ?string $note = null): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $good = $this->qty($actualQty, 'actual_qty');

        return DB::transaction(function () use ($by, $batch, $good, $note) {
            $b = $this->lock($batch);
            $b->status === 'in_progress' || throw new ApiError('Start the batch before completing it.', 'BATCH_STATE', 422);
            $this->refresh($b);
            ProdBatchOverhead::where('prod_batch_id', $b->id)->where('basis', 'rate')->delete();
            $pct = (float) (Setting::get('prod_overhead_pct') ?? 0);
            $perHour = (float) (Setting::get('prod_overhead_per_hour_cents') ?? 0);
            $material = (float) $b->fresh()->material_cents;
            $hours = (float) ProdBatchLabour::where('prod_batch_id', $b->id)->sum('minutes') / 60;
            if ($pct > 0 && $material > 0) {
                ProdBatchOverhead::create(['prod_batch_id' => $b->id, 'label' => "Standing overhead {$pct}% of materials", 'amount_cents' => round($material * $pct / 100, 2), 'basis' => 'rate', 'created_by' => $by->id]);
            }
            if ($perHour > 0 && $hours > 0) {
                ProdBatchOverhead::create(['prod_batch_id' => $b->id, 'label' => 'Standing overhead per labour hour', 'amount_cents' => round($hours * $perHour, 2), 'basis' => 'rate', 'created_by' => $by->id]);
            }
            $this->refresh($b);
            $b = $b->fresh();
            $unit = (float) $b->total_cents / $good;
            StockLedger::create(['site_id' => $b->site_id, 'storage_id' => $b->target_storage_id, 'stock_item_id' => $b->stock_item_id, 'qty' => $good, 'unit_cost_cents' => (int) round($unit), 'type' => 'production', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'user_id' => $by->id]);
            $b->update(['status' => 'completed', 'actual_qty' => $good, 'unit_cost_cents' => round($unit, 4), 'completed_at' => now(), 'completed_by' => $by->id, 'note' => $note ? mb_substr(trim($note), 0, 255) : $b->note]);
            $yield = (float) $b->expected_qty > 0 ? $good / (float) $b->expected_qty * 100 : null;
            Audit::record('batch.complete', 'prod_batch', $b->id, null, ['good_qty' => $good, 'total_cents' => (float) $b->total_cents, 'unit_cost_cents' => round($unit, 2), 'yield_pct' => $yield === null ? null : round($yield, 1)], $note, $b->site_id);
            try {
                app(RecipeCostingService::class)->recalcForStock([$b->stock_item_id], 'production', "Batch {$b->number} made at a new cost");
            } catch (\Throwable $e) {
                report($e);
            }

            return $b->fresh();
        });
    }

    /** Stop a batch. Whatever the batch still holds goes back to stock; what was already lost stays a loss (it is the cost of the cancelled batch). */
    public function cancel(User $by, ProdBatch $batch, string $reason): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $reason = trim($reason);
        $reason === '' && $this->fail('reason', 'Give a reason.');

        return DB::transaction(function () use ($by, $batch, $reason) {
            $b = $this->lock($batch);
            $this->open($b);
            foreach (ProdBatchLine::where('prod_batch_id', $b->id)->lockForUpdate()->get() as $l) {
                $held = round((float) $l->issued_qty - (float) $l->returned_qty - (float) $l->wasted_qty, 3);
                if ($held > 0) {
                    $avg = $this->avgHeld($l);
                    StockLedger::create(['site_id' => $b->site_id, 'storage_id' => $b->storage_id, 'stock_item_id' => $l->stock_item_id, 'qty' => $held, 'unit_cost_cents' => (int) round($avg), 'type' => 'production_return', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'user_id' => $by->id]);
                    $l->update(['returned_qty' => (float) $l->returned_qty + $held, 'cost_cents' => max(0, (float) $l->cost_cents - $avg * $held)]);
                }
            }
            $this->refresh($b);
            $b->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'completed_at' => now(), 'completed_by' => $by->id]);
            Audit::record('batch.cancel', 'prod_batch', $b->id, null, ['status' => 'cancelled'], $reason, $b->site_id);

            return $b->fresh();
        });
    }

    // ------------------------------------------------------------------ transfer of finished goods

    /** Move some of the finished goods to another storage, at this site or another, at the batch's actual unit cost. */
    public function transfer(User $by, ProdBatch $batch, mixed $toStorageId, mixed $qty, ?string $note = null): ProdBatch
    {
        $this->allow($by, $batch->site_id);
        $q = $this->qty($qty, 'qty');
        $to = Storage::where('id', (int) $toStorageId)->where('is_active', true)->first() ?? $this->fail('to_storage_id', 'Choose where to send it.');
        $to->purpose === 'cost' || $this->fail('to_storage_id', 'Choose a cost storage, not a revenue one.');
        $by->canSeeSite($to->site_id) || throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);

        return DB::transaction(function () use ($by, $batch, $to, $q, $note) {
            $b = $this->lock($batch);
            $b->status === 'completed' || throw new ApiError('Only a completed batch can be transferred.', 'BATCH_STATE', 422);
            (int) $to->id === (int) $b->target_storage_id && $this->fail('to_storage_id', 'That is where it already is.');
            $sent = (float) ProdBatchTransfer::where('prod_batch_id', $b->id)->sum('qty');
            if ($sent + $q > (float) $b->actual_qty + 0.0005) {
                $this->fail('qty', 'Only '.round((float) $b->actual_qty - $sent, 3).' of this batch is left to transfer.');
            }
            $from = Storage::findOrFail($b->target_storage_id);
            $item = StockItem::findOrFail($b->stock_item_id);
            $this->checkOut($by, $from, $item, $q);
            $out = StockLedger::create(['site_id' => $from->site_id, 'storage_id' => $from->id, 'stock_item_id' => $item->id, 'qty' => -$q, 'type' => 'transfer_out', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'reason' => 'Production transfer '.$b->number, 'user_id' => $by->id]);
            $cost = $out->unit_cost_cents ?? (int) round((float) $b->unit_cost_cents);
            StockLedger::create(['site_id' => $to->site_id, 'storage_id' => $to->id, 'stock_item_id' => $item->id, 'qty' => $q, 'unit_cost_cents' => $cost, 'type' => 'transfer_in', 'ref_type' => 'prod_batch', 'ref_id' => $b->id, 'reason' => 'Production transfer '.$b->number, 'user_id' => $by->id]);
            ProdBatchTransfer::create(['prod_batch_id' => $b->id, 'from_storage_id' => $from->id, 'to_storage_id' => $to->id, 'qty' => $q, 'unit_cost_cents' => $cost, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'created_by' => $by->id]);
            Audit::record('batch.transfer', 'prod_batch', $b->id, null, ['to' => $to->name, 'qty' => $q], $note, $b->site_id);

            return $b;
        });
    }

    // ------------------------------------------------------------------ reading

    /** Open batches with what they hold: work in progress by site. @return array{rows: \Illuminate\Support\Collection, total_cents: float} */
    public function wip(User $u, ?int $siteId = null): array
    {
        $ids = $u->siteIds();
        $rows = ProdBatch::whereIn('status', ['planned', 'requisitioned', 'in_progress'])->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderBy('id')->get();
        foreach ($rows as $b) {
            $held = ProdBatchLine::where('prod_batch_id', $b->id)->get()->sum(fn ($l) => max(0, (float) $l->cost_cents));
            $b->wip_cents = round($held + (float) ProdBatchLabour::where('prod_batch_id', $b->id)->sum('cost_cents') + (float) ProdBatchOverhead::where('prod_batch_id', $b->id)->sum('amount_cents'), 2);
        }

        return ['rows' => $rows, 'total_cents' => round($rows->sum('wip_cents'), 2)];
    }

    /** Standing rates used when a batch completes. @return array{labour: float, overhead_pct: float, overhead_per_hour: float, tolerance: float} */
    public static function rates(): array
    {
        return ['labour' => (float) (Setting::get('prod_labour_rate_cents') ?? 0), 'overhead_pct' => (float) (Setting::get('prod_overhead_pct') ?? 0), 'overhead_per_hour' => (float) (Setting::get('prod_overhead_per_hour_cents') ?? 0), 'tolerance' => (float) (Setting::get('prod_yield_tolerance_pct') ?? 5)];
    }

    /** @param array<string, mixed> $in */
    public function saveRates(User $by, array $in): void
    {
        $by->allows('purchasing.manage') || throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        $before = self::rates();
        Setting::put('prod_labour_rate_cents', $this->money($in['labour'] ?? 0, 'labour'));
        Setting::put('prod_overhead_pct', $this->money($in['overhead_pct'] ?? 0, 'overhead_pct', 500));
        Setting::put('prod_overhead_per_hour_cents', $this->money($in['overhead_per_hour'] ?? 0, 'overhead_per_hour'));
        Setting::put('prod_yield_tolerance_pct', $this->money($in['tolerance'] ?? 5, 'tolerance', 100));
        Audit::record('batch.rates', 'setting', 'production', $before, self::rates());
    }

    /**
     * Completed batches in a period with their actual cost against standard, yield and losses.
     *
     * @return list<array<string, mixed>>
     */
    public function costReport(User $u, string $from, string $to, ?int $siteId = null): array
    {
        $ids = $u->siteIds();
        $items = StockItem::pluck('name', 'id');
        $out = [];
        foreach (ProdBatch::where('status', 'completed')->whereDate('completed_at', '>=', $from)->whereDate('completed_at', '<=', $to)->when($ids !== null, fn ($q) => $q->whereIn('site_id', $ids))->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderByDesc('completed_at')->get() as $b) {
            $std = $b->standard_unit_cost_cents === null ? null : (float) $b->standard_unit_cost_cents;
            $unit = (float) $b->unit_cost_cents;
            $yield = (float) $b->expected_qty > 0 ? (float) $b->actual_qty / (float) $b->expected_qty * 100 : null;
            $out[] = ['batch' => $b, 'item' => $items[$b->stock_item_id] ?? '', 'yield_pct' => $yield === null ? null : round($yield, 1), 'unit_cost' => $unit, 'standard_unit_cost' => $std,
                'variance_pct' => $std ? round(($unit - $std) / $std * 100, 1) : null, 'variance_cents' => $std === null ? null : round(($unit - $std) * (float) $b->actual_qty, 2), 'poor_yield' => $yield !== null && $yield < 100 - self::rates()['tolerance']];
        }

        return $out;
    }
}
