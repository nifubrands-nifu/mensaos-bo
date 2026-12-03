<?php

namespace Database\Seeders\Deep;

use App\Models\ConfigEntry;
use App\Models\GoodsReceipt;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\User;
use App\Services\ConfigService;
use App\Services\LandedCostService;
use App\Services\ProductionService;
use App\Services\RecipeCostingService;
use App\Services\RecipeService;
use Illuminate\Support\Facades\DB;

/**
 * Recipes and food production, built through the same services the screens use so every figure is real: menu items and a price list, recipes
 * with two versions each, costing settings and a cost history with a supplier price rise, semi-finished production, apportion, production
 * batches with labour, overheads, waste and transfers, packing units, barcodes, allergens, tags, supplier price lists and landed cost.
 */
final class RecipesSection implements Section
{
    public static function key(): string
    {
        return 'recipes';
    }

    /** name, price in tens of cents (the same menu DemoSalesService sells), recipe text (stock code, qty per portion, optional losses) */
    private const MENU = [
        ['Grilled Chicken', 1450, "CHKN, 0.35, prep=12, cook=18\nPOTA, 0.20, prep=15\nOIL, 0.02\nLETT, 0.1"],
        ['Beef Burger', 1200, "BEEF, 0.18, cook=22\nBUNS, 1, pack\nCHSE, 0.03\nTOMA, 0.04, prep=8\nLETT, 0.1\nONIO, 0.02, prep=10"],
        ['Fish & Chips', 1350, "FISH, 0.25, cook=15\nPOTA, 0.30, prep=15\nOIL, 0.06\nFLOU, 0.03"],
        ['Margherita Pizza', 1100, "DOUGH, 0.25\nTSAUCE, 0.08\nCHSE, 0.12"],
        ['Pasta Alfredo', 1250, "PAST, 0.15\nCREA, 0.08\nCHSE, 0.03\nCHKN, 0.08, cook=18"],
        ['Nyama Choma Platter', 2200, "BEEF, 0.45, cook=25\nONIO, 0.05, prep=10\nTOMA, 0.08, prep=8\nPOTA, 0.2, prep=15"],
        ['Caesar Salad', 800, "LETT, 0.5\nCHSE, 0.02\nEGGS, 0.05\nCHKN, 0.08, cook=18"],
        ['Samosas', 500, "FLOU, 0.05\nBEEF, 0.04, cook=20\nONIO, 0.02, prep=10\nOIL, 0.03"],
        ['Soup of the Day', 600, "TSAUCE, 0.2\nCREA, 0.03"],
        ['Cheesecake', 700, "CREA, 0.06\nSUGA, 0.03\nEGGS, 0.08\nFLOU, 0.02"],
        ['Ice Cream', 450, "MILK, 0.1\nCREA, 0.05\nSUGA, 0.03"],
        ['Soda', 200, "SODA, 0.0417"],
        ['Fresh Juice', 350, "JUIC, 0.08\nSUGA, 0.01"],
        ['Coffee', 300, "COFE, 0.02\nMILK, 0.1"],
        ['Tusker Lager', 400, "TUSK, 0.0417"],
        ['House Wine (glass)', 650, "WINE, 0.1667"],
        ['Gin & Tonic', 700, "GIN, 0.05\nTONI, 0.0417"],
    ];

    /** code, name, unit, group code, cost cents per unit, type */
    private const EXTRA_ITEMS = [
        ['BUNS', 'Burger buns', 'each', 'DRY', 1500, 'product'], ['PAST', 'Pasta (dry)', 'kg', 'DRY', 22000, 'product'], ['CREA', 'Fresh cream', 'l', 'DAIRY', 45000, 'product'],
        ['SUGA', 'Sugar', 'kg', 'DRY', 16000, 'product'], ['TONI', 'Tonic water (crate)', 'each', 'BEV', 90000, 'product'],
        ['TSAUCE', 'Tomato sauce (house)', 'kg', 'PROD', null, 'semi_finished'], ['DOUGH', 'Pizza dough', 'kg', 'DRY', null, 'semi_finished'],
        ['BEEFS', 'Beef side (whole)', 'kg', 'MEAT', 62000, 'product'], ['BEEFM', 'Beef mince', 'kg', 'MEAT', 70000, 'product'], ['BEEFB', 'Beef bones', 'kg', 'MEAT', 12000, 'product'],
    ];

