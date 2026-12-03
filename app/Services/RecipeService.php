<?php

namespace App\Services;

use App\Models\ConfigEntry;
use App\Models\RecipeLine;
use App\Models\RecipeVersion;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What each menu item uses from stock, and what that adds up to for the sales of a period ("theoretical usage") next to what was really
 * recorded (waste, count differences, receipts). Reporting only: selling something does not change stock on its own.
 */
class RecipeService
{
    public const BEGINNING = '2000-01-01';

    public static function key(string $sku): string
    {
        return 'menu:'.mb_strtolower($sku);
    }

    /** The version of a recipe in force on a date (null when none yet). */
    public function versionOn(string $scopeKey, ?string $date = null): ?RecipeVersion
    {
        return RecipeVersion::where('scope_key', $scopeKey)->where('effective_from', '<=', $date ?? now()->toDateString())->orderByDesc('effective_from')->first();
    }

    /** Re-cost after a recipe change; a costing problem must never stop a recipe from saving. */
    private function recost(callable $fn): void
    {
        try {
            $fn(app(RecipeCostingService::class));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** One line per ingredient: `STOCKCODE, quantity per item sold[, size]`, from the version in force. */
    public function toText(string $sku, ?string $date = null): string
    {
        $v = $this->versionOn(self::key($sku), $date);

        return $v ? $this->linesText($v) : '';
    }

    public function linesText(RecipeVersion $v): string
    {
        return $v->lines->map(function ($l) {
            $extra = array_filter([$l->prep_loss_pct !== null ? 'prep='.rtrim(rtrim(number_format((float) $l->prep_loss_pct, 2, '.', ''), '0'), '.') : null, $l->cook_loss_pct !== null ? 'cook='.rtrim(rtrim(number_format((float) $l->cook_loss_pct, 2, '.', ''), '0'), '.') : null, $l->is_packaging ? 'pack' : null]);

            return StockItem::find($l->stock_item_id)?->code.', '.rtrim(rtrim(number_format($l->qty, 4, '.', ''), '0'), '.').($l->size || $extra ? ', '.$l->size : '').($extra ? ', '.implode(', ', $extra) : '');
        })->implode("\n");
    }

    /** One line per ingredient: `CODE, qty[, size][, prep=10][, cook=20][, pack]`. @return list<array{stock_item_id: int, qty: float, size: ?string, prep_loss_pct: ?float, cook_loss_pct: ?float, is_packaging: bool}> */
    public function parse(string $text): array
    {
        $out = [];
        $seen = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $p = array_map('trim', explode(',', $line));
            $at = 'Line '.($n + 1).': ';
            $item = StockItem::where('code', strtoupper($p[0]))->first();
            if (! $item || ! $item->is_active) {
                $errors[] = $at.'"'.$p[0].'" is not an active stock item code.';
                continue;
            }
            if (! isset($p[1]) || ! is_numeric($p[1]) || (float) $p[1] <= 0 || (float) $p[1] > 100000) {
                $errors[] = $at.'give the quantity used per item sold (more than zero).';
                continue;
            }
            $isTok = fn ($x) => (bool) preg_match('/^(prep=|cook=)\s*[\d.]+$|^pack$/i', $x);
            $size = ($p[2] ?? '') !== '' && ! $isTok($p[2]) ? mb_substr($p[2], 0, 40) : null;
            $prep = null;
            $cook = null;
            $pack = false;
            $bad = false;
            foreach (array_slice($p, 2) as $tok) {
                if ($tok === '' || $tok === ($size ?? '')) {
                    continue;
                }
                if (! $isTok($tok)) {
                    $errors[] = $at.'"'.$tok.'" is not understood: use prep=10, cook=20 or pack after the size.';
                    $bad = true;
                    continue;
                }
                if (strcasecmp($tok, 'pack') === 0) {
                    $pack = true;
                } else {
                    [$k, $v] = array_map('trim', explode('=', $tok, 2));
                    if ((float) $v < 0 || (float) $v >= 100) {
                        $errors[] = $at.'a loss must be from 0 to under 100 percent.';
                        $bad = true;
                        continue;
                    }
                    strtolower($k) === 'prep' ? $prep = round((float) $v, 2) : $cook = round((float) $v, 2);
                }
            }
            if ($bad) {
                continue;
            }
            $k = $item->id.'|'.mb_strtolower((string) $size);
            if (isset($seen[$k])) {
                $errors[] = $at.$item->name.' appears twice for the same size.';
                continue;
            }
            $seen[$k] = true;
            $out[] = ['stock_item_id' => $item->id, 'qty' => round((float) $p[1], 4), 'size' => $size, 'prep_loss_pct' => $prep, 'cook_loss_pct' => $cook, 'is_packaging' => $pack];
        }
        if ($errors) {
            throw ValidationException::withMessages(['recipe' => implode(' ', array_slice($errors, 0, 5))]);
        }

        return $out;
    }

    private function allow(User $by): void
    {
        if (! $by->allows('purchasing.manage')) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    /** The date a new version starts: the beginning for a first recipe, else today or later. */
    private function startDate(string $scopeKey, ?string $effective): string
    {
        $first = ! RecipeVersion::where('scope_key', $scopeKey)->exists();
        if ($effective === null || $effective === '') {
            return $first ? self::BEGINNING : now()->toDateString();
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $effective) || ! checkdate((int) substr($effective, 5, 2), (int) substr($effective, 8, 2), (int) substr($effective, 0, 4))) {
            throw ValidationException::withMessages(['effective_from' => 'Enter a valid date.']);
        }
        if ($effective < now()->toDateString() && ! $first) {
            throw ValidationException::withMessages(['effective_from' => 'A new version cannot start in the past: sales already reported would change.']);
        }

        return $effective;
    }

    /**
     * Write a version. Same text as the version already in force then: nothing changes. Same start date as an existing version: that version is replaced
     * (a same-day correction, audited with before and after). Otherwise a new version starts on its date and older ones stay for history.
     */
    private function write(User $by, string $scopeKey, array $head, array $lines, string $date, ?string $reason, string $entity, string $entityId, string $before): int
    {
        return DB::transaction(function () use ($by, $scopeKey, $head, $lines, $date, $reason, $entity, $entityId, $before) {
            $v = RecipeVersion::where('scope_key', $scopeKey)->where('effective_from', $date)->lockForUpdate()->first();
            if ($v) {
                RecipeLine::where('recipe_version_id', $v->id)->delete();
                $v->update($head + ['reason' => $reason ? mb_substr($reason, 0, 255) : $v->reason, 'user_id' => $by->id]);
            } else {
                $v = RecipeVersion::create($head + ['scope_key' => $scopeKey, 'effective_from' => $date, 'reason' => $reason ? mb_substr($reason, 0, 255) : null, 'user_id' => $by->id]);
            }
            foreach ($lines as $l) {
                RecipeLine::create($l + ['recipe_version_id' => $v->id, 'item_sku' => $head['item_sku'] ?? null]);
            }
            Audit::record('recipe.save', $entity, $entityId, ['recipe' => $before], ['recipe' => $this->linesText($v->refresh()), 'effective_from' => $date, 'yield' => $head['yield_qty'] ?? null], $reason);

            return count($lines);
        });
    }

    /** A menu item's recipe. Optional start date (default: today, or the beginning for a first recipe) and a reason for the change. */
    public function save(User $by, string $sku, string $text, ?string $effective = null, ?string $reason = null, array $tech = []): int
    {
        $this->allow($by);
        $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($sku)])->first();
        if (! $item) {
            throw ValidationException::withMessages(['recipe' => 'That menu item does not exist.']);
        }
        $lines = $this->parse($text);
        $key = self::key($item->code);
        $date = $this->startDate($key, $effective);
        $inForce = $this->versionOn($key, $date);
        $before = $this->toText($item->code, $date);
        $tech = $this->cleanTech($tech);
        if ($inForce && $inForce->effective_from->toDateString() !== $date && $this->sameLines($inForce, $lines) && collect($tech)->every(fn ($v, $k) => (string) $inForce->{$k} === (string) $v)) {
            return count($lines);
        }

