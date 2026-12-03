<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use Illuminate\Support\Collection;

/**
 * Three ways to cost stock, side by side.
 *
 *  mwac  Moving weighted average: every receipt blends into one average; stock leaving goes out at that average. This is how the books
 *        are kept (see CostingService), so it is always the booked figure.
 *  fifo  First in, first out: stock leaves from the oldest purchase layer first. What remains is valued at the newest purchases.
 *  lifo  Last in, first out: stock leaves from the newest layer first. What remains is valued at the oldest purchases.
 *
 * FIFO and LIFO here are worked out afresh from the stock ledger (layers are per storage, in the order the movements were written). They show what
 * the same movements would have cost, they do not change what was booked. Revaluations (landed costs) adjust the average only, so they appear in
 * MWAC figures and not in layer figures. A transfer brings stock into the other storage at the cost it left at. Stock that leaves with no layer
 * left to take it (a negative balance) is costed at the cost it was booked at, and counted in `short`.
 */
class CostMethodService
{
    public const METHODS = [
        'mwac' => ['Moving weighted average', 'Every receipt blends into one average cost; stock leaves at that average. This is the cost the books carry.'],
        'fifo' => ['First in, first out (FIFO)', 'Stock leaves from the oldest purchase first, so what is left is valued at the newest prices.'],
        'lifo' => ['Last in, first out (LIFO)', 'Stock leaves from the newest purchase first, so what is left is valued at the oldest prices.'],
    ];

    /** Set for the length of a report run so recipe costs use the chosen method. */
    public static ?string $active = null;

    /** @var array<string, ?float> unit costs worked out during one report run */
    private static array $cache = [];

    /** Runs a report with recipe costs on the given method, then puts everything back. */
    public static function using(string $method, callable $fn): mixed
    {
        $before = self::$active;
        self::$active = $method;
        self::$cache = [];
        try {
            return $fn();
        } finally {
            self::$active = $before;
            self::$cache = [];
        }
    }

    public static function normalize(?string $m): string
    {
        return isset(self::METHODS[$m ?? '']) ? $m : self::default();
    }

    public static function default(): string
    {
        $m = Setting::get('cost_method');

        return isset(self::METHODS[(string) $m]) ? (string) $m : 'mwac';
    }

    public static function setDefault(string $m): void
    {
        isset(self::METHODS[$m]) || throw new \InvalidArgumentException('Unknown cost method.');
        Setting::put('cost_method', $m);
    }

    /**
     * Replays one storage's movements of one item.
     *
     * @param  iterable<StockLedger|object>  $rows  in the order written; each with id, type, qty, unit_cost_cents
     * @return array{layers: list<array{id: int, qty: float, cost: float}>, issues: array<int, array{cost: float, short: float}>}
     *         layers still on hand (oldest first); and for each outgoing row its cost under the method
     */
    public static function replay(iterable $rows, string $method): array
    {
        $layers = [];
        $issues = [];
        $lastCost = null;
        foreach ($rows as $r) {
            $q = (float) $r->qty;
            $booked = $r->unit_cost_cents !== null ? (float) $r->unit_cost_cents : null;
            if ($r->type === 'revaluation' || abs($q) < 0.0000001) {
                continue;
            }
            if ($q > 0) {
                $c = $booked ?? $lastCost ?? 0.0;
                $layers[] = ['id' => (int) $r->id, 'qty' => $q, 'cost' => $c];
                $lastCost = $c;
                continue;
            }
            $need = -$q;
            $cost = 0.0;
            while ($need > 0.0000001 && $layers) {
                $k = $method === 'lifo' ? array_key_last($layers) : array_key_first($layers);
                $take = min($need, $layers[$k]['qty']);
                $cost += $take * $layers[$k]['cost'];
                $layers[$k]['qty'] -= $take;
                $need -= $take;
                if ($layers[$k]['qty'] <= 0.0000001) {
                    unset($layers[$k]);
                    $layers = array_values($layers);
                }
            }
            $short = max(0.0, $need);
            if ($short > 0) {
                $cost += $short * ($booked ?? $lastCost ?? 0.0);
            }
            $issues[(int) $r->id] = ['cost' => $method === 'mwac' ? -$q * ($booked ?? 0.0) : $cost, 'short' => $short];
        }

        return ['layers' => $layers, 'issues' => $issues];
    }

