<?php


namespace App\Services;

use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use Illuminate\Support\Facades\DB;

/**
 * Moving weighted average cost (MWAC) per storage and item.
 *
 * Every ledger row passes through here as it is written (see StockLedger::booted): `prepare` fills a missing unit cost and the storage, `apply` updates
 * the running balance. A receipt blends its cost into the average; stock leaving goes out at the current average and leaves the average unchanged;
 * stock arriving with no cost of its own (a count surplus, a correction) comes in at the current average, else the last purchase cost, else the item's
 * estimated cost. When the balance is zero or negative, the next receipt sets the average (a negative balance never drags the cost around).
 * Past ledger rows are never edited, so costs already booked never change.
 */
class CostingService
{
    /** The storage a site uses when the caller does not name one. Created on first use. */
    public static function defaultStorage(int $siteId): Storage
    {
        $s = Storage::where('site_id', $siteId)->where('is_default', true)->first();
        if ($s) {
            return $s;
        }

        return Storage::create(['site_id' => $siteId, 'code' => 'MAIN', 'name' => 'Main storage', 'kind' => 'store', 'is_default' => true, 'is_active' => true]);
    }

    private static function balance(int $storageId, int $itemId, bool $lock): StockBalance
    {
        $q = StockBalance::where('storage_id', $storageId)->where('stock_item_id', $itemId);
        $lock && DB::transactionLevel() > 0 && $q->lockForUpdate();
        $b = $q->first();
        if ($b) {
            return $b;
        }
        try {
            return StockBalance::create(['storage_id' => $storageId, 'stock_item_id' => $itemId, 'qty' => 0, 'avg_cost' => 0, 'updated_at' => now()]);
        } catch (\Throwable) {
            return StockBalance::where('storage_id', $storageId)->where('stock_item_id', $itemId)->firstOrFail();   // someone else created it first
        }
    }

    /** Before the row is saved: choose the storage and fix the cost it will carry. */
    public static function prepare(StockLedger $row): void
    {
        if (! $row->storage_id) {
            $row->storage_id = self::defaultStorage((int) $row->site_id)->id;
        }
        if ($row->unit_cost_cents !== null) {
            return;
        }
        $b = self::balance((int) $row->storage_id, (int) $row->stock_item_id, true);
        if ((float) $row->qty < 0 && ($b->qty + (float) $row->qty < -0.0005 || $b->avg_cost <= 0)) {
            $row->provisional = true;   // leaving with no reliable cost: Cost corrections picks it up once a real cost exists
        }
        $cost = $b->avg_cost > 0 ? (int) round($b->avg_cost) : ($b->last_cost_cents ?? StockItem::where('id', $row->stock_item_id)->value('estimated_cost_cents'));
        $row->unit_cost_cents = $cost !== null ? (int) $cost : null;
    }

    /** After the row is saved: move the running balance. */
    public static function apply(StockLedger $row): void
    {
        $b = self::balance((int) $row->storage_id, (int) $row->stock_item_id, true);
        if ($row->type === 'revaluation') {   // value added to (or taken from) what is on hand: moves the average, not the quantity
            if ($b->qty > 0) {
                $b->update(['avg_cost' => round(max(0, ((float) $b->avg_cost) + ((float) $row->value_delta_cents) / $b->qty), 4), 'updated_at' => now()]);
            }

            return;
        }
        $q = (float) $row->qty;
        $avg = (float) $b->avg_cost;
        if ($q > 0) {
            $cost = (float) ($row->unit_cost_cents ?? ($avg > 0 ? $avg : 0));
            $avg = $b->qty <= 0 ? $cost : (($b->qty * $avg) + ($q * $cost)) / ($b->qty + $q);
        }
        $b->update(['qty' => round($b->qty + $q, 3), 'avg_cost' => round($avg, 4), 'last_cost_cents' => ($row->type === 'receipt' && $row->unit_cost_cents !== null) ? $row->unit_cost_cents : $b->last_cost_cents, 'updated_at' => now()]);
    }

    public static function qty(int $storageId, int $itemId): float
    {
        return round((float) StockBalance::where('storage_id', $storageId)->where('stock_item_id', $itemId)->value('qty'), 3);
    }

    /** Current unit cost (cents) of an item in a storage; falls back to the last purchase, then the estimate. Null when nothing is known. */
    public static function unitCost(int $storageId, int $itemId): ?float
    {
        $b = StockBalance::where('storage_id', $storageId)->where('stock_item_id', $itemId)->first();
        if ($b && $b->avg_cost > 0) {
            return (float) $b->avg_cost;
        }
        $v = $b?->last_cost_cents ?? StockItem::where('id', $itemId)->value('estimated_cost_cents');

        return $v === null ? null : (float) $v;
    }

    /** Average cost across a site's storages, weighted by quantity (for site-level screens). */
    public static function siteUnitCost(int $siteId, int $itemId): ?float
    {
        $rows = StockBalance::whereIn('storage_id', Storage::where('site_id', $siteId)->select('id'))->where('stock_item_id', $itemId)->where('qty', '>', 0)->get();
        $qty = $rows->sum('qty');
        if ($qty > 0) {
            return $rows->sum(fn ($r) => $r->qty * $r->avg_cost) / $qty;
        }

        return StockBalance::whereIn('storage_id', Storage::where('site_id', $siteId)->select('id'))->where('stock_item_id', $itemId)->max('last_cost_cents') ?? StockItem::where('id', $itemId)->value('estimated_cost_cents');
    }

    /** Rebuild all balances from the ledger (repair tool; same arithmetic as the live path). */
    public static function rebuild(): int
    {
        return DB::transaction(function () {
            StockBalance::query()->delete();
            $n = 0;
            foreach (StockLedger::orderBy('id')->cursor() as $row) {
                if ($row->storage_id) {
                    self::apply($row);
                    $n++;
                }
            }

            return $n;
        });
    }
}
