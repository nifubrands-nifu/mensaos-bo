<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\StockBatch;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Batches for items that track them. Stock arriving creates (or joins) a batch; stock leaving takes from the batches that expire first (FEFO), skipping
 * quarantined ones while anything else is left. The batch quantities follow the stock ledger row by row, so they always add up to the balance.
 * Items that do not track batches are untouched.
 */
class BatchService
{
    /** Details for the next positive ledger row, set by whoever receives the goods: batch_no, expiry_date, temperature_c, status, goods_receipt_id, note. */
    private static ?array $context = null;

    /** Batch to take from, for one deliberate write-off. */
    private static ?int $only = null;

    public static function with(array $ctx, callable $fn): mixed
    {
        self::$context = $ctx;
        try {
            return $fn();
        } finally {
            self::$context = null;
        }
    }

    public static function tracks(int $itemId): bool
    {
        return (bool) StockItem::where('id', $itemId)->value('tracks_batches');
    }

    /** An item has just started to track batches: what is on hand becomes one batch per storage with no expiry date, so the batches add up to the stock. */
    public static function backfill(StockItem $item): void
    {
        foreach (\App\Models\StockBalance::where('stock_item_id', $item->id)->where('qty', '>', 0)->get() as $bal) {
            if (! StockBatch::where('storage_id', $bal->storage_id)->where('stock_item_id', $item->id)->exists()) {
                StockBatch::create(['site_id' => \App\Models\Storage::where('id', $bal->storage_id)->value('site_id'), 'storage_id' => $bal->storage_id, 'stock_item_id' => $item->id, 'batch_no' => 'UNBATCHED', 'qty_in' => $bal->qty, 'qty_left' => $bal->qty,
                    'unit_cost_cents' => $bal->avg_cost > 0 ? (int) round($bal->avg_cost) : null]);
            }
        }
    }

    /** Called after every ledger row is saved. */
    public static function onLedger(StockLedger $row): void
    {
        if (! self::tracks((int) $row->stock_item_id) || (float) $row->qty == 0.0 || $row->type === 'revaluation') {
            return;
        }
        $q = round((float) $row->qty, 3);
        if ($q < 0) {
            self::take($row, -$q);
        } elseif ($row->type === 'transfer_in' && self::carry($row)) {
            return;
        } else {
            self::add($row, $q, self::$context ?? []);
        }
    }

    private static function add(StockLedger $row, float $q, array $c, ?string $batchNo = null, $expiry = null, bool $merge = true): StockBatch
    {
        $no = $batchNo ?? ($c['batch_no'] ?? null) ?: 'UNBATCHED';
        $exp = $expiry ?? ($c['expiry_date'] ?? null);
        $status = $c['status'] ?? 'ok';
        $b = $merge ? StockBatch::where('storage_id', $row->storage_id)->where('stock_item_id', $row->stock_item_id)->where('batch_no', $no)->where('status', $status)
            ->where(fn ($w) => $exp ? $w->whereDate('expiry_date', $exp) : $w->whereNull('expiry_date'))->lockForUpdate()->first() : null;
        if ($b) {
            $b->update(['qty_in' => round($b->qty_in + $q, 3), 'qty_left' => round($b->qty_left + $q, 3)]);

            return $b;
        }

        return StockBatch::create(['site_id' => $row->site_id, 'storage_id' => $row->storage_id, 'stock_item_id' => $row->stock_item_id, 'batch_no' => $no, 'expiry_date' => $exp, 'qty_in' => $q, 'qty_left' => $q,
            'unit_cost_cents' => $row->unit_cost_cents, 'goods_receipt_id' => $c['goods_receipt_id'] ?? null, 'temperature_c' => $c['temperature_c'] ?? null, 'status' => $status, 'note' => $c['note'] ?? null]);
    }

    /** Stock leaves: oldest expiry first. Whatever the batches cannot cover (negative stock) is simply not allocated. */
    private static function take(StockLedger $row, float $q): void
    {
        $batches = StockBatch::where('storage_id', $row->storage_id)->where('stock_item_id', $row->stock_item_id)->where('qty_left', '>', 0)
            ->when(self::$only, fn ($w) => $w->where('id', self::$only))->orderByRaw("status = 'quarantined'")->orderByRaw('expiry_date is null')->orderBy('expiry_date')->orderBy('id')->lockForUpdate()->get();
        foreach ($batches as $b) {
            if ($q <= 0.0004) {
                break;
            }
            $x = round(min($q, (float) $b->qty_left), 3);
            $b->update(['qty_left' => round($b->qty_left - $x, 3)]);
            DB::table('batch_allocations')->insert(['stock_ledger_id' => $row->id, 'stock_batch_id' => $b->id, 'qty' => $x, 'carried' => false, 'created_at' => now(), 'updated_at' => now()]);
            $q = round($q - $x, 3);
        }
    }

    /** A transfer-in joins the batches its paired transfer-out took from, so expiry dates travel with the stock. */
    private static function carry(StockLedger $in): bool
    {
        $out = StockLedger::where('ref_type', $in->ref_type)->where('ref_id', $in->ref_id)->where('stock_item_id', $in->stock_item_id)->where('storage_id', '!=', $in->storage_id)
            ->whereIn('type', ['transfer_out'])->where('qty', '<', 0)->whereExists(fn ($q) => $q->select(DB::raw(1))->from('batch_allocations')->whereColumn('batch_allocations.stock_ledger_id', 'stock_ledger.id')->where('carried', false))
            ->orderByDesc('id')->first();
        if (! $out || $in->ref_type === null) {
            return false;
        }
        $left = round((float) $in->qty, 3);
        foreach (DB::table('batch_allocations')->where('stock_ledger_id', $out->id)->where('carried', false)->orderBy('id')->get() as $a) {
            if ($left <= 0.0004) {
                break;
            }
            $src = StockBatch::find($a->stock_batch_id);
            $x = round(min($left, (float) $a->qty), 3);
            self::add($in, $x, ['status' => $src->status, 'temperature_c' => $src->temperature_c, 'goods_receipt_id' => $src->goods_receipt_id], $src->batch_no, $src->expiry_date?->toDateString());
            DB::table('batch_allocations')->where('id', $a->id)->update(['carried' => true, 'updated_at' => now()]);
            $left = round($left - $x, 3);
        }
        $left > 0.0004 && self::add($in, $left, []);

        return true;
    }

