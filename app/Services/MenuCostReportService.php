<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Recipe, menu and costing reports. Same result shape as StockReportService (it delegates here), so they get the same screen,
 * CSV export, saved reports and report builder. Money is in cents.
 */
class MenuCostReportService
{
    public const TYPES = [
        'recipe_cost' => ['Recipe cost report', 'Every costed menu item and size: ingredients, packaging, overhead, total cost, net selling price, food cost % and margin, at today\'s ingredient costs.', []],
        'ingredient_cost' => ['Ingredient cost report', 'Every stock item with its current cost per unit (booked average, last purchase, cheapest agreed supplier price), what is on hand, and how many recipe lines use it.', ['site']],
        'menu_profitability' => ['Menu profitability', 'For what was sold in the period: sales without tax, cost, contribution margin, margin % and each item\'s share of the total margin, most profitable first.', ['site', 'from', 'to']],
        'food_cost_pct' => ['Food cost percentage', 'Food cost % for the food that was sold, by category and in total, against the target set on each recipe.', ['site', 'from', 'to']],
        'beverage_cost_pct' => ['Beverage cost percentage', 'Beverage cost % (pour cost) for the drinks that were sold, by category and in total, against the target set on each recipe.', ['site', 'from', 'to']],
        'menu_matrix' => ['Menu engineering matrix', 'Each item placed as a Star, Plowhorse, Puzzle or Dog from its popularity (share of units sold) and its profitability (margin per unit against the menu average), with what to do about it.', ['site', 'from', 'to']],
        'price_variance' => ['Ingredient price variance', 'What was paid for each ingredient in the period against the price before it (the standard): price variance per unit, in percent and in money on the quantity bought.', ['site', 'from', 'to']],
        'costing_wac' => ['Weighted average costing', 'Per item, on the moving weighted average the books are kept on: what was used in the period, what is left, and the average cost per unit.', ['site', 'storage', 'from', 'to']],
        'costing_fifo' => ['FIFO costing', 'Per item, the same movements costed first in, first out: what was used, what is left, and how that differs from the average.', ['site', 'storage', 'from', 'to']],
        'theoretical_consumption' => ['Theoretical consumption', 'What the sales of the period should have used according to the recipes, per stock item, with its cost and share of the total.', ['site', 'from', 'to']],
        'actual_consumption' => ['Actual consumption', 'What really left stock in the period, from the stock movements: used in production, wasted, replaced, expensed, and count and adjustment losses, with the cost.', ['site', 'from', 'to']],
        'portion_variance' => ['Portion variance', 'Where counted use differs from what the recipes say: the variance in quantity, percent and money, and what it comes to in portions of the dishes that use the item.', ['site', 'from', 'to']],
        'recipe_cost_changes' => ['Recipe cost changes', 'Menu items whose recipe cost changed in the period, from the first to the latest cost, how many times, and what caused the latest change.', ['from', 'to']],
        'menu_cm' => ['Menu contribution margin', 'Margin per portion of every costed menu item (net price less total cost) with the units sold in the period and the total margin they made.', ['site', 'from', 'to']],
    ];

    private const BEVERAGE = '/drink|beverage|bar\b|wine|beer|lager|cider|coffee|tea\b|juice|cocktail|spirit|liquor|whisk|vodka|gin\b|rum\b|soft|water|soda|smoothie|shake|mocktail/i';
    private const USED = ['production_use', 'waste', 'substitution', 'count', 'adjustment', 'return_out', 'issue_expense'];

    public function __construct(private readonly RecipeCostingService $costing, private readonly RecipeService $recipes) {}

    // ------------------------------------------------------------ plumbing

    private function sites(User $u, array $p): ?array
    {
        $one = isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
        if ($one) {
            if (! $u->canSeeSite($one)) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }

            return [$one];
        }

