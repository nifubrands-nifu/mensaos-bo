<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Menu pricing: every menu item with its recipe cost, food cost %, mark-up and theoretical profit as a category tree, bulk price changes,
 * and a simulator that asks "if food costs rise or fall by X, what happens to margins and what would the prices have to be?".
 *
 * Prices are those of one price list (tax included). Cost is the recipe cost (ingredients, packaging and overhead). Food cost % is food and packaging
 * over the price without tax. Mark-up is price without tax over food cost; theoretical profit is price without tax less the whole cost.
 */
class MenuPricingService
{
    public const POLICIES = [
        'keep' => 'Keep today\'s prices (see what the cost change does to margin)',
        'hold_pct' => 'Keep each item\'s food cost % as it is today',
        'hold_markup' => 'Keep each item\'s mark-up % as it is today',
        'target' => 'Price every item for its target food cost %',
    ];

    public function lists()
    {
        return ConfigEntry::where('entity', 'price_list')->where('is_active', true)->orderByDesc('data->priority')->orderBy('name')->get();
    }

    private static function key(string $sku, ?string $size): string
    {
        return mb_strtolower($sku).'|'.mb_strtolower((string) $size);
    }

    /** @return array<string, float> "sku|size" => price (tax included) on the list */
    private function priceMap(?ConfigEntry $list): array
    {
        $out = [];
        if (! $list) {
            return $out;
        }
        foreach (ConfigEntry::where('entity', 'list_price')->where('is_active', true)->get() as $r) {
            if (($r->data['price_list'] ?? null) === $list->code && (float) ($r->data['price'] ?? 0) > 0) {
                $out[self::key((string) ($r->data['sku'] ?? ''), $r->data['size'] ?? null)] = (float) $r->data['price'];
            }
        }

        return $out;
    }

    /**
     * One row per menu item and size.
     *
     * @param  ?array{global?: float, items?: array<int, float>}  $sim  what-if cost multipliers; null = real costs
     * @return list<array<string, mixed>>
     */
    public function rows(?ConfigEntry $list, ?array $sim = null, ?string $search = null): array
    {
        $rc = app(RecipeCostingService::class);
        $recipes = app(RecipeService::class);
        $rc->simulate($sim);
        $prices = $this->priceMap($list);
        $have = RecipeVersion::where('scope', 'menu')->pluck('item_sku')->map(fn ($s) => mb_strtolower($s))->unique()->flip();
        $out = [];
        try {
            foreach (ConfigEntry::where('entity', 'item')->where('is_active', true)->orderBy('name')->get() as $it) {
                if (! isset($have[mb_strtolower($it->code)])) {
                    continue;
                }
                if ($search && ! str_contains(mb_strtolower($it->name.' '.$it->code), mb_strtolower($search))) {
                    continue;
                }
                foreach ($recipes->sizesOf($it->code) ?: [null] as $size) {
                    $pk = self::key($it->code, $size);
                    $key = isset($prices[$pk]) ? $pk : (isset($prices[self::key($it->code, null)]) ? self::key($it->code, null) : null);
                    $gross = $key ? $prices[$key] * 100 : null;
                    $s = $rc->sheet($it->code, $size, null, $gross);
                    if (! $s) {
                        continue;
                    }
                    $out[] = $this->metrics($s, $gross) + ['sku' => $it->code, 'size' => $size, 'name' => $it->name, 'categories' => array_values((array) ($it->data['categories'] ?? [])),
                        'price_key' => $key, 'complete' => $s['complete'], 'target_pct' => (float) $s['target_pct']];
                }
            }
        } finally {
            $rc->simulate(null);
        }

        return $out;
    }

    /** The money figures of a sheet at a price (tax included, in cents; null = no price). */
    private function metrics(array $s, ?float $gross): array
    {
        $food = $s['ingredients_cents'] === null ? null : (float) $s['ingredients_cents'] + (float) $s['packaging_cents'];
        $total = $s['total_cents'] === null ? null : (float) $s['total_cents'];
        $vat = (float) $s['settings']->vat_pct;

        return self::figures($food, $total, $gross, $vat);
    }

    public static function figures(?float $food, ?float $total, ?float $gross, float $vat): array
    {
        $net = $gross === null ? null : $gross / (1 + $vat / 100);

        return ['vat_pct' => $vat, 'price_cents' => $gross === null ? null : round($gross, 2), 'net_cents' => $net === null ? null : round($net, 2), 'food_cents' => $food === null ? null : round($food, 2), 'total_cents' => $total === null ? null : round($total, 2),
            'food_pct' => ($food !== null && $net) ? round($food / $net * 100, 1) : null,
            'markup_cents' => ($food !== null && $net !== null) ? round($net - $food, 2) : null,
            'markup_pct' => ($food && $net !== null) ? round(($net - $food) / $food * 100, 1) : null,
            'profit_cents' => ($total !== null && $net !== null) ? round($net - $total, 2) : null,
            'profit_pct' => ($total !== null && $net) ? round(($net - $total) / $net * 100, 1) : null];
    }