    // ------------------------------------------------------------ receiving

    /**
     * Check the batch details that came with a delivery line. Returns what to record for the batch.
     *
     * @return array{batch_no: ?string, expiry_date: ?string, temperature_c: ?float, status: string, note: ?string}
     */
    public function checkDelivery(StockItem $item, array $in, string $fallbackNo): array
    {
        $temp = ($in['temperature'] ?? '') === '' ? null : $in['temperature'];
        if ($item->temp_max_c !== null) {
            if ($temp === null) {
                $this->fail('batch', $item->name.': enter the temperature it arrived at (it must be no warmer than '.($item->temp_max_c + 0).' °C).');
            }
            is_numeric($temp) || $this->fail('batch', $item->name.': the temperature must be a number.');
        }
        $temp = $temp === null ? null : round((float) $temp, 1);
        $warm = $temp !== null && $item->temp_max_c !== null && $temp > (float) $item->temp_max_c;
        $note = trim((string) ($in['temp_note'] ?? '')) ?: null;
        if ($warm && mb_strlen((string) $note) < 3) {
            throw new ApiError($item->name.' arrived at '.$temp.' °C, warmer than the '.($item->temp_max_c + 0).' °C limit. Reject it, or write why you accept it.', 'TEMP_TOO_HIGH', 422);
        }
        if (! $item->tracks_batches) {
            return ['batch_no' => null, 'expiry_date' => null, 'temperature_c' => $temp, 'status' => 'ok', 'note' => $note];
        }
        $exp = trim((string) ($in['expiry'] ?? '')) ?: null;
        if (! $exp && $item->shelf_life_hours) {
            $exp = now()->addHours((int) $item->shelf_life_hours)->toDateString();
        }
        $exp || $this->fail('batch', $item->name.': enter the expiry date.');
        strtotime((string) $exp) !== false || $this->fail('batch', $item->name.': the expiry date is not a date.');
        if ($exp < now()->toDateString()) {
            throw new ApiError($item->name.' is already past its expiry date ('.$exp.'). Reject it.', 'EXPIRED', 422);
        }
        $no = mb_substr(trim((string) ($in['batch_no'] ?? '')) ?: $fallbackNo, 0, 40);

        return ['batch_no' => $no, 'expiry_date' => date('Y-m-d', strtotime($exp)), 'temperature_c' => $temp, 'status' => $warm ? 'quarantined' : 'ok', 'note' => $note];
    }

    // ------------------------------------------------------------ keeping watch

    public function warnDays(): int
    {
        return max(0, (int) (Setting::get('expiry_warning_days') ?? 7));
    }

    public function release(User $by, StockBatch $b, string $reason): StockBatch
    {
        $this->allow($by, $b);
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write why it is safe to use.');
        $b->status === 'quarantined' || throw new ApiError('That batch is not held.', 'BAD_STATE', 409);
        $b->update(['status' => 'ok', 'note' => mb_substr(trim($reason), 0, 250)]);
        Audit::record('batch.release', 'stock_batch', $b->id, ['status' => 'quarantined'], ['status' => 'ok'], $reason, $b->site_id);

        return $b;
    }

    public function hold(User $by, StockBatch $b, string $reason): StockBatch
    {
        $this->allow($by, $b);
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write why it is being held.');
        $b->status === 'ok' || throw new ApiError('That batch is already held.', 'BAD_STATE', 409);
        $b->update(['status' => 'quarantined', 'note' => mb_substr(trim($reason), 0, 250)]);
        Audit::record('batch.hold', 'stock_batch', $b->id, ['status' => 'ok'], ['status' => 'quarantined'], $reason, $b->site_id);

        return $b;
    }

    /** Write off what is left of one batch (expired, spoiled): stock leaves as waste with the reason, taken from that batch. */
    public function writeOff(User $by, StockBatch $b, string $reason): StockLedger
    {
        $this->allow($by, $b, 'stock.adjust');
        mb_strlen(trim($reason)) >= 3 || $this->fail('reason', 'Write what happened to it.');

        return DB::transaction(function () use ($by, $b, $reason) {
            $b = StockBatch::lockForUpdate()->findOrFail($b->id);
            $b->qty_left > 0 || throw new ApiError('Nothing is left in that batch.', 'BAD_STATE', 409);
            self::$only = $b->id;
            try {
                $row = StockLedger::create(['site_id' => $b->site_id, 'storage_id' => $b->storage_id, 'stock_item_id' => $b->stock_item_id, 'qty' => -$b->qty_left, 'type' => 'waste', 'reason' => 'Batch '.$b->batch_no.': '.trim($reason), 'user_id' => $by->id]);
            } finally {
                self::$only = null;
            }
            Audit::record('batch.writeoff', 'stock_batch', $b->id, null, ['qty' => (float) $b->qty_left, 'ledger' => $row->id], $reason, $b->site_id);

            return $row;
        });
    }

    private function allow(User $by, StockBatch $b, string $perm = 'stock.batch'): void
    {
        if (! $by->allows($perm) || ! $by->canSeeSite($b->site_id)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }
}