        $n = $this->write($by, $key, ['scope' => 'menu', 'item_sku' => $item->code, 'stock_item_id' => null, 'yield_qty' => null] + $tech, $lines, $date, $reason, 'item', $item->code, $before);
        $this->recost(fn ($c) => $c->recalc([$item->code], 'recipe', 'Recipe changed'));

        return $n;
    }

    /**
     * Ingredients by store: for each site, the ingredients this recipe does NOT use there and the write-off method used there ('' = the recipe's own).
     *
     * @param  array<int, array{method?: string, off?: list<int|string>}>  $bySite
     */
    public function saveStoreRules(User $by, string $sku, array $bySite): int
    {
        $this->allow($by);
        $item = ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($sku)])->first();
        if (! $item) {
            throw ValidationException::withMessages(['recipe' => 'That menu item does not exist.']);
        }
        $key = self::key($item->code);
        $valid = RecipeLine::whereIn('recipe_version_id', RecipeVersion::where('scope_key', $key)->select('id'))->pluck('stock_item_id')->unique()->all();
        $sites = \App\Models\Site::pluck('id')->all();
        $n = 0;
        DB::transaction(function () use ($key, $bySite, $valid, $sites, &$n) {
            \App\Models\RecipeStoreRule::where('scope_key', $key)->delete();
            foreach ($bySite as $siteId => $cfg) {
                if (! in_array((int) $siteId, $sites, true)) {
                    continue;
                }
                $m = ($cfg['method'] ?? '') === 'ready' ? 'ready' : (($cfg['method'] ?? '') === 'ingredients' ? 'ingredients' : null);
                if ($m) {
                    \App\Models\RecipeStoreRule::create(['scope_key' => $key, 'site_id' => (int) $siteId, 'stock_item_id' => null, 'writeoff_method' => $m]);
                    $n++;
                }
                foreach (array_unique(array_map('intval', (array) ($cfg['off'] ?? []))) as $stock) {
                    if (in_array($stock, $valid, true)) {
                        \App\Models\RecipeStoreRule::create(['scope_key' => $key, 'site_id' => (int) $siteId, 'stock_item_id' => $stock]);
                        $n++;
                    }
                }
            }
        });
        Audit::record('recipe.store_rules', 'item', $item->code, [], ['rules' => $n], null);

        return $n;
    }

    /** Technology card fields of a recipe: norms, how the stock is written off, method text and cooking times. Blank = not set. */
    private function cleanTech(array $t): array
    {
        $num = fn ($v) => $v === null || $v === '' ? null : (is_numeric($v) && (float) $v >= 0 ? round((float) $v, 3) : throw ValidationException::withMessages(['usage_norm' => 'Norms and times must be numbers of zero or more.']));
        $txt = fn ($v) => ($v = trim((string) $v)) === '' ? null : mb_substr($v, 0, 4000);
        $min = fn ($v) => ($n = $num($v)) === null ? null : (int) min($n, 1440);

        return ['usage_norm' => $num($t['usage_norm'] ?? null), 'output_norm' => $num($t['output_norm'] ?? null),
            'writeoff_method' => ($t['writeoff_method'] ?? 'ingredients') === 'ready' ? 'ready' : 'ingredients',
            'instructions' => $txt($t['instructions'] ?? null), 'organoleptic' => $txt($t['organoleptic'] ?? null), 'serving' => $txt($t['serving'] ?? null),
            'cook_minutes' => $min($t['cook_minutes'] ?? null), 'cook_minutes_peak' => $min($t['cook_minutes_peak'] ?? null)];
    }

    private function sameLines(RecipeVersion $v, array $lines): bool
    {
        $a = $v->lines->map(fn ($l) => $l->stock_item_id.'|'.mb_strtolower((string) $l->size).'|'.round($l->qty, 4).'|'.($l->prep_loss_pct ?? '').'|'.($l->cook_loss_pct ?? '').'|'.(int) $l->is_packaging)->sort()->values()->all();
        $b = collect($lines)->map(fn ($l) => $l['stock_item_id'].'|'.mb_strtolower((string) $l['size']).'|'.round($l['qty'], 4).'|'.($l['prep_loss_pct'] ?? '').'|'.($l['cook_loss_pct'] ?? '').'|'.(int) ($l['is_packaging'] ?? false))->sort()->values()->all();

        return $a === $b;
    }

    /** True when `$target` is reachable from `$from` through stock recipes (any version). */
    private function reaches(int $from, int $target, array $seen = []): bool
    {
        if ($from === $target) {
            return true;
        }
        if (isset($seen[$from])) {
            return false;
        }
        $seen[$from] = true;
        $kids = RecipeLine::whereIn('recipe_version_id', RecipeVersion::where('scope_key', 'stock:'.$from)->select('id'))->pluck('stock_item_id')->unique();
        foreach ($kids as $k) {
            if ($this->reaches((int) $k, $target, $seen)) {
                return true;
            }
        }

        return false;
    }

    /** A semi-finished item's recipe: the ingredients of one batch and what that batch makes. */
    public function saveStock(User $by, StockItem $item, string $text, mixed $yield, ?string $effective = null, ?string $reason = null): int
    {
        $this->allow($by);
        if ($item->item_type !== 'semi_finished') {
            throw ValidationException::withMessages(['recipe' => 'Only a semi-finished item has a production recipe. Change the item type first.']);
        }
        if (! is_numeric($yield) || (float) $yield <= 0 || (float) $yield > 1000000) {
            throw ValidationException::withMessages(['yield' => 'Enter how much one batch makes (more than zero).']);
        }
        $lines = $this->parse($text);
        if (! $lines) {
            throw ValidationException::withMessages(['recipe' => 'Add at least one ingredient.']);
        }
        foreach ($lines as $l) {
            if ($l['size'] !== null) {
                throw ValidationException::withMessages(['recipe' => 'A production recipe has no sizes.']);
            }
            if ($this->reaches($l['stock_item_id'], $item->id)) {
                throw ValidationException::withMessages(['recipe' => StockItem::find($l['stock_item_id'])->name.' already contains '.$item->name.' (directly or further down), so it cannot be an ingredient.']);
            }
        }
        $key = 'stock:'.$item->id;
        $date = $this->startDate($key, $effective);
        $inForce = $this->versionOn($key, $date);
        $before = $inForce ? $this->linesText($inForce) : '';
        if ($inForce && $inForce->effective_from->toDateString() !== $date && $this->sameLines($inForce, $lines) && abs((float) $inForce->yield_qty - (float) $yield) < 0.00005) {
            return count($lines);
        }

        $n = $this->write($by, $key, ['scope' => 'stock', 'item_sku' => null, 'stock_item_id' => $item->id, 'yield_qty' => round((float) $yield, 4)], $lines, $date, $reason, 'stock_item', (string) $item->id, $before);
        $this->recost(fn ($c) => $c->recalcForStock([$item->id], 'recipe', 'Recipe of '.$item->name.' changed'));

        return $n;
    }

    /** All versions of a recipe, newest first. */
    public function history(string $scopeKey)
    {
        return RecipeVersion::with('lines')->where('scope_key', $scopeKey)->orderByDesc('effective_from')->get();
    }

    // ------------------------------------------------------------ cost, nutrition, allergens

    private static function grams(StockItem $i, float $qty): ?float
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

    /** While set, unit costs come from this site's own stores first (see deriveAt). */
    private ?int $costSite = null;

    /** Organisation-wide unit cost (cents per base unit): stock-weighted average, else last purchase, else the estimate. A site's own stock cost wins while costing for a site. */
    public function unitCost(StockItem $i): ?float
    {
        if ($this->costSite !== null) {
            $mine = \App\Models\StockBalance::where('stock_item_id', $i->id)->whereIn('storage_id', \App\Models\Storage::where('site_id', $this->costSite)->select('id'))->get();
            $q = $mine->where('qty', '>', 0)->sum('qty');
            $val = $mine->where('qty', '>', 0)->sum(fn ($r) => $r->qty * $r->avg_cost);
            if ($q > 0 && $val > 0) {
                return $val / $q;
            }
        }

        if (CostMethodService::$active !== null && CostMethodService::$active !== 'mwac') {   // a report asked for FIFO or LIFO costs
            return CostMethodService::unitCost(CostMethodService::$active, $i->id);
        }
        if (\App\Models\Setting::get('costing_basis') === 'supplier' && ($agreed = app(SupplierPriceService::class)->agreedToday($i->id)) !== null) {   // cost menu items at the agreed supplier price, not what is on the shelf
            return $agreed;
        }
        $rows = \App\Models\StockBalance::where('stock_item_id', $i->id)->where('qty', '>', 0)->get();
        $q = $rows->sum('qty');
        if ($q > 0 && $rows->sum(fn ($r) => $r->qty * $r->avg_cost) > 0) {
            return $rows->sum(fn ($r) => $r->qty * $r->avg_cost) / $q;
        }
        $last = \App\Models\StockBalance::where('stock_item_id', $i->id)->max('last_cost_cents');

        return $last !== null ? (float) $last : ($i->estimated_cost_cents !== null ? (float) $i->estimated_cost_cents : null);
    }

    /**
     * What one base unit of a stock item holds, worked out through its recipe when it is made in house.
     *
     * @return array{cost: ?float, allergens: list<int>, kcal: ?float, protein_g: ?float, fat_g: ?float, carb_g: ?float, complete: bool}
     */
    /** What-if costs for the pricing simulator: ['global' => multiplier for every purchased item, 'items' => [stock item id => multiplier]]. Null = real costs. */
    private ?array $sim = null;

    public function simulate(?array $sim): void
    {
        $this->sim = $sim;
    }

    public function stockFacts(StockItem $i, ?string $date = null, array $path = []): array
    {
        $f = $this->realStockFacts($i, $date, $path);
        if ($this->sim === null || $f['cost'] === null) {
            return $f;
        }
        $mult = 1.0;
        $v = ($i->item_type === 'semi_finished' && ! isset($path[$i->id]) && count($path) <= 6) ? $this->versionOn('stock:'.$i->id, $date) : null;
        if ($v && $v->yield_qty) {
            // made in house: it costs what its ingredients cost, so it moves with them (as it would if the ingredients changed price)
            $p2 = $path + [$i->id => true];
            $sim = $this->sim;
            $this->sim = null;
            $base = $this->facts($v->lines->all(), 1 / $v->yield_qty, $date, $p2)['cost'];
            $this->sim = $sim;
            $made = $this->facts($v->lines->all(), 1 / $v->yield_qty, $date, $p2)['cost'];
            $mult = ($base && $made !== null) ? $made / $base : 1.0;
        } else {
            $mult = (float) ($this->sim['global'] ?? 1.0);
        }
        $mult *= (float) ($this->sim['items'][$i->id] ?? 1.0);
        $f['cost'] *= $mult;

        return $f;
    }

    private function realStockFacts(StockItem $i, ?string $date = null, array $path = []): array
    {
        $own = ['cost' => $this->unitCost($i), 'allergens' => array_map('intval', $i->allergen_ids ?? []), 'complete' => true] + $this->nutrientsOf($i);
        if ($i->item_type !== 'semi_finished' || isset($path[$i->id]) || count($path) > 6) {
            return $own;
        }
        $v = $this->versionOn('stock:'.$i->id, $date);
        if (! $v || ! $v->yield_qty) {
            return $own;
        }
        $path[$i->id] = true;
        $made = $this->facts($v->lines->all(), 1 / $v->yield_qty, $date, $path);
        $own['cost'] = $own['cost'] ?? $made['cost'];
        $own['allergens'] = array_values(array_unique(array_merge($own['allergens'], $made['allergens'])));
        $own['complete'] = $made['complete'];
        foreach (['kcal', 'protein_g', 'fat_g', 'carb_g'] as $k) {
            $own[$k] ??= $made[$k];
        }

        return $own;
    }

    private function nutrientsOf(StockItem $i): array
    {
        // stored per 100 g or ml; per one base unit of the item
        $g = self::grams($i, 1);
        $n = $i->nutrition ?? [];
        $out = [];
        foreach (['kcal', 'protein_g', 'fat_g', 'carb_g'] as $k) {
            $out[$k] = isset($n[$k]) && $g !== null ? $n[$k] * $g / 100 : null;
        }

        return $out;
    }

    /**
     * Totals for a set of recipe lines times a factor. Cost and nutrients are those of the amounts taken from stock (gross); net weight takes the item's
     * cold and heat losses off, which is what ends up on the plate.
     *
     * @return array{cost: ?float, allergens: list<int>, kcal: ?float, protein_g: ?float, fat_g: ?float, carb_g: ?float, net_g: ?float, complete: bool, lines: list<array<string, mixed>>}
     */
    public function facts(array $lines, float $factor, ?string $date, array $path = []): array
    {
        $t = ['cost' => 0.0, 'allergens' => [], 'kcal' => 0.0, 'protein_g' => 0.0, 'fat_g' => 0.0, 'carb_g' => 0.0, 'net_g' => 0.0, 'packaging' => 0.0, 'complete' => true, 'lines' => []];
        $nut = ['kcal' => true, 'protein_g' => true, 'fat_g' => true, 'carb_g' => true];
        foreach ($lines as $l) {
            $i = StockItem::find($l->stock_item_id);
            if (! $i) {
                continue;
            }
            $q = (float) $l->qty * $factor;
            $f = $this->stockFacts($i, $date, $path);
            $cost = $f['cost'] === null ? null : $f['cost'] * $q;
            if ($cost === null) {
                $t['complete'] = false;
            } else {
                $t['cost'] += $cost;
            }
            $f['complete'] || $t['complete'] = false;
            $t['allergens'] = array_values(array_unique(array_merge($t['allergens'], $f['allergens'])));
            foreach ($nut as $k => $_) {
                if ($f[$k] === null) {
                    $nut[$k] = false;
                } else {
                    $t[$k] += $f[$k] * $q;
                }
            }
            $g = self::grams($i, $q);
            $pack = (bool) ($l->is_packaging ?? false);
            $net = $g === null ? null : $g * (1 - ($l->prep_loss_pct ?? $i->cold_loss_pct ?? 0) / 100) * (1 - ($l->cook_loss_pct ?? $i->heat_loss_pct ?? 0) / 100);
            if ($pack) {
                $net = 0.0;
                $cost !== null && $t['packaging'] += $cost;
            }
            if ($net === null) {
                $t['net_g'] = null;
            } elseif ($t['net_g'] !== null) {
                $t['net_g'] += $net;
            }
            $t['lines'][] = ['code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'size' => $l->size, 'qty' => round($q, 4), 'cost_cents' => $cost === null ? null : round($cost, 2), 'net_g' => $net === null ? null : round($net, 1), 'prep' => $l->prep_loss_pct ?? ($i->cold_loss_pct ?: null), 'cook' => $l->cook_loss_pct ?? ($i->heat_loss_pct ?: null), 'pack' => $pack, 'stock_item_id' => $i->id];
        }
        foreach ($nut as $k => $ok) {
            $ok || $t[$k] = null;
        }
        $t['cost'] = $t['complete'] ? round($t['cost'], 2) : ($t['cost'] > 0 ? round($t['cost'], 2) : null);

        return $t;
    }

    /** Cost, allergens, nutrition and weight for one portion of a menu item (a size), from the recipe in force on the date. */
    public function derive(string $sku, ?string $size = null, ?string $date = null): ?array
    {
        $v = $this->versionOn(self::key($sku), $date);
        if (! $v) {
            return null;
        }
        $lines = $v->lines->filter(fn ($l) => $l->size === null || ($size !== null && mb_strtolower($l->size) === mb_strtolower($size)))->values()->all();
        $r = $this->facts($lines, 1.0, $date);
        $r['allergens'] = \App\Models\AllergenGroup::whereIn('id', $r['allergens'])->orderBy('name')->pluck('name')->all();
        $r['effective_from'] = $v->effective_from->toDateString();

        return $r;
    }

    /**
     * The same as derive() for one store: the ingredients that store does not use (Ingredients by store) are left out, and each ingredient is costed at what
     * that store's own stock cost, falling back to the organisation-wide cost where the store holds none.
     */
    public function deriveAt(int $siteId, string $sku, ?string $size = null, ?string $date = null): ?array
    {
        $v = $this->versionOn(self::key($sku), $date);
        if (! $v) {
            return null;
        }
        $off = \App\Models\RecipeStoreRule::where('scope_key', self::key($sku))->where('site_id', $siteId)->whereNotNull('stock_item_id')->pluck('stock_item_id')->map(fn ($x) => (int) $x)->all();
        $lines = $v->lines->filter(fn ($l) => ($l->size === null || ($size !== null && mb_strtolower($l->size) === mb_strtolower($size))) && ! in_array((int) $l->stock_item_id, $off, true))->values()->all();
        $this->costSite = $siteId;
        try {
            $r = $this->facts($lines, 1.0, $date);
        } finally {
            $this->costSite = null;
        }
        $r['allergens'] = \App\Models\AllergenGroup::whereIn('id', $r['allergens'])->orderBy('name')->pluck('name')->all();
        $r['effective_from'] = $v->effective_from->toDateString();

        return $r;
    }

    /** Menu sizes named in a recipe (blank list = one size for everything). */
    public function sizesOf(string $sku): array
    {
        $v = $this->versionOn(self::key($sku));

        return $v ? $v->lines->pluck('size')->filter()->unique()->values()->all() : [];
    }

    /** Selling prices on price lists for a menu item and size: [min, max] in the lists' own units, or null. */
    public function priceRange(string $sku, ?string $size): ?array
    {
        $p = ConfigEntry::where('entity', 'list_price')->where('is_active', true)->get()->filter(fn ($r) => mb_strtolower((string) ($r->data['sku'] ?? '')) === mb_strtolower($sku)
            && ($size === null || ($r->data['size'] ?? null) === null || mb_strtolower((string) $r->data['size']) === mb_strtolower($size)))->map(fn ($r) => (float) ($r->data['price'] ?? 0))->filter(fn ($x) => $x > 0);

        return $p->isEmpty() ? null : [$p->min(), $p->max()];
    }

    /** Where an ingredient is used, by recipes in force today. @return list<array{kind: string, key: string, label: string, qty: float, size: ?string}> */
    public function whereUsed(int $stockItemId): array
    {
        $today = now()->toDateString();
        $rows = RecipeLine::where('stock_item_id', $stockItemId)->whereNotNull('recipe_version_id')->get();
        $out = [];
        foreach ($rows as $l) {
            $v = RecipeVersion::find($l->recipe_version_id);
            if (! $v || $this->versionOn($v->scope_key, $today)?->id !== $v->id) {
                continue;
            }
            if ($v->scope === 'menu') {
                $out[] = ['kind' => 'Menu item', 'key' => $v->item_sku, 'label' => ConfigEntry::where('entity', 'item')->whereRaw('lower(code) = ?', [mb_strtolower($v->item_sku)])->value('name') ?? $v->item_sku, 'qty' => $l->qty, 'size' => $l->size];
            } else {
                $s = StockItem::find($v->stock_item_id);
                $out[] = ['kind' => 'Semi-finished', 'key' => (string) $v->stock_item_id, 'label' => $s?->name ?? '?', 'qty' => $l->qty, 'size' => null];
            }
        }
        usort($out, fn ($a, $b) => [$a['kind'], $a['label']] <=> [$b['kind'], $b['label']]);

        return $out;
    }

    /**
     * Theoretical usage by day: for each stock item, the quantity the sales of each business day should have used (recipe in force that day).
     *
     * @return array<int, array<string, float>> stock item id => date => quantity
     */
    /**
     * What the options chosen on closed sales should have used (portions above the item's default, from the modifier groups' stock-use lines),
     * per stock item and business date, so the "should have used" reports include toppings, extras and swaps like the stock deduction does.
     *
     * @return array<int, array<string, float>>
     */
    public function modifierTheoryDaily(User $u, string $from, string $to, ?int $siteId): array
    {
        $map = app(SaleDepletionService::class)->modifierStock();
        if (! $map) {
            return [];
        }
        $ids = $u->siteIds();
        $out = [];
        $rows = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereNotNull('sale_lines.modifiers')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($ids !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($w) => $w->where('sale_lines.site_id', $siteId))
            ->get(['sale_lines.qty', 'sale_lines.modifiers', 'sales.business_date']);
        foreach ($rows as $r) {
            $d = substr((string) $r->business_date, 0, 10);
            foreach ((array) json_decode((string) $r->modifiers, true) as $m) {
                $portions = ((float) ($m['qty'] ?? 1) - (float) ($m['default_qty'] ?? 0)) * (! empty($m['half']) ? 0.5 : 1);
                foreach ($map[mb_strtolower(trim((string) ($m['name'] ?? '')))] ?? [] as $hit) {
                    $out[$hit['item']][$d] = ($out[$hit['item']][$d] ?? 0) + $portions * $hit['qty'] * (float) $r->qty;
                }
            }
        }

        return $out;
    }

    public function theoreticalDaily(User $u, string $from, string $to, ?int $siteId): array
    {
        $ids = $u->siteIds();
        $rows = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)
            ->when($ids !== null, fn ($w) => $w->whereIn('sale_lines.site_id', $ids))->when($siteId && $u->canSeeSite($siteId), fn ($w) => $w->where('sale_lines.site_id', $siteId))
            ->join('recipe_versions', function ($j) {
                $j->where('recipe_versions.scope', 'menu')->whereRaw('lower(recipe_versions.item_sku) = lower(sale_lines.sku)')
                    ->whereRaw('recipe_versions.effective_from = (select max(v2.effective_from) from recipe_versions v2 where v2.scope_key = recipe_versions.scope_key and v2.effective_from <= sales.business_date)');
            })->join('recipe_lines', function ($j) {
                $j->on('recipe_lines.recipe_version_id', '=', 'recipe_versions.id')->where(fn ($w) => $w->whereNull('recipe_lines.size')->orWhereRaw('lower(recipe_lines.size) = lower(coalesce(sale_lines.size, \'\'))'));
            })->groupBy('recipe_lines.stock_item_id', 'sales.business_date')
            ->selectRaw('recipe_lines.stock_item_id as id, sales.business_date as d, sum(sale_lines.qty * recipe_lines.qty) as q')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id][substr((string) $r->d, 0, 10)] = (float) $r->q;
        }
        foreach ($this->modifierTheoryDaily($u, $from, $to, $siteId) as $id => $days) {
            foreach ($days as $d => $q) {
                $out[(int) $id][$d] = ($out[(int) $id][$d] ?? 0) + $q;
            }
        }

        return $out;
    }

    /**
     * Per stock item for closed sales between two business dates (and the ledger entries dated the same days, UTC): theoretical usage, waste,
     * count differences, receipts, and coverage (sold items that have no recipe). Refunds are not netted off; an item sold is counted as used.
     *
     * @return array{rows: list<array<string, mixed>>, uncovered: list<array{sku: string, name: string, qty: float}>}
     */
    public function usage(User $u, string $from, string $to, ?int $siteId): array
    {
        $ids = $u->siteIds();
        $scope = fn ($q, $col) => $q->when($ids !== null, fn ($w) => $w->whereIn($col, $ids))->when($siteId && $u->canSeeSite($siteId), fn ($w) => $w->where($col, $siteId));

        $lines = fn () => $scope(DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to), 'sale_lines.site_id');

        $theory = $lines()->join('recipe_versions', function ($j) {
            $j->where('recipe_versions.scope', 'menu')->whereRaw('lower(recipe_versions.item_sku) = lower(sale_lines.sku)')
                ->whereRaw('recipe_versions.effective_from = (select max(v2.effective_from) from recipe_versions v2 where v2.scope_key = recipe_versions.scope_key and v2.effective_from <= sales.business_date)');
        })->join('recipe_lines', function ($j) {
            $j->on('recipe_lines.recipe_version_id', '=', 'recipe_versions.id')->where(fn ($w) => $w->whereNull('recipe_lines.size')->orWhereRaw('lower(recipe_lines.size) = lower(coalesce(sale_lines.size, \'\'))'));
        })->groupBy('recipe_lines.stock_item_id')->selectRaw('recipe_lines.stock_item_id as id, sum(sale_lines.qty * recipe_lines.qty) as q')->pluck('q', 'id');

        $theory = $theory->all();
        foreach ($this->modifierTheoryDaily($u, $from, $to, $siteId) as $id => $days) {
            $theory[$id] = ($theory[$id] ?? 0) + array_sum($days);
        }

        $led = $scope(StockLedger::query()->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to), 'site_id')
            ->selectRaw('stock_item_id, type, sum(qty) q')->groupBy('stock_item_id', 'type')->get()->groupBy('stock_item_id');
        $now = $scope(StockLedger::query(), 'site_id')->selectRaw('stock_item_id, sum(qty) q')->groupBy('stock_item_id')->pluck('q', 'stock_item_id');

        $subs = fn () => $scope(\App\Models\StockSubstitution::query()->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to), 'site_id');
        $subUsed = $subs()->selectRaw('substitute_item_id as id, sum(substitute_qty) as q')->groupBy('substitute_item_id')->pluck('q', 'id');
        $subFor = $subs()->selectRaw('original_item_id as id, sum(original_qty) as q')->groupBy('original_item_id')->pluck('q', 'id');

        $rows = [];
        foreach (StockItem::orderBy('name')->get() as $i) {
            $t = round((float) ($theory[$i->id] ?? 0), 3);
            $by = collect($led[$i->id] ?? [])->pluck('q', 'type');
            $waste = round(-(float) ($by['waste'] ?? 0), 3);
            $count = round((float) ($by['count'] ?? 0), 3);
            $recv = round((float) ($by['receipt'] ?? 0), 3);
            $made = round((float) ($by['production'] ?? 0), 3);
            $madeWith = round(-(float) ($by['production_use'] ?? 0), 3);
            $sub = round((float) ($subUsed[$i->id] ?? 0), 3);
            $repl = round((float) ($subFor[$i->id] ?? 0), 3);
            if ($t == 0.0 && $waste == 0.0 && $count == 0.0 && $recv == 0.0 && $made == 0.0 && $madeWith == 0.0 && $sub == 0.0 && $repl == 0.0) {
                continue;
            }
            $rows[] = ['code' => $i->code, 'name' => $i->name, 'unit' => $i->unit, 'theoretical' => $t, 'waste' => $waste, 'count_diff' => $count, 'received' => $recv, 'on_hand' => round((float) ($now[$i->id] ?? 0), 3),
                'produced' => $made, 'made_with' => $madeWith, 'substituted' => $sub, 'replaced' => $repl];
        }

        $covered = RecipeVersion::where('scope', 'menu')->pluck('item_sku')->map(fn ($s) => mb_strtolower($s))->unique()->all();
        $unc = $lines()->whereNotNull('sale_lines.sku')->groupBy('sale_lines.sku')->selectRaw('sale_lines.sku as sku, max(sale_lines.name) as name, sum(sale_lines.qty) as q')->get()
            ->reject(fn ($r) => in_array(mb_strtolower($r->sku), $covered, true))->sortByDesc('q')->take(30)
            ->map(fn ($r) => ['sku' => $r->sku, 'name' => $r->name, 'qty' => round((float) $r->q, 3)])->values()->all();

        return ['rows' => $rows, 'uncovered' => $unc];
    }
}
