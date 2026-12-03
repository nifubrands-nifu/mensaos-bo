<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\RecipeCostLog;
use App\Models\RecipeCosting;
use App\Models\RecipeLine;
use App\Models\RecipeVersion;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recipe costing and menu engineering, built on RecipeService (dated recipe versions, losses, yields, stock costs).
 *
 * One menu item (and size) costs: ingredients taken from stock at today's average cost (preparation and cooking losses are already in the
 * quantities taken, or are shown as edible yield), plus packaging, plus an overhead loading. Against the selling price (less the tax inside it)
 * that gives food cost %, contribution margin and a price that would hit the target. Menu engineering sorts items by popularity and margin.
 * When a receipt or an approved supplier price list changes a cost, the menu items that use it (through semi-finished recipes too) are
 * re-costed at once; changes are logged and a rise or a breach of the target raises an alert.
 */
class RecipeCostingService
{
    /** A rise in cost per portion of this percent or more is an alert. */
    public const ALERT_RISE_PCT = 5.0;

    /** @var array<int, true> */
    private static array $pending = [];

    public function __construct(private readonly RecipeService $recipes) {}

    // ------------------------------------------------------------------ settings

    public function settings(string $sku, ?string $size = null): RecipeCosting
    {
        $q = RecipeCosting::whereRaw('lower(item_sku) = ?', [mb_strtolower($sku)]);
        $row = ($size ? (clone $q)->whereRaw('lower(size) = ?', [mb_strtolower($size)])->first() : null) ?? (clone $q)->where('size', '')->first();

        return $row ?? new RecipeCosting(['item_sku' => $sku, 'size' => '', 'portion_g' => null, 'packaging_cents' => 0, 'overhead_pct' => 0, 'vat_pct' => 0, 'target_food_cost_pct' => 30]);
    }

    /** @param array<string, mixed> $in */
    public function saveSettings(User $by, string $sku, ?string $size, array $in): RecipeCosting
    {
        if (! $by->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
        $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($sku)])->first();
        if (! $item) {
            throw ValidationException::withMessages(['form' => 'That menu item does not exist.']);
        }
        $num = function (string $k, float $min, float $max, bool $nullable = false) use ($in) {
            $v = $in[$k] ?? null;
            if (($v === null || $v === '') && $nullable) {
                return null;
            }
            if (! is_numeric($v) || (float) $v < $min || (float) $v > $max) {
                throw ValidationException::withMessages(['form' => "Check {$k}: a number from {$min} to {$max}."]);
            }

            return round((float) $v, 2);
        };
        $data = ['portion_g' => $num('portion_g', 0, 100000, true), 'packaging_cents' => $num('packaging_cents', 0, 10000000), 'overhead_pct' => $num('overhead_pct', 0, 500),
            'vat_pct' => $num('vat_pct', 0, 100), 'target_food_cost_pct' => $num('target_food_cost_pct', 1, 99), 'note' => isset($in['note']) ? mb_substr(trim((string) $in['note']), 0, 255) : null];
        $row = RecipeCosting::whereRaw('lower(item_sku) = ?', [mb_strtolower($item->code)])->where('size', (string) $size)->first();
        $before = $row?->only(array_keys($data));
        $row = $row ? tap($row)->update($data) : RecipeCosting::create($data + ['item_sku' => $item->code, 'size' => (string) $size]);
        Audit::record('costing.settings', 'item', $item->code, $before, $data);
        $this->recalc([$item->code], 'recipe', 'Costing settings changed');