    /**
     * The menu tree: categories (nested as set up) with their items, and totals per branch.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{tree: list<array<string, mixed>>, all: array<string, mixed>}
     */
    public function tree(array $rows): array
    {
        $cats = ConfigEntry::where('entity', 'category')->where('is_active', true)->get();
        $by = [];
        foreach ($cats as $c) {
            $by[mb_strtolower($c->code)] = ['code' => $c->code, 'name' => $c->name, 'parent' => mb_strtolower((string) ($c->data['parent'] ?? '')), 'pos' => (int) ($c->data['position'] ?? 0), 'children' => [], 'rows' => []];
        }
        $by['_none'] = ['code' => '', 'name' => 'Not in a category', 'parent' => '', 'pos' => 99999, 'children' => [], 'rows' => []];
        foreach ($rows as $r) {
            $placed = false;
            foreach ($r['categories'] as $cc) {
                if (isset($by[mb_strtolower($cc)])) {
                    $by[mb_strtolower($cc)]['rows'][] = $r;
                    $placed = true;
                }
            }
            $placed || $by['_none']['rows'][] = $r;
        }
        $roots = [];
        foreach ($by as $k => &$n) {
            if ($n['parent'] !== '' && isset($by[$n['parent']]) && $n['parent'] !== $k) {
                $by[$n['parent']]['children'][] = &$n;
            } else {
                $roots[] = &$n;
            }
        }
        unset($n);
        $roots = $this->finish($roots);

        return ['tree' => $roots, 'all' => self::summary($rows)];
    }

    private function finish(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $n['children'] = $this->finish($n['children']);
            $mine = $n['rows'];
            $all = $mine;
            foreach ($n['children'] as $c) {
                $all = array_merge($all, $c['all_rows']);
            }
            $n['all_rows'] = $all;
            $n['summary'] = self::summary($all);
            if ($all) {
                $out[] = $n;
            }
        }
        usort($out, fn ($a, $b) => [$a['pos'], mb_strtolower($a['name'])] <=> [$b['pos'], mb_strtolower($b['name'])]);