    public static function run(Ctx $c): void
    {
        $owner = User::find($c->owner());
        if (! $owner) {
            return;
        }
        $sites = $c->siteIds();

        $c->step('allergens and tags', function () use ($c) {
            foreach ([['GLU', 'Gluten'], ['DAI', 'Milk and dairy'], ['EGG', 'Eggs'], ['FIS', 'Fish'], ['SHE', 'Shellfish'], ['NUT', 'Tree nuts'], ['PEA', 'Peanuts'], ['SOY', 'Soy'], ['SES', 'Sesame'], ['SUL', 'Sulphites']] as [$code, $name]) {
                $c->once('allergen_groups', ['code' => $code], ['name' => $name, 'is_active' => true]);
            }
            foreach ([['Food', true, ['Meat', 'Seafood', 'Vegetarian', 'Dessert']], ['Drinks', false, ['Soft drink', 'Beer', 'Wine', 'Spirit', 'Hot drink']], ['Energy value', false, ['Low', 'Medium', 'High']]] as [$g, $multi, $tags]) {
                $gid = $c->once('tag_groups', ['name' => $g], ['multiple' => $multi]);
                foreach ($tags as $t) {
                    $c->once('tags', ['tag_group_id' => $gid, 'name' => $t], ['is_active' => true]);
                }
            }
        });

        $c->step('extra stock items', function () use ($c) {
            foreach (self::EXTRA_ITEMS as [$code, $name, $unit, $grp, $cost, $type]) {
                $g = DB::table('stock_groups')->where('code', $grp)->value('id');
                $c->once('stock_items', ['code' => $code], ['name' => $name, 'unit' => $unit, 'is_active' => true, 'item_type' => $type, 'stock_group_id' => $g, 'estimated_cost_cents' => $cost, 'reorder_level' => 5]);
            }
            $ids = fn (array $codes) => DB::table('allergen_groups')->whereIn('code', $codes)->pluck('id')->all();
            $set = fn (string $code, array $a) => DB::table('stock_items')->where('code', $code)->update(['allergen_ids' => json_encode($ids($a))]);
            $set('CHSE', ['DAI']);
            $set('MILK', ['DAI']);
            $set('CREA', ['DAI']);
            $set('EGGS', ['EGG']);
            $set('FLOU', ['GLU']);
            $set('PAST', ['GLU', 'EGG']);
            $set('BUNS', ['GLU', 'SES']);
            $set('DOUGH', ['GLU']);
            $set('FISH', ['FIS']);
            $set('WINE', ['SUL']);
        });

        $skuOf = fn (string $name) => strtoupper(substr(md5($name), 0, 6));

        $c->step('menu items and price list', function () use ($c, $owner, $skuOf) {
            $cfg = app(ConfigService::class);
            if (! ConfigEntry::where('entity', 'price_list')->where('is_active', true)->exists()) {
                $cfg->save($owner, 'price_list', null, ['code' => 'STD', 'name' => 'Standard prices', 'is_default' => '1', 'priority' => 0]);
            }
            $list = ConfigEntry::where('entity', 'price_list')->where('is_active', true)->orderByDesc('id')->value('code');
            foreach (self::MENU as [$name, $price]) {
                $sku = $skuOf($name);
                if (! ConfigEntry::where('entity', 'item')->whereIn('code', [$sku, strtolower($sku)])->exists()) {
                    $cfg->save($owner, 'item', null, ['code' => $sku, 'name' => $name]);
                }
                $has = ConfigEntry::where('entity', 'list_price')->get()->contains(fn ($e) => ($e->data['sku'] ?? null) === $sku && ($e->data['price_list'] ?? null) === $list);
                $has || $cfg->save($owner, 'list_price', null, ['price_list' => $list, 'sku' => $sku, 'size' => '', 'price' => $price / 10]);
            }
        });

        $recipes = app(RecipeService::class);
        $costing = app(RecipeCostingService::class);

        $c->step('semi-finished recipes', function () use ($owner, $recipes) {
            $ts = StockItem::where('code', 'TSAUCE')->first();
            $dg = StockItem::where('code', 'DOUGH')->first();
            $ts && $recipes->saveStock($owner, $ts, "TOMA, 12, prep=8\nONIO, 2, prep=10\nOIL, 0.5\nSUGA, 0.2", 10, null, 'First house recipe');
            $dg && $recipes->saveStock($owner, $dg, "FLOU, 6\nOIL, 0.3\nSUGA, 0.1", 9, null, 'First house recipe');
        });

        $c->step('menu recipes (version 1 and 2)', function () use ($c, $owner, $recipes, $skuOf) {
            foreach (self::MENU as $i => [$name, $price, $text]) {
                $sku = $skuOf($name);
                $recipes->save($owner, $sku, $text, null, 'First costing of the dish');
                // Version 2 is the cost-saving revision a month later: a little less of the main ingredient. Dated back so the history reads naturally.
                if ($i % 2 === 0) {
                    $lines = preg_split('/\R/', $text);
                    $first = array_map('trim', explode(',', $lines[0]));
                    if (isset($first[1]) && is_numeric($first[1]) && $first[1] > 0.05) {
                        $first[1] = round($first[1] * 0.93, 4);
                        $lines[0] = implode(', ', $first);
                        $recipes->save($owner, $sku, implode("\n", $lines), now()->toDateString(), 'Portion trimmed after the costing review');
                        $v = DB::table('recipe_versions')->where('scope_key', RecipeService::key($sku))->orderByDesc('id')->first();
                        $v && $v->effective_from >= $c->day(1) && DB::table('recipe_versions')->where('id', $v->id)->update(['effective_from' => $c->day($c->between(12, 40)), 'created_at' => $c->at(30)]);
                    }
                }
            }
        });

        $c->step('costing settings, cost history and a price rise', function () use ($c, $owner, $costing, $skuOf) {
            foreach (self::MENU as $i => [$name]) {
                $costing->saveSettings($owner, $skuOf($name), null, ['portion_g' => in_array($i, [11, 14, 15], true) ? null : 250 + ($i % 5) * 40, 'packaging_cents' => $i < 8 ? 800 : 0,
                    'overhead_pct' => 8, 'vat_pct' => 16, 'target_food_cost_pct' => $i >= 11 ? 28 : 32, 'note' => 'Demo costing settings']);
            }
            $costing->recalc(null, 'recipe', 'Opening costing of the menu');
            $first = DB::table('recipe_cost_log')->max('id');
            DB::table('recipe_cost_log')->where('id', '<=', $first)->update(['created_at' => $c->at(35)]);
            foreach (['BEEF' => 1.14, 'CHKN' => 1.09, 'FISH' => 1.12, 'OIL' => 1.18] as $code => $mult) {
                $it = StockItem::where('code', $code)->first();
                $it && $it->update(['estimated_cost_cents' => (int) round(($it->estimated_cost_cents ?? 50000) * $mult)]);
            }
            $costing->recalc(null, 'price', 'Supplier prices rose: beef +14%, chicken +9%, fish +12%, oil +18%');
            DB::table('recipe_cost_log')->where('id', '>', $first)->update(['created_at' => $c->at(8)]);
        });

        $c->step('opening stock in the main stores', function () use ($c, $owner, $sites) {
            $need = ['TOMA' => 400, 'ONIO' => 120, 'OIL' => 120, 'SUGA' => 80, 'FLOU' => 300, 'BEEF' => 120, 'BEEFS' => 300, 'CHKN' => 80, 'FISH' => 60, 'POTA' => 150];
            foreach ($sites as $sid) {
                $main = DB::table('storages')->where('site_id', $sid)->where('code', 'MAIN')->value('id');
                foreach ($need as $code => $qty) {
                    $it = StockItem::where('code', $code)->first();
                    $it && $main && StockLedger::create(['site_id' => $sid, 'storage_id' => $main, 'stock_item_id' => $it->id, 'qty' => $qty, 'unit_cost_cents' => $it->estimated_cost_cents ?? 50000,
                        'type' => 'adjustment', 'reason' => 'Opening stock for production (demo)', 'user_id' => $owner->id, 'created_at' => $c->at(45)]);
                }
            }
        });

        $c->step('production of house sauce and dough', function () use ($c, $owner, $sites) {
            $prod = app(ProductionService::class);
            foreach ($sites as $k => $sid) {
                $main = DB::table('storages')->where('site_id', $sid)->where('code', 'MAIN')->value('id');
                foreach ([['TSAUCE', 40, 28], ['DOUGH', 27, 21], ['TSAUCE', 50, 14], ['DOUGH', 36, 9], ['TSAUCE', 30, 3]] as [$code, $qty, $ago]) {
                    $it = StockItem::where('code', $code)->first();
                    if (! $it) {
                        continue;
                    }
                    try {
                        $o = $prod->produce($owner, $sid, $main, $it, $qty, 'Weekly prep (demo)', 'demo-prod-'.$sid.'-'.$code.'-'.$ago);
                        DB::table('production_orders')->where('id', $o->id)->update(['created_at' => $c->at($ago, 7)]);
                        DB::table('stock_ledger')->where('ref_type', 'production')->where('ref_id', $o->id)->update(['created_at' => $c->at($ago, 7)]);
                        if ($ago === 14 && $k === 0) {
                            $prod->void($owner, $o, 'Wrong batch size entered');
                        }
                    } catch (\Throwable $e) {
                        $c->failures[] = "production $code: ".mb_substr($e->getMessage(), 0, 120);
                    }
                }
            }
        });

        $c->step('apportion a beef side', function () use ($c, $owner, $sites) {
            $prod = app(ProductionService::class);
            $side = StockItem::where('code', 'BEEFS')->first();
            $out = fn ($code, $qty, $share) => ['stock_item_id' => StockItem::where('code', $code)->value('id'), 'qty' => $qty, 'share' => $share];
            foreach ($sites as $sid) {
                $main = DB::table('storages')->where('site_id', $sid)->where('code', 'MAIN')->value('id');
                try {
                    $o = $prod->convert($owner, 'apportion', $sid, $main, $side, 100, [$out('BEEF', 55, 70), $out('BEEFM', 20, 20), $out('BEEFB', 15, 10)], 'weight', 'Beef side cut and apportioned (demo)', 'demo-apportion-'.$sid);
                    DB::table('production_orders')->where('id', $o->id)->update(['created_at' => $c->at(6, 8)]);
                    DB::table('stock_ledger')->where('ref_type', 'production')->where('ref_id', $o->id)->update(['created_at' => $c->at(6, 8)]);
                } catch (\Throwable $e) {
                    $c->failures[] = 'apportion: '.mb_substr($e->getMessage(), 0, 120);
                }
            }
        });

        $c->step('disassembly templates', function () use ($c, $owner) {
            $side = StockItem::where('code', 'BEEFS')->first();
            if (! $side || DB::table('disassembly_templates')->where('stock_item_id', $side->id)->exists()) {
                return;
            }
            $tid = $c->ins('disassembly_templates', ['name' => 'Beef side: standard cut', 'stock_item_id' => $side->id, 'basis' => 'weight', 'note' => 'Yield from a whole side', 'is_active' => true, 'created_by' => $owner->id]);
            foreach ([['main', 'BEEF', null, 0.55, 70], ['byproduct', 'BEEFM', null, 0.2, 20], ['byproduct', 'BEEFB', null, 0.15, 10], ['waste', null, 'Fat and trim', 0.1, null]] as [$kind, $code, $label, $per, $share]) {
                $c->ins('disassembly_template_lines', ['disassembly_template_id' => $tid, 'kind' => $kind, 'stock_item_id' => $code ? StockItem::where('code', $code)->value('id') : null, 'label' => $label, 'expected_per_unit' => $per, 'share_pct' => $share]);
            }
        });

        $c->step('production batches', function () use ($c, $owner, $sites) {
            if (DB::table('prod_batches')->exists()) {
                return;
            }
            $ts = StockItem::where('code', 'TSAUCE')->first();
            $dg = StockItem::where('code', 'DOUGH')->first();
            $n = 0;
            foreach ($sites as $k => $sid) {
                $main = DB::table('storages')->where('site_id', $sid)->where('code', 'MAIN')->value('id');
                $kit = DB::table('storages')->where('site_id', $sid)->where('code', 'KIT')->value('id');
                foreach ([[$ts, 'completed', 40, 38.5, 26, 'TOMA', 48, 'ONIO', 8], [$dg, 'completed', 27, 26, 19, 'FLOU', 18, 'OIL', 0.9], [$ts, 'completed', 50, 47, 11, 'TOMA', 60, 'ONIO', 10], [$dg, 'in_progress', 36, null, 0, 'FLOU', 24, 'OIL', 1.2], [$ts, 'planned', 40, null, -2, 'TOMA', 48, 'ONIO', 8], [$dg, 'cancelled', 18, null, 5, 'FLOU', 12, 'OIL', 0.6]] as [$item, $status, $plan, $actual, $ago, $a, $aq, $b, $bq]) {
                    if (! $item) {
                        continue;
                    }
                    $done = $status === 'completed';
                    $matCost = 0;
                    $lines = [];
                    foreach ([[$a, $aq], [$b, $bq]] as [$code, $q]) {
                        $si = StockItem::where('code', $code)->first();
                        $cost = round(($si->estimated_cost_cents ?? 10000) * $q, 2);
                        $lines[] = [$si->id, $q, $cost];
                        $matCost += $status === 'planned' || $status === 'cancelled' ? 0 : $cost;
                    }
                    $labour = $done ? 2 * 90 * 55 : 0;
                    $over = $done ? 6500 : 0;
                    $waste = $done ? round($matCost * 0.03, 2) : 0;
                    $total = $matCost + $labour + $over;
                    $bid = $c->ins('prod_batches', ['number' => 'PB-'.str_pad((string) (++$n), 5, '0', STR_PAD_LEFT), 'site_id' => $sid, 'storage_id' => $main, 'target_storage_id' => $main, 'stock_item_id' => $item->id,
                        'recipe_version_id' => DB::table('recipe_versions')->where('scope_key', 'stock:'.$item->id)->value('id'), 'status' => $status, 'planned_for' => $c->day($ago), 'planned_qty' => $plan, 'expected_qty' => $plan * 0.97,
                        'actual_qty' => $actual, 'standard_unit_cost_cents' => 0, 'material_cents' => $matCost, 'labour_cents' => $labour, 'overhead_cents' => $over, 'waste_cents' => $waste, 'total_cents' => $done ? $total : 0,
                        'unit_cost_cents' => $done && $actual ? round($total / $actual, 4) : null, 'note' => 'Demo batch', 'cancel_reason' => $status === 'cancelled' ? 'Cancelled: not needed this week' : null,
                        'started_at' => $status === 'planned' ? null : $c->at($ago, 7), 'completed_at' => $done ? $c->at($ago, 11) : null, 'created_by' => $owner->id, 'completed_by' => $done ? $owner->id : null, 'created_at' => $c->at(max($ago, 0) + 1, 16)]);
                    foreach ($lines as [$sid2, $q, $cost]) {
                        $c->ins('prod_batch_lines', ['prod_batch_id' => $bid, 'stock_item_id' => $sid2, 'planned_qty' => $q, 'issued_qty' => $status === 'planned' || $status === 'cancelled' ? 0 : $q, 'returned_qty' => 0, 'wasted_qty' => $done ? round($q * 0.03, 3) : 0, 'cost_cents' => $status === 'planned' || $status === 'cancelled' ? 0 : $cost]);
                    }
                    if ($done) {
                        $c->ins('prod_batch_labour', ['prod_batch_id' => $bid, 'name' => ['Peter Otieno', 'Mary Wanjiru'][$k % 2], 'minutes' => 90, 'rate_cents_per_hour' => 5500, 'cost_cents' => 8250, 'created_by' => $owner->id, 'created_at' => $c->at($ago, 11)]);
                        $c->ins('prod_batch_labour', ['prod_batch_id' => $bid, 'name' => 'Kitchen helper', 'minutes' => 90, 'rate_cents_per_hour' => 5500, 'cost_cents' => 8250, 'created_by' => $owner->id, 'created_at' => $c->at($ago, 11)]);
                        $c->ins('prod_batch_overheads', ['prod_batch_id' => $bid, 'label' => 'Gas and electricity', 'amount_cents' => 6500, 'basis' => 'manual', 'created_by' => $owner->id, 'created_at' => $c->at($ago, 11)]);
                        $c->ins('prod_batch_waste', ['prod_batch_id' => $bid, 'stock_item_id' => $lines[0][0], 'qty' => round($lines[0][1] * 0.03, 3), 'stage' => 'prep', 'reason' => 'Trimmings and spoiled pieces', 'cost_cents' => round($lines[0][2] * 0.03, 2), 'created_by' => $owner->id, 'created_at' => $c->at($ago, 9)]);
                        $kit && $c->ins('prod_batch_transfers', ['prod_batch_id' => $bid, 'from_storage_id' => $main, 'to_storage_id' => $kit, 'qty' => round($actual * 0.6, 3), 'unit_cost_cents' => round($total / $actual, 4), 'note' => 'To the kitchen line', 'created_by' => $owner->id, 'created_at' => $c->at($ago, 12)]);
                    }
                }
            }
        });

        $c->step('chef production log', function () use ($c, $sites) {
            if (DB::table('chef_productions')->exists()) {
                return;
            }
            $line = 910000;
            foreach ($sites as $sid) {
                for ($d = 14; $d >= 0; $d--) {
                    foreach ([0, 1, 2, 3, 4, 5] as $j) {
                        $dish = self::MENU[$c->between(0, 10)][0];
                        $cook = now()->subDays($d)->setTime($c->between(11, 21), $c->between(0, 50));
                        $c->ins('chef_productions', ['site_id' => $sid, 'pos_line_id' => ++$line, 'pos_order_id' => $line - 500000, 'chef' => $c->pick(['Peter Otieno', 'Mary Wanjiru', 'Joseph Kamau']), 'chef_code' => $c->pick(['K01', 'K02', 'K03']),
                            'item' => $dish, 'qty' => $c->between(1, 3), 'cooking_at' => $cook->toDateTimeString(), 'ready_at' => $cook->copy()->addMinutes($c->between(6, 28))->toDateTimeString(), 'business_date' => $cook->toDateString()]);
                    }
                }
            }
        });

        $c->step('packing units and barcodes', function () use ($c) {
            $units = [['RICE', 'BAG25', 'Bag 25 kg', 25, 25, true], ['FLOU', 'BAG24', 'Bag 24 kg', 24, 24, true], ['OIL', 'JER20', 'Jerrican 20 l', 20, 18.4, true], ['SODA', 'CRATE', 'Crate of 24', 24, null, true], ['TUSK', 'CRATE', 'Crate of 24', 24, null, true], ['EGGS', 'TRAY', 'Tray of 30', 30, null, true], ['SUGA', 'BAG50', 'Bag 50 kg', 50, 50, true]];
            foreach ($units as $k => [$code, $uc, $name, $qty, $kg, $recv]) {
                $it = StockItem::where('code', $code)->first();
                if (! $it) {
                    continue;
                }
                $pid = $c->once('packing_units', ['stock_item_id' => $it->id, 'code' => $uc], ['name' => $name, 'qty_base' => $qty, 'weight_kg' => $kg, 'is_receiving' => $recv, 'is_active' => true]);
                $bc = '61'.str_pad((string) (1000000000 + $k * 7919), 10, '0', STR_PAD_LEFT);
                $c->once('item_barcodes', ['barcode' => $bc], ['stock_item_id' => $it->id, 'packing_unit_id' => $pid]);
            }
        });

        $c->step('supplier price lists and products', function () use ($c, $owner) {
            if (DB::table('supplier_price_lists')->exists()) {
                return;
            }
            $sup = DB::table('suppliers')->orderBy('id')->limit(3)->pluck('id')->all();
            foreach ($sup as $k => $supId) {
                $items = StockItem::whereIn('code', [['BEEF', 'CHKN', 'FISH', 'MEAT'], ['TOMA', 'ONIO', 'POTA', 'LETT'], ['RICE', 'FLOU', 'OIL', 'SUGA']][$k] ?? ['RICE'])->get();
                foreach ([['approved', 70, 'Annual price list'], ['approved', 20, 'Revised after rise'], $k === 0 ? ['submitted', 2, 'New quote awaiting approval'] : ['draft', 1, 'Draft quote']] as $j => [$status, $ago, $name]) {
                    $lid = $c->ins('supplier_price_lists', ['number' => 'SPL-'.str_pad((string) ($k * 3 + $j + 1), 5, '0', STR_PAD_LEFT), 'supplier_id' => $supId, 'name' => $name, 'effective_from' => $c->day($ago),
                        'effective_to' => $status === 'approved' && $j === 0 ? $c->day(21) : null, 'status' => $status, 'note' => 'Demo', 'created_by' => $owner->id, 'approved_by' => $status === 'approved' ? $owner->id : null, 'approved_at' => $status === 'approved' ? $c->at($ago) : null]);
                    foreach ($items as $it) {
                        $c->ins('supplier_price_list_lines', ['supplier_price_list_id' => $lid, 'stock_item_id' => $it->id, 'supplier_code' => 'S'.$supId.'-'.$it->code, 'price_cents' => (int) round(($it->estimated_cost_cents ?? 20000) * (0.9 + $j * 0.07)), 'min_qty' => $j === 0 ? 0 : 10]);
                    }
                }
                foreach ($items as $it) {
                    $c->once('supplier_products', ['supplier_id' => $supId, 'stock_item_id' => $it->id, 'supplier_code' => 'S'.$supId.'-'.$it->code], ['supplier_name' => $it->name.' (supplier spec)', 'price_cents' => $it->estimated_cost_cents, 'is_active' => true]);
                }
            }
        });

        $c->step('landed costs on goods receipts', function () use ($c, $owner) {
            if (DB::table('landed_costs')->exists()) {
                return;
            }
            $svc = app(LandedCostService::class);
            foreach (GoodsReceipt::orderBy('id')->limit(4)->get() as $i => $rc) {
                try {
                    $lc = $svc->add($owner, $rc, ['Freight', 'Import duty', 'Handling', 'Cold chain surcharge'][$i % 4], [350000, 120000, 45000, 80000][$i % 4], $i % 2 ? 'quantity' : 'amount', 'Demo landed cost');
                    $i === 3 && $svc->void($owner, $lc, 'Posted to the wrong receipt');
                } catch (\Throwable $e) {
                    $c->failures[] = 'landed cost: '.mb_substr($e->getMessage(), 0, 120);
                }
            }
        });
    }
}