        return $u->siteIds();
    }

    private function one(array $p): ?int
    {
        return isset($p['site']) && $p['site'] !== '' ? (int) $p['site'] : null;
    }

    private function date(array $p, string $key, string $default): string
    {
        $v = (string) ($p[$key] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? $v : $default;
    }

    private function range(array $p): array
    {
        $from = $this->date($p, 'from', now()->subDays(29)->toDateString());
        $to = $this->date($p, 'to', now()->toDateString());
        if ($from > $to) {
            throw ValidationException::withMessages(['from' => 'The start date is after the end date.']);
        }

        return [$from, $to];
    }

    private function isBeverage(?string $category): bool
    {
        $custom = trim((string) Setting::get('beverage_categories'));
        if ($custom !== '') {
            $list = array_map(fn ($c) => mb_strtolower(trim($c)), explode(',', $custom));

            return in_array(mb_strtolower(trim((string) $category)), $list, true);
        }

        return (bool) preg_match(self::BEVERAGE, (string) $category);
    }

    /** Closed sales grouped by item and size, each costed from its recipe. @return list<array<string, mixed>> */
    private function sold(User $u, array $p, string $from, string $to): array
    {
        $ids = $u->siteIds();
        $one = $this->one($p);
        if ($one && ! $u->canSeeSite($one)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $rows = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereNotNull('sale_lines.sku')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($ids !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $ids))->when($one, fn ($w) => $w->where('sale_lines.site_id', $one))
            ->groupBy('sale_lines.sku', 'sale_lines.size')
            ->selectRaw('sale_lines.sku as sku, sale_lines.size as size, max(sale_lines.name) as name, max(sale_lines.category) as category, sum(sale_lines.qty) as q, sum(sale_lines.total_cents) as rev')->get();
        $out = [];
        foreach ($rows as $r) {
            $q = (float) $r->q;
            if ($q <= 0) {
                continue;
            }
            $size = ($r->size ?? '') === '' ? null : $r->size;
            $s = $this->costing->sheet((string) $r->sku, $size, null, (float) $r->rev / $q);
            if (! $s || $s['total_cents'] === null || $s['net_price_cents'] === null) {
                continue;
            }
            $food = (float) $s['ingredients_cents'] + (float) $s['packaging_cents'];
            $out[] = ['sku' => (string) $r->sku, 'size' => $size, 'name' => (string) $r->name, 'category' => (string) $r->category, 'qty' => $q, 'net_unit' => (float) $s['net_price_cents'],
                'food_unit' => $food, 'total_unit' => (float) $s['total_cents'], 'cm_unit' => (float) $s['margin_cents'], 'target' => (float) $s['target_pct'],
                'net' => (float) $s['net_price_cents'] * $q, 'food' => $food * $q, 'total' => (float) $s['total_cents'] * $q, 'cm' => (float) $s['margin_cents'] * $q];
        }

        return $out;
    }

    private function label(string $name, ?string $size): string
    {
        return $name.($size ? ' ('.$size.')' : '');
    }

    // ------------------------------------------------------------ entry point

    public function run(User $u, string $type, array $p): array
    {
        return $this->{lcfirst(str_replace('_', '', ucwords($type, '_')))}($u, $p);
    }

    // ------------------------------------------------------------ recipes and ingredients

    private function recipeCost(User $u, array $p): array
    {
        $rows = [];
        foreach ($this->costing->overview() as $s) {
            $rows[] = ['item' => $s['name'], 'size' => (string) $s['size'], 'ingredients' => $s['ingredients_cents'], 'packaging' => $s['packaging_cents'], 'overhead' => $s['overhead_cents'], 'total' => $s['total_cents'],
                'net_price' => $s['net_price_cents'], 'food_pct' => $s['food_cost_pct'], 'target' => $s['target_pct'], 'margin' => $s['margin_cents'], 'margin_pct' => $s['margin_pct'],
                'status' => $s['complete'] ? ($s['net_price_cents'] === null ? 'No price' : ($s['food_cost_pct'] !== null && $s['food_cost_pct'] > $s['target_pct'] ? 'Over target' : 'OK')) : 'Ingredient without a cost'];
        }

        return ['columns' => ['item' => ['Menu item', 'text'], 'size' => ['Size', 'text'], 'ingredients' => ['Ingredients', 'money'], 'packaging' => ['Packaging', 'money'], 'overhead' => ['Overhead', 'money'], 'total' => ['Total cost', 'money'],
            'net_price' => ['Net price', 'money'], 'food_pct' => ['Food cost %', 'pct'], 'target' => ['Target %', 'pct'], 'margin' => ['Margin', 'money'], 'margin_pct' => ['Margin %', 'pct'], 'status' => ['Status', 'text']],
            'rows' => $rows, 'note' => 'Per portion, at ingredient costs as of now. Food cost % is ingredients and packaging against the price without tax; total cost adds the overhead set on the recipe.'];
    }

    private function agreed(SupplierPriceService $svc, int $id): ?float
    {
        try {
            return $svc->agreedToday($id);
        } catch (\Throwable $e) {
            return null;        // agreed prices are optional here
        }
    }

    private function ingredientCost(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        $used = DB::table('recipe_lines')->groupBy('stock_item_id')->selectRaw('stock_item_id as id, count(*) as n')->pluck('n', 'id');
        $onHand = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->groupBy('stock_item_id')->selectRaw('stock_item_id as id, sum(qty) as q')->pluck('q', 'id');
        $last = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->where('type', 'receipt')->where('qty', '>', 0)->whereNotNull('unit_cost_cents')->orderBy('id')->get(['stock_item_id', 'unit_cost_cents'])->groupBy('stock_item_id')->map(fn ($g) => (float) $g->last()->unit_cost_cents);
        $agreed = app(SupplierPriceService::class);
        $rows = [];
        foreach (StockItem::orderBy('name')->get() as $i) {
            $unit = CostMethodService::unitCost('mwac', $i->id, $sites);
            $qty = round((float) ($onHand[$i->id] ?? 0), 3);
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'avg' => $unit, 'last' => $last[$i->id] ?? null, 'agreed' => $this->agreed($agreed, $i->id), 'on_hand' => $qty,
                'value' => $unit === null ? null : round($qty * $unit), 'recipes' => (int) ($used[$i->id] ?? 0)];
        }

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'avg' => ['Average cost', 'money'], 'last' => ['Last purchase', 'money'], 'agreed' => ['Cheapest agreed price', 'money'],
            'on_hand' => ['On hand', 'qty'], 'value' => ['Stock value', 'money'], 'recipes' => ['Recipe lines using it', 'qty']], 'rows' => $rows,
            'note' => 'Average cost is the moving weighted average the books carry. The recipes cost on it, or on the cheapest agreed supplier price when the costing basis in Settings is set to supplier prices.'];
    }

    // ------------------------------------------------------------ sales-based

    private function menuProfitability(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $sold = $this->sold($u, $p, $from, $to);
        $cm = array_sum(array_column($sold, 'cm'));
        usort($sold, fn ($a, $b) => $b['cm'] <=> $a['cm']);
        $rows = [];
        foreach ($sold as $s) {
            $rows[] = ['item' => $this->label($s['name'], $s['size']), 'category' => $s['category'], 'qty' => $s['qty'], 'sales' => round($s['net']), 'cost' => round($s['total']), 'cm' => round($s['cm']),
                'cm_unit' => round($s['cm_unit']), 'cm_pct' => $s['net'] > 0 ? round($s['cm'] / $s['net'] * 100, 1) : null, 'share' => $cm != 0.0 ? round($s['cm'] / $cm * 100, 1) : null];
        }
        if ($rows) {
            $net = array_sum(array_column($sold, 'net'));
            $rows[] = ['item' => 'TOTAL', 'category' => '', 'qty' => array_sum(array_column($sold, 'qty')), 'sales' => round($net), 'cost' => round(array_sum(array_column($sold, 'total'))), 'cm' => round($cm),
                'cm_unit' => null, 'cm_pct' => $net > 0 ? round($cm / $net * 100, 1) : null, 'share' => 100.0];
        }

        return ['columns' => ['item' => ['Menu item', 'text'], 'category' => ['Category', 'text'], 'qty' => ['Sold', 'qty'], 'sales' => ['Sales (no tax)', 'money'], 'cost' => ['Total cost', 'money'], 'cm' => ['Contribution margin', 'money'],
            'cm_unit' => ['Margin per portion', 'money'], 'cm_pct' => ['Margin %', 'pct'], 'share' => ['Share of margin %', 'pct']], 'rows' => $rows,
            'note' => 'Sales are what the items really sold for, less the tax inside them; cost is the recipe cost today including packaging and overhead. Items without a complete recipe are left out.'];
    }

    private function costPct(User $u, array $p, bool $beverage): array
    {
        [$from, $to] = $this->range($p);
        $groups = [];
        foreach ($this->sold($u, $p, $from, $to) as $s) {
            if ($this->isBeverage($s['category']) !== $beverage) {
                continue;
            }
            $g = &$groups[$s['category'] !== '' ? $s['category'] : 'Uncategorised'];
            $g ??= ['sales' => 0.0, 'cost' => 0.0, 'qty' => 0.0, 'wt' => 0.0];
            $g['sales'] += $s['net'];
            $g['cost'] += $s['food'];
            $g['qty'] += $s['qty'];
            $g['wt'] += $s['target'] * $s['net'];
            unset($g);
        }
        ksort($groups);
        $rows = [];
        $tot = ['sales' => 0.0, 'cost' => 0.0, 'qty' => 0.0, 'wt' => 0.0];
        foreach ($groups as $cat => $g) {
            $rows[] = $this->pctRow($cat, $g);
            foreach ($tot as $k => $_) {
                $tot[$k] += $g[$k];
            }
        }
        $rows && $rows[] = $this->pctRow('TOTAL', $tot);
        $word = $beverage ? 'Beverage' : 'Food';

        return ['columns' => ['category' => ['Category', 'text'], 'qty' => ['Sold', 'qty'], 'sales' => ['Sales (no tax)', 'money'], 'cost' => [$word.' cost', 'money'], 'pct' => [$word.' cost %', 'pct'], 'target' => ['Target %', 'pct'],
            'diff' => ['Over (+) / under (-) target, points', 'pct'], 'over' => ['Cost above target', 'money']], 'rows' => $rows,
            'note' => $word.' cost is the ingredients and packaging of the portions sold, at today\'s costs, against sales without tax. '.($beverage ? 'Categories count as beverages when their name has a word like drink, wine, beer, coffee or juice; set "beverage_categories" (comma list) in Settings to choose them exactly.' : 'Categories that count as beverages are reported separately.').' Theoretical, from recipes; it is not what the counts say was used.'];
    }

    private function pctRow(string $cat, array $g): array
    {
        $pct = $g['sales'] > 0 ? round($g['cost'] / $g['sales'] * 100, 1) : null;
        $target = $g['sales'] > 0 ? round($g['wt'] / $g['sales'], 1) : null;

        return ['category' => $cat, 'qty' => $g['qty'], 'sales' => round($g['sales']), 'cost' => round($g['cost']), 'pct' => $pct, 'target' => $target, 'diff' => $pct !== null && $target !== null ? round($pct - $target, 1) : null,
            'over' => $pct !== null && $target !== null ? round($g['cost'] - $g['sales'] * $target / 100) : null];
    }

    private function foodCostPct(User $u, array $p): array
    {
        return $this->costPct($u, $p, false);
    }

    private function beverageCostPct(User $u, array $p): array
    {
        return $this->costPct($u, $p, true);
    }

    private function menuMatrix(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $e = $this->costing->engineering($u, $from, $to, $this->one($p));
        $rows = [];
        foreach ($e['items'] as $i) {
            $rows[] = ['class' => ucfirst($i['class']), 'item' => $this->label($i['name'], $i['size']), 'qty' => $i['qty'], 'mix' => $i['mix_pct'], 'popular' => $i['popular'] ? 'Yes' : 'No', 'price' => round($i['price_cents']), 'cost' => round($i['cost_cents']),
                'cm' => round($i['cm_cents']), 'profitable' => $i['profitable'] ? 'Yes' : 'No', 'cm_total' => round($i['cm_total_cents']), 'advice' => $i['advice']];
        }
        $t = $e['totals'];

        return ['columns' => ['class' => ['Class', 'text'], 'item' => ['Menu item', 'text'], 'qty' => ['Sold', 'qty'], 'mix' => ['Sales mix %', 'pct'], 'popular' => ['Popular', 'text'], 'price' => ['Net price', 'money'], 'cost' => ['Total cost', 'money'],
            'cm' => ['Margin per portion', 'money'], 'profitable' => ['Profitable', 'text'], 'cm_total' => ['Total margin', 'money'], 'advice' => ['What to do', 'text']], 'rows' => $rows,
            'note' => 'Popular means at least '.$t['pop_bar_pct'].'% of units sold (70% of an even share across '.$t['items'].' items). Profitable means a margin per portion of at least the menu average, '.number_format($t['avg_cm_cents'] / 100, 2).', weighted by units sold.'];
    }

    private function menuCm(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $qty = [];
        foreach ($this->sold($u, $p, $from, $to) as $s) {
            $qty[mb_strtolower($s['sku']).'|'.$s['size']] = $s['qty'];
        }
        $rows = [];
        foreach ($this->costing->overview() as $s) {
            $q = $qty[mb_strtolower($s['sku']).'|'.$s['size']] ?? 0.0;
            $rows[] = ['item' => $s['name'], 'size' => (string) $s['size'], 'net_price' => $s['net_price_cents'], 'cost' => $s['total_cents'], 'cm' => $s['margin_cents'], 'cm_pct' => $s['margin_pct'], 'qty' => $q,
                'cm_total' => $s['margin_cents'] === null ? null : round($s['margin_cents'] * $q)];
        }
        usort($rows, fn ($a, $b) => ($b['cm_total'] ?? 0) <=> ($a['cm_total'] ?? 0) ?: ($b['cm'] ?? 0) <=> ($a['cm'] ?? 0));

        return ['columns' => ['item' => ['Menu item', 'text'], 'size' => ['Size', 'text'], 'net_price' => ['Net price', 'money'], 'cost' => ['Total cost', 'money'], 'cm' => ['Margin per portion', 'money'], 'cm_pct' => ['Margin %', 'pct'],
            'qty' => ['Sold in period', 'qty'], 'cm_total' => ['Total margin in period', 'money']], 'rows' => $rows,
            'note' => 'Margin per portion is the list price less tax, less the total recipe cost, for every costed item, sold or not. Total margin multiplies it by the units sold in the period.'];
    }

    // ------------------------------------------------------------ purchase prices and cost methods

    private function priceVariance(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $base = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->where('type', 'receipt')->where('qty', '>', 0)->whereNotNull('unit_cost_cents')
            ->where('created_at', '<', $from.' 00:00:00')->orderBy('id')->get(['stock_item_id', 'unit_cost_cents'])->groupBy('stock_item_id')->map(fn ($g) => (float) $g->last()->unit_cost_cents);
        $in = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->where('type', 'receipt')->where('qty', '>', 0)->whereNotNull('unit_cost_cents')
            ->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->orderBy('id')->get(['stock_item_id', 'qty', 'unit_cost_cents'])->groupBy('stock_item_id');
        $items = StockItem::all()->keyBy('id');
        $rows = [];
        foreach ($in as $id => $g) {
            $qty = $g->sum(fn ($x) => (float) $x->qty);
            $paid = $g->sum(fn ($x) => (float) $x->qty * (float) $x->unit_cost_cents);
            $avg = $qty > 0 ? $paid / $qty : 0.0;
            $std = $base[$id] ?? (float) $g->first()->unit_cost_cents;
            $var = $avg - $std;
            $i = $items[$id] ?? null;
            $rows[] = ['code' => $i?->code, 'item' => $i?->name, 'unit' => $i?->unit, 'qty' => round($qty, 3), 'standard' => $std, 'paid' => round($avg, 2), 'var_unit' => round($var, 2),
                'var_pct' => $std > 0 ? round($var / $std * 100, 1) : null, 'var_value' => round($var * $qty), 'basis' => isset($base[$id]) ? 'Price before the period' : 'First purchase in the period'];
        }
        usort($rows, fn ($a, $b) => abs($b['var_value']) <=> abs($a['var_value']));
        $rows && $rows[] = ['code' => '', 'item' => 'TOTAL', 'unit' => '', 'qty' => null, 'standard' => null, 'paid' => null, 'var_unit' => null, 'var_pct' => null, 'var_value' => array_sum(array_column($rows, 'var_value')), 'basis' => ''];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['Bought', 'qty'], 'standard' => ['Standard price', 'money'], 'paid' => ['Average paid', 'money'], 'var_unit' => ['Variance per unit', 'money'],
            'var_pct' => ['Variance %', 'pct'], 'var_value' => ['Variance value', 'money'], 'basis' => ['Standard taken from', 'text']], 'rows' => $rows,
            'note' => 'A positive variance means the item cost more than before. Standard is the last purchase price before the period (the first purchase in the period when there was none). Value is variance per unit times the quantity bought.'];
    }

    private function costMethodRows(User $u, array $p, string $method): array
    {
        $sites = $this->sites($u, $p);
        $storageId = isset($p['storage']) && $p['storage'] !== '' ? (int) $p['storage'] : null;
        if ($storageId && ! \App\Models\Storage::where('id', $storageId)->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->exists()) {
            throw new ApiError('That storage is not available to you.', 'FORBIDDEN', 403);
        }
        [$from, $to] = $this->range($p);
        $items = StockItem::all()->keyBy('id');
        $rows = [];
        foreach (CostMethodService::compare($sites, $storageId, $from, $to, self::USED) as $id => $c) {
            $i = $items[$id] ?? null;
            if (! $i || (abs($c['close_qty']) < 0.0005 && $c['used_qty'] < 0.0005)) {
                continue;
            }
            $unit = abs($c['close_qty']) > 0.0005 ? $c['close'][$method] / $c['close_qty'] : null;
            $usedUnit = $c['used_qty'] > 0.0005 ? $c['used'][$method] / $c['used_qty'] : null;
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'open_qty' => round($c['open_qty'], 3), 'used_qty' => round($c['used_qty'], 3), 'used_cost' => round($c['used'][$method]), 'used_unit' => $usedUnit === null ? null : round($usedUnit, 2),
                'close_qty' => round($c['close_qty'], 3), 'close_value' => round($c['close'][$method]), 'close_unit' => $unit === null ? null : round($unit, 2),
                'vs_used' => round($c['used'][$method] - $c['used']['mwac']), 'vs_value' => round($c['close'][$method] - $c['close']['mwac'])];
        }
        usort($rows, fn ($a, $b) => $a['item'] <=> $b['item']);
        if ($rows) {
            $tot = ['code' => '', 'item' => 'TOTAL', 'unit' => '', 'open_qty' => null, 'used_qty' => null, 'used_unit' => null, 'close_qty' => null, 'close_unit' => null];
            foreach (['used_cost', 'close_value', 'vs_used', 'vs_value'] as $k) {
                $tot[$k] = array_sum(array_column($rows, $k));
            }
            $rows[] = $tot;
        }
        $label = CostMethodService::METHODS[$method][0];
        $vs = $method === 'mwac' ? [] : ['vs_used' => ['Cost used vs average', 'money'], 'vs_value' => ['Value vs average', 'money']];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'open_qty' => ['Opening qty', 'qty'], 'used_qty' => ['Used', 'qty'], 'used_cost' => ['Cost used: '.$label, 'money'], 'used_unit' => ['Cost per unit used', 'money'],
            'close_qty' => ['On hand', 'qty'], 'close_value' => ['Value: '.$label, 'money'], 'close_unit' => ['Cost per unit on hand', 'money']] + $vs, 'rows' => $rows,
            'note' => 'Used = production use, waste, replacements, expensed issues, count losses, adjustments and returns in the period. '.($method === 'mwac' ? 'This is the cost the books carry.' : 'Worked out afresh from the stock movements layer by layer; it does not change the books. "vs average" shows how far it is from the booked figure.')];
    }

    private function costingWac(User $u, array $p): array
    {
        return $this->costMethodRows($u, $p, 'mwac');
    }

    private function costingFifo(User $u, array $p): array
    {
        return $this->costMethodRows($u, $p, 'fifo');
    }

    // ------------------------------------------------------------ consumption

    /** @return array<int, float> stock item id => quantity the recipes say sales used */
    private function theory(User $u, array $p, string $from, string $to): array
    {
        $out = [];
        foreach ($this->recipes->theoreticalDaily($u, $from, $to, $this->one($p)) as $id => $days) {
            $out[$id] = array_sum($days);
        }

        return $out;
    }

    private function theoreticalConsumption(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $items = StockItem::all()->keyBy('id');
        $rows = [];
        foreach ($this->theory($u, $p, $from, $to) as $id => $q) {
            $i = $items[$id] ?? null;
            if (! $i || $q <= 0) {
                continue;
            }
            $unit = CostMethodService::unitCost('mwac', $id, $sites);
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'qty' => round($q, 3), 'unit_cost' => $unit, 'cost' => $unit === null ? null : round($q * $unit)];
        }
        usort($rows, fn ($a, $b) => ($b['cost'] ?? 0) <=> ($a['cost'] ?? 0));
        $total = array_sum(array_column($rows, 'cost'));
        foreach ($rows as &$r) {
            $r['share'] = $total > 0 && $r['cost'] !== null ? round($r['cost'] / $total * 100, 1) : null;
        }
        unset($r);
        $rows && $rows[] = ['code' => '', 'item' => 'TOTAL', 'unit' => '', 'qty' => null, 'unit_cost' => null, 'cost' => $total, 'share' => 100.0];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'qty' => ['Should have used', 'qty'], 'unit_cost' => ['Cost per unit', 'money'], 'cost' => ['Cost', 'money'], 'share' => ['Share of cost %', 'pct']], 'rows' => $rows,
            'note' => 'Closed sales in the period times the recipe in force that day, down to stock items, valued at the current average cost. Refunds are not netted off.'];
    }

    private function actualConsumption(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $items = StockItem::all()->keyBy('id');
        $mov = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')
            ->whereIn('type', self::USED)->groupBy('stock_item_id', 'type')->selectRaw('stock_item_id, type, sum(qty) as q')->get()->groupBy('stock_item_id');
        $rows = [];
        foreach ($mov as $id => $g) {
            $i = $items[$id] ?? null;
            if (! $i) {
                continue;
            }
            $by = $g->pluck('q', 'type');
            $prod = -(float) ($by['production_use'] ?? 0);
            $waste = -(float) ($by['waste'] ?? 0);
            $loss = -((float) ($by['count'] ?? 0) + (float) ($by['adjustment'] ?? 0));
            $other = -((float) ($by['substitution'] ?? 0) + (float) ($by['return_out'] ?? 0) + (float) ($by['issue_expense'] ?? 0));
            $total = $prod + $waste + $loss + $other;
            $unit = CostMethodService::unitCost('mwac', $id, $sites) ?? 0.0;
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'production' => round($prod, 3), 'waste' => round($waste, 3), 'loss' => round($loss, 3), 'other' => round($other, 3), 'total' => round($total, 3), 'cost' => round($total * $unit)];
        }
        usort($rows, fn ($a, $b) => abs($b['cost']) <=> abs($a['cost']));
        $rows && $rows[] = ['code' => '', 'item' => 'TOTAL', 'unit' => '', 'production' => null, 'waste' => null, 'loss' => null, 'other' => null, 'total' => null, 'cost' => array_sum(array_column($rows, 'cost'))];

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'production' => ['Used in production', 'qty'], 'waste' => ['Wasted', 'qty'], 'loss' => ['Count and adjustment loss', 'qty'], 'other' => ['Replaced, expensed, returned', 'qty'],
            'total' => ['Total used', 'qty'], 'cost' => ['Cost', 'money']], 'rows' => $rows,
            'note' => 'From the stock movements of the period. Sales do not take stock out one by one, so count and adjustment losses are what show the use that production and waste records do not explain. Negative loss means the count found more than expected. Valued at the current average cost.'];
    }

    private function portionVariance(User $u, array $p): array
    {
        $sites = $this->sites($u, $p);
        [$from, $to] = $this->range($p);
        $items = StockItem::all()->keyBy('id');
        $theory = $this->theory($u, $p, $from, $to);
        $portions = [];
        foreach ($this->sold($u, $p, $from, $to) as $s) {
            $d = $this->recipes->derive($s['sku'], $s['size'], $to);
            foreach ($d['lines'] ?? [] as $l) {
                $portions[(int) $l['stock_item_id']] = ($portions[(int) $l['stock_item_id']] ?? 0) + $s['qty'];
            }
        }
        $mov = StockLedger::query()->when($sites !== null, fn ($q) => $q->whereIn('site_id', $sites))->where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')
            ->whereIn('type', ['count', 'adjustment'])->groupBy('stock_item_id')->selectRaw('stock_item_id, sum(qty) as q')->pluck('q', 'stock_item_id');
        $rows = [];
        foreach ($mov as $id => $q) {
            $i = $items[$id] ?? null;
            $t = (float) ($theory[$id] ?? 0);
            if (! $i || $t <= 0) {
                continue;
            }
            $actual = -(float) $q;
            $var = $actual - $t;
            $unit = CostMethodService::unitCost('mwac', $id, $sites) ?? 0.0;
            $per = ($portions[$id] ?? 0) > 0 ? $t / $portions[$id] : null;
            $pct = round($var / $t * 100, 1);
            $rows[] = ['code' => $i->code, 'item' => $i->name, 'unit' => $i->unit, 'theory' => round($t, 3), 'actual' => round($actual, 3), 'var' => round($var, 3), 'var_pct' => $pct, 'var_cost' => round($var * $unit),
                'per_portion' => $per === null ? null : round($per, 4), 'portions' => $per ? round($var / $per, 1) : null, 'flag' => abs($pct) < 5 ? 'Within 5%' : ($pct > 0 ? 'Over-portioning or loss' : 'Under-portioning')];
        }
        usort($rows, fn ($a, $b) => abs($b['var_cost']) <=> abs($a['var_cost']));

        return ['columns' => ['code' => ['Code', 'text'], 'item' => ['Item', 'text'], 'unit' => ['Unit', 'text'], 'theory' => ['Should have used', 'qty'], 'actual' => ['Counted use', 'qty'], 'var' => ['Variance', 'qty'], 'var_pct' => ['Variance %', 'pct'], 'var_cost' => ['Variance cost', 'money'],
            'per_portion' => ['Recipe quantity per portion', 'qty'], 'portions' => ['Variance in portions', 'qty'], 'flag' => ['Reading', 'text']], 'rows' => $rows,
            'note' => 'Only items that were counted in the period. Counted use is the shortfall that counts and adjustments found; variance is that against the recipes. Variance in portions divides the variance by the average recipe quantity per portion sold, so "12" means about twelve extra portions\' worth went missing or was served too large.'];
    }

    // ------------------------------------------------------------ recipe cost history

    private function recipeCostChanges(User $u, array $p): array
    {
        [$from, $to] = $this->range($p);
        $names = \App\Models\ConfigEntry::where('entity', 'item')->pluck('name', 'code');
        $rows = [];
        $logs = \App\Models\RecipeCostLog::where('created_at', '>=', $from.' 00:00:00')->where('created_at', '<=', $to.' 23:59:59')->orderBy('id')->get()
            ->groupBy(fn ($r) => mb_strtolower($r->item_sku).'|'.$r->size);
        foreach ($logs as $g) {
            $first = $g->first();
            $last = $g->last();
            $prev = \App\Models\RecipeCostLog::whereRaw('lower(item_sku) = ?', [mb_strtolower($first->item_sku)])->where('size', $first->size)->where('id', '<', $first->id)->orderByDesc('id')->first();
            $start = $prev ? (float) $prev->cost_cents : (float) $first->cost_cents;
            $end = (float) $last->cost_cents;
            if (abs($end - $start) < 0.005 && $g->count() < 2) {
                continue;
            }
            $rows[] = ['item' => $names[$first->item_sku] ?? $first->item_sku, 'size' => (string) $first->size, 'start' => $start, 'end' => $end, 'change' => round($end - $start, 2), 'change_pct' => $start > 0 ? round(($end - $start) / $start * 100, 1) : null,
                'times' => $g->count(), 'food_pct' => $last->food_cost_pct === null ? null : (float) $last->food_cost_pct, 'cause' => ucfirst(str_replace('_', ' ', (string) $last->cause)), 'detail' => (string) $last->detail, 'at' => $last->created_at->toDateString()];
        }
        usort($rows, fn ($a, $b) => abs($b['change_pct'] ?? 0) <=> abs($a['change_pct'] ?? 0));

        return ['columns' => ['item' => ['Menu item', 'text'], 'size' => ['Size', 'text'], 'start' => ['Cost at start', 'money'], 'end' => ['Cost now', 'money'], 'change' => ['Change', 'money'], 'change_pct' => ['Change %', 'pct'], 'times' => ['Times re-costed', 'qty'],
            'food_pct' => ['Food cost %', 'pct'], 'cause' => ['Latest cause', 'text'], 'detail' => ['Detail', 'text'], 'at' => ['Latest change', 'date']], 'rows' => $rows,
            'note' => 'From the cost log kept every time a supplier price, a delivery, a recipe edit or the nightly re-cost moves an item. Start is the cost before the first change in the period.'];
    }
}