        return $out;
    }

    public static function summary(array $rows): array
    {
        $uniq = [];
        foreach ($rows as $r) {
            $uniq[$r['sku'].'|'.$r['size']] = $r;
        }
        $c = collect($uniq);
        $f = fn (string $k) => $c->pluck($k)->filter(fn ($x) => $x !== null);

        return ['items' => $c->count(), 'avg_food_pct' => $f('food_pct')->isEmpty() ? null : round($f('food_pct')->avg(), 1), 'avg_markup_pct' => $f('markup_pct')->isEmpty() ? null : round($f('markup_pct')->avg(), 1),
            'profit_cents' => $f('profit_cents')->isEmpty() ? null : round($f('profit_cents')->sum(), 2), 'avg_profit_cents' => $f('profit_cents')->isEmpty() ? null : round($f('profit_cents')->avg(), 2)];
    }

    /** Items made in house with what a unit costs and how many menu items depend on them. */
    public function semiFinished(?array $sim = null): array
    {
        $r = app(RecipeService::class);
        $r->simulate($sim);
        $out = [];

        try {
            foreach (StockItem::where('item_type', 'semi_finished')->orderBy('name')->limit(300)->get() as $i) {
                $v = $r->versionOn('stock:'.$i->id);
                $f = $r->stockFacts($i);
                $out[] = ['id' => $i->id, 'code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'cost_cents' => $f['cost'] === null ? null : round($f['cost'], 2), 'yield' => $v?->yield_qty ? (float) $v->yield_qty : null,
                    'used_in' => count(array_filter($r->whereUsed($i->id), fn ($u) => $u['kind'] === 'Menu item'))];
            }
        } finally {
            $r->simulate(null);
        }

        return $out;
    }

    /** Stock items that appear in recipes: what the simulator can change. */
    public function ingredients(): array
    {
        $ids = DB::table('recipe_lines')->distinct()->pluck('stock_item_id');

        return StockItem::whereIn('id', $ids)->orderBy('name')->get(['id', 'code', 'name', 'unit', 'item_type'])->all();
    }

    /**
     * What happens if costs change. before = real costs; after = what-if costs; the new price follows the policy.
     *
     * @param  array{global_pct?: mixed, items?: array<int|string, mixed>, policy?: string, round?: mixed, target_pct?: mixed}  $in
     * @return array{rows: list<array<string, mixed>>, sum: array<string, mixed>}
     */
    public function simulate(?ConfigEntry $list, array $in): array
    {
        $global = $in['global_pct'] ?? 0;
        if ($global !== '' && $global !== null && (! is_numeric($global) || (float) $global < -90 || (float) $global > 500)) {
            throw ValidationException::withMessages(['global_pct' => 'Enter the change in food cost as a percentage between -90 and 500.']);
        }
        $pairs = (array) ($in['items'] ?? []);
        foreach ((array) ($in['pick'] ?? []) as $i => $id) {                  // the form sends ingredient and percentage as two lists
            if ($id !== '' && $id !== null) {
                $pairs[(int) $id] = ((array) ($in['pct'] ?? []))[$i] ?? '';
            }
        }
        $items = [];
        foreach ($pairs as $id => $pct) {
            if ($pct === '' || $pct === null) {
                continue;
            }
            if (! is_numeric($pct) || (float) $pct < -90 || (float) $pct > 500) {
                throw ValidationException::withMessages(['items' => 'Each ingredient change must be a percentage between -90 and 500.']);
            }
            (float) $pct != 0.0 && $items[(int) $id] = 1 + (float) $pct / 100;
        }
        $policy = isset(self::POLICIES[$in['policy'] ?? '']) ? $in['policy'] : 'keep';
        $step = max(0.0, min(1000.0, (float) ($in['round'] ?? 0)));
        $targetIn = $in['target_pct'] ?? '';
        if ($targetIn !== '' && $targetIn !== null && (! is_numeric($targetIn) || (float) $targetIn <= 0 || (float) $targetIn >= 100)) {
            throw ValidationException::withMessages(['target_pct' => 'The target food cost % must be between 0 and 100.']);
        }
        $sim = ['global' => 1 + (float) ($global ?: 0) / 100, 'items' => $items];
        $before = collect($this->rows($list))->keyBy(fn ($r) => $r['sku'].'|'.$r['size']);
        $after = $this->rows($list, $sim);
        $rows = [];
        foreach ($after as $a) {
            $b = $before[$a['sku'].'|'.$a['size']] ?? null;
            if (! $b) {
                continue;
            }
            $new = $a['price_cents'];
            $vat = (float) $a['vat_pct'];
            if ($a['food_cents'] !== null && $b['price_cents'] !== null) {
                $target = ($targetIn !== '' && $targetIn !== null) ? (float) $targetIn : (float) $b['target_pct'];
                $net = match ($policy) {
                    'hold_pct' => $b['food_pct'] ? $a['food_cents'] / ($b['food_pct'] / 100) : null,
                    'hold_markup' => $b['markup_pct'] !== null ? $a['food_cents'] * (1 + $b['markup_pct'] / 100) : null,
                    'target' => $target > 0 ? $a['food_cents'] / ($target / 100) : null,
                    default => null,
                };
                if ($net !== null) {
                    $p = $net * (1 + $vat / 100) / 100;                         // whole currency units
                    $p = $step > 0 ? ceil(round($p / $step, 6)) * $step : round($p, 2);
                    $new = round($p * 100, 2);
                }
            }
            $m = self::figures($a['food_cents'], $a['total_cents'], $new, $vat);
            $rows[] = ['sku' => $a['sku'], 'size' => $a['size'], 'name' => $a['name'], 'categories' => $a['categories'], 'price_key' => $a['price_key'], 'before' => $b, 'after' => $m,
                'price_change_pct' => ($b['price_cents'] && $new !== null) ? round(($new - $b['price_cents']) / $b['price_cents'] * 100, 1) : null, 'changed' => $b['price_cents'] !== null && $new !== null && abs($new - $b['price_cents']) >= 0.5];
        }
        $sum = ['items' => count($rows), 'changed' => count(array_filter($rows, fn ($r) => $r['changed'])), 'before' => self::summary(array_map(fn ($r) => $r['before'] + ['sku' => $r['sku'], 'size' => $r['size']], $rows)),
            'after' => self::summary(array_map(fn ($r) => $r['after'] + ['sku' => $r['sku'], 'size' => $r['size']], $rows)), 'policy' => $policy];

        return ['rows' => $rows, 'sum' => $sum];
    }

    /**
     * Writes new prices onto a price list: "sku|size" (the list's own row) => price in whole currency units, tax included.
     *
     * @return int prices changed
     */
    public function applyPrices(User $by, ConfigEntry $list, array $prices, string $why): int
    {
        $svc = app(PriceListService::class);
        $new = [];
        $n = 0;
        foreach ($svc->rows($list) as $r) {
            $sku = (string) $r->data['sku'];
            $sz = (string) ($r->data['size'] ?? '');
            $old = (float) $r->data['price'];
            $price = $old;
            $k = self::key($sku, $sz);
            if (isset($prices[$k]) && is_numeric($prices[$k]) && (float) $prices[$k] > 0 && abs((float) $prices[$k] - $old) >= 0.005) {
                $price = round((float) $prices[$k], 2);
                $n++;
            }
            $new[] = $sku.', '.$sz.', '.number_format($price, 2, '.', '');
        }
        if ($n) {
            $svc->save($by, $list, implode("\n", $new));
            Audit::record('prices.simulator', 'price_list', $list->code, null, ['changed' => $n, 'why' => mb_substr($why, 0, 200)]);
        }

        return $n;
    }
}