    /**
     * Everything per item that the comparison and consumption reports need, for one set of sites and storage, between two dates (inclusive).
     *
     * @return array<int, array{open_qty: float, close_qty: float, close: array<string, float>, used_qty: float, used: array<string, float>, short: float}>
     *         per item: closing value and the cost of what was consumed in the period under each method
     */
    public static function compare(?array $sites, ?int $storageId, string $from, string $to, array $consumeTypes): array
    {
        $rows = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->when($storageId, fn ($q) => $q->where('storage_id', $storageId))
            ->where('created_at', '<=', $to.' 23:59:59')->whereNotNull('storage_id')->orderBy('id')
            ->get(['id', 'stock_item_id', 'storage_id', 'type', 'qty', 'unit_cost_cents', 'value_delta_cents', 'created_at'])->groupBy(fn ($r) => $r->stock_item_id.'|'.$r->storage_id);
        $out = [];
        foreach ($rows as $key => $list) {
            [$itemId] = explode('|', (string) $key);
            $itemId = (int) $itemId;
            $out[$itemId] ??= ['open_qty' => 0.0, 'close_qty' => 0.0, 'close' => ['mwac' => 0.0, 'fifo' => 0.0, 'lifo' => 0.0], 'used_qty' => 0.0, 'used' => ['mwac' => 0.0, 'fifo' => 0.0, 'lifo' => 0.0], 'short' => 0.0];
            $o = &$out[$itemId];
            foreach ($list as $r) {
                $q = (float) $r->qty;
                $r->created_at->toDateString() < $from ? $o['open_qty'] += $q : null;
                $o['close_qty'] += $q;
            }
            foreach (array_keys(self::METHODS) as $m) {
                $res = self::replay($list, $m);
                if ($m === 'mwac') {
                    // from the ledger itself, so a past period gives the figure of that day
                    $o['close'][$m] += self::mwacValueAt($list);
                } else {
                    $o['close'][$m] += array_sum(array_map(fn ($l) => $l['qty'] * $l['cost'], $res['layers']));
                }
                foreach ($list as $r) {
                    if (! isset($res['issues'][(int) $r->id]) || $r->created_at->toDateString() < $from || ! in_array($r->type, $consumeTypes, true)) {
                        continue;
                    }
                    $o['used'][$m] += $res['issues'][(int) $r->id]['cost'];
                    if ($m === 'fifo') {
                        $o['used_qty'] += -(float) $r->qty;
                        $o['short'] += $res['issues'][(int) $r->id]['short'];
                    }
                }
            }
            unset($o);
        }

        return $out;
    }

    /** Booked (moving average) value of the stock a list of ledger rows leaves behind. */
    private static function mwacValueAt(Collection $list): float
    {
        $qty = 0.0;
        $avg = 0.0;
        foreach ($list as $r) {
            $q = (float) $r->qty;
            if ($r->type === 'revaluation') {
                $qty > 0 && $avg = max(0.0, $avg + ((float) $r->value_delta_cents) / $qty);
                continue;
            }
            if ($q > 0) {
                $c = (float) ($r->unit_cost_cents ?? $avg);
                $avg = $qty <= 0 ? $c : (($qty * $avg) + ($q * $c)) / ($qty + $q);
            }
            $qty += $q;
        }

        return max(0.0, $qty) * $avg;
    }

    /**
     * What one base unit of an item costs now under a method, for costing recipes and valuing quantities: MWAC is the stock average, FIFO the cost
     * of the oldest purchase still on hand (what the next unit out costs), LIFO the newest. Falls back to the last purchase, then the item's estimate.
     */
    public static function unitCost(string $method, int $itemId, ?array $sites = null): ?float
    {
        $key = $method.'|'.$itemId.'|'.json_encode($sites);
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $storages = Storage::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->pluck('id');
        $cost = null;
        if ($method === 'mwac') {
            $b = \App\Models\StockBalance::where('stock_item_id', $itemId)->whereIn('storage_id', $storages)->where('qty', '>', 0)->get();
            $q = $b->sum('qty');
            $cost = $q > 0 && $b->sum(fn ($r) => $r->qty * $r->avg_cost) > 0 ? $b->sum(fn ($r) => $r->qty * $r->avg_cost) / $q : null;
        } else {
            $layers = [];
            foreach ($storages as $sid) {
                $rows = StockLedger::where('stock_item_id', $itemId)->where('storage_id', $sid)->orderBy('id')->get(['id', 'type', 'qty', 'unit_cost_cents']);
                $layers = array_merge($layers, self::replay($rows, $method)['layers']);
            }
            usort($layers, fn ($a, $b) => $a['id'] <=> $b['id']);
            $cost = $layers ? ($method === 'lifo' ? end($layers)['cost'] : $layers[0]['cost']) : null;
        }
        if ($cost === null) {
            $last = \App\Models\StockBalance::where('stock_item_id', $itemId)->whereIn('storage_id', $storages)->max('last_cost_cents');
            $cost = $last !== null ? (float) $last : (($e = StockItem::where('id', $itemId)->value('estimated_cost_cents')) !== null ? (float) $e : null);
        }

        return self::$cache[$key] = $cost;
    }
}