        return $row;
    }

    // ------------------------------------------------------------------ one menu item

    /**
     * The costing sheet of one menu item and size. Money in cents (price on the lists is in whole currency units and is turned into cents here).
     *
     * @return array<string, mixed>|null null when the item has no recipe
     */
    public function sheet(string $sku, ?string $size = null, ?string $date = null, ?float $priceCents = null): ?array
    {
        $d = $this->recipes->derive($sku, $size, $date);
        if (! $d) {
            return null;
        }
        $set = $this->settings($sku, $size);
        $stockCost = $d['cost'];                       // everything taken from stock, packaging items included
        $pack = (float) ($d['packaging'] ?? 0);
        $ingredients = $stockCost === null ? null : $stockCost - $pack;
        $packaging = $pack + (float) $set->packaging_cents;
        $overhead = $ingredients === null ? null : $ingredients * (float) $set->overhead_pct / 100;
        $total = $ingredients === null ? null : $ingredients + $packaging + $overhead;

        $range = $this->recipes->priceRange($sku, $size);
        $priceSource = $priceCents !== null ? 'actual sales' : ($range ? 'price list' : null);
        $gross = $priceCents ?? ($range ? $range[1] * 100 : null);
        $net = $gross === null ? null : $gross / (1 + (float) $set->vat_pct / 100);
        $food = $ingredients === null ? null : $ingredients + $packaging;       // what the food and its packaging cost
        $target = (float) $set->target_food_cost_pct;

        $grossG = 0.0;
        foreach ($d['lines'] as $l) {
            $i = \App\Models\StockItem::find($l['stock_item_id']);
            $g = $i ? $this->grams($i, (float) $l['qty']) : null;
            $g !== null && ! $l['pack'] && $grossG += $g;
        }

        return [
            'sku' => $sku, 'size' => $size, 'lines' => $d['lines'], 'complete' => $d['complete'], 'effective_from' => $d['effective_from'], 'allergens' => $d['allergens'],
            'ingredients_cents' => $ingredients === null ? null : round($ingredients, 2), 'packaging_cents' => round($packaging, 2), 'overhead_cents' => $overhead === null ? null : round($overhead, 2),
            'total_cents' => $total === null ? null : round($total, 2),
            'price_cents' => $gross === null ? null : round($gross, 2), 'net_price_cents' => $net === null ? null : round($net, 2), 'price_source' => $priceSource, 'price_range' => $range,
            'food_cost_pct' => ($food !== null && $net) ? round($food / $net * 100, 1) : null,
            'total_cost_pct' => ($total !== null && $net) ? round($total / $net * 100, 1) : null,
            'margin_cents' => ($total !== null && $net !== null) ? round($net - $total, 2) : null,
            'margin_pct' => ($total !== null && $net) ? round(($net - $total) / $net * 100, 1) : null,
            'target_pct' => $target, 'suggested_price' => $food === null ? null : $this->suggest($food, $target, (float) $set->vat_pct),
            'portion_g' => $set->portion_g === null ? null : (float) $set->portion_g, 'net_g' => $d['net_g'] ?? null, 'gross_g' => $grossG ?: null,
            'edible_yield_pct' => ($grossG > 0 && ($d['net_g'] ?? null) !== null) ? round($d['net_g'] / $grossG * 100, 1) : null,
            'kcal' => $d['kcal'] ?? null, 'settings' => $set,
        ];
    }

    /** Cost everything at what-if prices (see RecipeService::simulate). Pass null to go back to the real costs. */
    public function simulate(?array $sim): void
    {
        $this->recipes->simulate($sim);
    }

    /** The selling price (in whole currency units, tax included) at which the food and its packaging come to the target percentage. */
    public function suggest(float $foodCents, float $targetPct, float $vatPct): float
    {
        return $targetPct <= 0 ? 0.0 : round($foodCents / ($targetPct / 100) * (1 + $vatPct / 100) / 100, 2);
    }

    private function grams(\App\Models\StockItem $i, float $qty): ?float
    {
        return match ($i->unit) {
            'kg' => $qty * 1000,
            'g' => $qty,
            'l' => $qty * 1000 * ((float) $i->density_kg_l ?: 1.0),     // density: kg per litre (water = 1)
            'ml' => $qty * ((float) $i->density_kg_l ?: 1.0),
            'each' => $i->unit_weight_kg ? $qty * $i->unit_weight_kg * 1000 : null,
            default => null,
        };
    }

    /** What to take from stock for an amount that must end up on the plate: gross = net / ((1 - prep) x (1 - cook)). */
    public static function grossFor(float $net, float $prepPct, float $cookPct): float
    {
        $k = (1 - $prepPct / 100) * (1 - $cookPct / 100);

        return $k > 0 ? round($net / $k, 4) : 0.0;
    }

    // ------------------------------------------------------------------ the whole menu

    /** Every costed menu item and size with its sheet, for the overview. @return list<array<string, mixed>> */
    public function overview(?string $search = null): array
    {
        $out = [];
        $items = ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get();
        $have = RecipeVersion::where('scope', 'menu')->pluck('item_sku')->map(fn ($s) => mb_strtolower($s))->unique()->flip();
        foreach ($items as $it) {
            if (! isset($have[mb_strtolower($it->code)])) {
                continue;
            }
            if ($search && ! str_contains(mb_strtolower($it->name.' '.$it->code), mb_strtolower($search))) {
                continue;
            }
            foreach ($this->recipes->sizesOf($it->code) ?: [null] as $size) {
                $s = $this->sheet($it->code, $size);
                $s && $out[] = $s + ['name' => $it->name, 'previous_cost' => $this->previousCost($it->code, $size)];
            }
        }

        return $out;
    }

    private function previousCost(string $sku, ?string $size): ?float
    {
        $rows = RecipeCostLog::whereRaw('lower(item_sku) = ?', [mb_strtolower($sku)])->where('size', (string) $size)->orderByDesc('id')->limit(2)->get();

        return $rows->count() === 2 ? (float) $rows[1]->cost_cents : null;
    }

    public function history(string $sku, ?string $size, int $limit = 40)
    {
        return RecipeCostLog::whereRaw('lower(item_sku) = ?', [mb_strtolower($sku)])->where('size', (string) $size)->orderByDesc('id')->limit($limit)->get()->reverse()->values();
    }

    // ------------------------------------------------------------------ recalculation (supplier prices, receipts, recipe edits, nightly)

    /**
     * Re-cost menu items and log the ones whose cost moved. `$skus` null = the whole menu.
     *
     * @param  list<string>|null  $skus
     * @return int how many sheets changed
     */
    public function recalc(?array $skus, string $cause, ?string $detail = null): int
    {
        $changed = 0;
        $q = ConfigEntry::where('entity', 'item')->where('is_active', true);
        if ($skus !== null) {
            $low = array_map('mb_strtolower', $skus);
            $q->whereIn(DB::raw('lower(code)'), $low ?: ['-']);
        }
        $have = RecipeVersion::where('scope', 'menu')->pluck('item_sku')->map(fn ($s) => mb_strtolower($s))->unique()->flip();
        foreach ($q->get() as $it) {
            if (! isset($have[mb_strtolower($it->code)])) {
                continue;
            }
            foreach ($this->recipes->sizesOf($it->code) ?: [null] as $size) {
                $s = $this->sheet($it->code, $size);
                if (! $s || $s['total_cents'] === null) {
                    continue;
                }
                $last = RecipeCostLog::whereRaw('lower(item_sku) = ?', [mb_strtolower($it->code)])->where('size', (string) $size)->orderByDesc('id')->first();
                if ($last && abs((float) $last->cost_cents - $s['total_cents']) < 0.005 && $cause !== 'manual') {
                    continue;
                }
                $rise = $last && (float) $last->cost_cents > 0 ? ($s['total_cents'] - (float) $last->cost_cents) / (float) $last->cost_cents * 100 : 0.0;
                $breach = $s['food_cost_pct'] !== null && $s['food_cost_pct'] > $s['target_pct'];
                $alert = $last !== null && ($rise >= self::ALERT_RISE_PCT || ($breach && $rise > 0));
                RecipeCostLog::create(['item_sku' => $it->code, 'size' => (string) $size, 'cost_cents' => $s['total_cents'], 'price_cents' => $s['net_price_cents'], 'food_cost_pct' => $s['food_cost_pct'],
                    'cause' => $cause, 'detail' => $detail ? mb_substr($detail, 0, 255) : null, 'alert' => $alert]);
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * Menu items affected by a change in the cost of these stock items: anything whose recipe in force uses them, directly or through a semi-finished item.
     *
     * @param  list<int>  $itemIds
     * @return list<string>
     */
    public function affectedSkus(array $itemIds): array
    {
        $skus = [];
        $frontier = array_values(array_unique($itemIds));
        $seen = [];
        for ($depth = 0; $depth < 6 && $frontier; $depth++) {
            $seen = array_merge($seen, $frontier);
            $next = [];
            $lines = RecipeLine::whereIn('stock_item_id', $frontier)->whereNotNull('recipe_version_id')->pluck('recipe_version_id')->unique();
            foreach (RecipeVersion::whereIn('id', $lines)->get() as $v) {
                if ($this->recipes->versionOn($v->scope_key)?->id !== $v->id) {
                    continue;
                }
                if ($v->scope === 'menu') {
                    $skus[mb_strtolower((string) $v->item_sku)] = $v->item_sku;
                } elseif ($v->stock_item_id && ! in_array((int) $v->stock_item_id, $seen, true)) {
                    $next[] = (int) $v->stock_item_id;
                }
            }
            $frontier = array_values(array_unique($next));
        }

        return array_values($skus);
    }

    public function recalcForStock(array $itemIds, string $cause, ?string $detail = null): int
    {
        $skus = $this->affectedSkus($itemIds);

        return $skus ? $this->recalc($skus, $cause, $detail) : 0;
    }

    /** Called when a stock receipt is posted: the average cost moved. Work is done after the response, once for everything received together. */
    public static function onLedger(StockLedger $row): void
    {
        if ($row->type !== 'receipt' || $row->unit_cost_cents === null) {
            return;
        }
        self::$pending[(int) $row->stock_item_id] = true;
        app()->runningUnitTests() ? self::flushPending() : defer(fn () => self::flushPending(), 'recipe-costing-flush');
    }

    private static function flushPending(): void
    {
        $ids = array_keys(self::$pending);
        self::$pending = [];
        try {
            $ids && app(self::class)->recalcForStock($ids, 'receipt', 'Goods received at a new cost');
        } catch (\Throwable $e) {
            report($e);          // costing must never get in the way of receiving stock
        }
    }

    /** Alerts still worth a look: the latest log row per item and size, when it is flagged. @return list<array<string, mixed>> */
    public function alerts(int $days = 30): array
    {
        $names = ConfigEntry::where('entity', 'item')->pluck('name', 'code');
        $rows = RecipeCostLog::where('created_at', '>=', now()->subDays($days))->orderByDesc('id')->get();
        $out = [];
        foreach ($rows->groupBy(fn ($r) => mb_strtolower($r->item_sku).'|'.$r->size) as $g) {
            $cur = $g->first();
            $prev = RecipeCostLog::whereRaw('lower(item_sku) = ?', [mb_strtolower($cur->item_sku)])->where('size', $cur->size)->where('id', '<', $cur->id)->orderByDesc('id')->first();
            $over = $prev ? ((float) $cur->cost_cents - (float) $prev->cost_cents) / max(0.01, (float) $prev->cost_cents) * 100 : null;
            $out[] = ['sku' => $cur->item_sku, 'name' => $names[$cur->item_sku] ?? $cur->item_sku, 'size' => $cur->size ?: null, 'cost' => (float) $cur->cost_cents, 'previous' => $prev ? (float) $prev->cost_cents : null, 'change_pct' => $over === null ? null : round($over, 1),
                'food_cost_pct' => $cur->food_cost_pct === null ? null : (float) $cur->food_cost_pct, 'cause' => $cur->cause, 'detail' => $cur->detail, 'alert' => (bool) $cur->alert, 'at' => $cur->created_at];
        }
        usort($out, fn ($a, $b) => [$b['alert'], abs($b['change_pct'] ?? 0)] <=> [$a['alert'], abs($a['change_pct'] ?? 0)]);

        return $out;
    }

    // ------------------------------------------------------------------ menu engineering

    /**
     * Stars, plowhorses, puzzles and dogs for closed sales in a period (Kasavana and Smith).
     *  - popular: the item's share of units sold is at least 70% of an even share (100 / number of items);
     *  - profitable: its contribution margin per unit is at least the menu's average margin, weighted by units sold.
     * The price used is what the item really sold for (revenue / units, less the tax inside it); the cost is today's recipe cost.
     *
     * @return array{items: list<array<string, mixed>>, totals: array<string, mixed>, counts: array<string, int>}
     */
    public function engineering(User $u, string $from, string $to, ?int $siteId): array
    {
        $ids = $u->siteIds();
        $sold = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereNotNull('sale_lines.sku')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($ids !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($w) => $w->where('sale_lines.site_id', $siteId))
            ->groupBy('sale_lines.sku', 'sale_lines.size')->selectRaw('sale_lines.sku as sku, sale_lines.size as size, max(sale_lines.name) as name, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as rev')->get();
        $items = [];
        foreach ($sold as $r) {
            $q = (float) $r->q;
            if ($q <= 0) {
                continue;
            }
            $size = ($r->size ?? '') === '' ? null : $r->size;
            $sizeArg = $size;
            $s = $this->sheet($r->sku, $sizeArg, null, (float) $r->rev / $q);
            if (! $s || $s['total_cents'] === null || $s['net_price_cents'] === null) {
                continue;                           // no recipe or an incomplete one: cannot be placed
            }
            $items[] = ['sku' => $r->sku, 'name' => $r->name, 'size' => $size, 'qty' => $q, 'price_cents' => $s['net_price_cents'], 'cost_cents' => $s['total_cents'], 'cm_cents' => $s['margin_cents'],
                'food_cost_pct' => $s['food_cost_pct'], 'revenue_cents' => $s['net_price_cents'] * $q, 'cm_total_cents' => $s['margin_cents'] * $q];
        }
        $n = count($items);
        $units = array_sum(array_column($items, 'qty'));
        $cmTotal = array_sum(array_column($items, 'cm_total_cents'));
        $avgCm = $units > 0 ? $cmTotal / $units : 0.0;
        $popBar = $n > 0 ? 0.7 * (100 / $n) : 0.0;
        $counts = ['star' => 0, 'plowhorse' => 0, 'puzzle' => 0, 'dog' => 0];
        foreach ($items as &$i) {
            $i['mix_pct'] = $units > 0 ? round($i['qty'] / $units * 100, 2) : 0.0;
            $popular = $i['mix_pct'] >= $popBar;
            $profitable = $i['cm_cents'] >= $avgCm;
            $i['popular'] = $popular;
            $i['profitable'] = $profitable;
            $i['class'] = $popular ? ($profitable ? 'star' : 'plowhorse') : ($profitable ? 'puzzle' : 'dog');
            $i['advice'] = self::ADVICE[$i['class']];
            $counts[$i['class']]++;
        }
        unset($i);
        usort($items, fn ($a, $b) => $b['cm_total_cents'] <=> $a['cm_total_cents']);

        return ['items' => $items, 'counts' => $counts, 'totals' => ['items' => $n, 'units' => $units, 'avg_cm_cents' => round($avgCm, 2), 'pop_bar_pct' => round($popBar, 2), 'cm_total_cents' => round($cmTotal, 2),
            'revenue_cents' => round(array_sum(array_column($items, 'revenue_cents')), 2)]];
    }

    public const ADVICE = [
        'star' => 'Keep it, feature it and protect its quality and cost.',
        'plowhorse' => 'Popular but thin margin: raise the price a little, trim the portion or cost, or pair it with a high-margin side.',
        'puzzle' => 'Good margin but few buy it: promote it, rename or reposition it on the menu, or train staff to suggest it.',
        'dog' => 'Neither popular nor profitable: rework the recipe or drop it.',
    ];
}
