<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockGroup;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\Supplier;
use App\Services\CostingService;
use App\Services\ItemMasterService;
use App\Services\PurchasingService;
use App\Services\StorageService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14a: item master, storages, moving weighted average cost, barcodes, levels. */
class ItemMasterTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    private function im(): ItemMasterService
    {
        return app(ItemMasterService::class);
    }

    private function item(string $code = 'FLOUR', array $extra = []): StockItem
    {
        return app(PurchasingService::class)->saveStockItem($this->user('manager'), null, ['code' => $code, 'name' => ucfirst(strtolower($code)), 'unit' => 'kg'] + $extra);
    }

    private function receive(int $site, StockItem $i, float $qty, ?int $cost, ?int $storage = null, string $type = 'receipt'): StockLedger
    {
        return StockLedger::create(['site_id' => $site, 'stock_item_id' => $i->id, 'qty' => $qty, 'type' => $type, 'unit_cost_cents' => $cost, 'storage_id' => $storage]);
    }

    private function bal(int $storage, StockItem $i): StockBalance
    {
        return StockBalance::where('storage_id', $storage)->where('stock_item_id', $i->id)->firstOrFail();
    }

    public function test_weighted_average_cost_blends_receipts_and_outflows_leave_it_alone(): void
    {
        [$s] = $this->site('AAA');
        $i = $this->item();
        $st = CostingService::defaultStorage($s->id);
        $this->receive($s->id, $i, 10, 100);
        $this->receive($s->id, $i, 10, 200);
        $this->assertEquals(150, $this->bal($st->id, $i)->avg_cost);
        $out = $this->receive($s->id, $i, -5, null, null, 'waste');
        $this->assertSame(150, $out->unit_cost_cents);            // goes out at the average
        $this->assertEquals(150, $this->bal($st->id, $i)->avg_cost);
        $this->assertEquals(15, $this->bal($st->id, $i)->qty);
        $this->assertEquals(150.0, CostingService::unitCost($st->id, $i->id));
    }

    public function test_a_receipt_after_a_zero_or_negative_balance_sets_the_cost(): void
    {
        [$s] = $this->site('AAA');
        $i = $this->item();
        $st = CostingService::defaultStorage($s->id);
        $this->receive($s->id, $i, 4, 100);
        $this->receive($s->id, $i, -6, null, null, 'waste');       // -2
        $this->receive($s->id, $i, 10, 300);
        $this->assertEquals(300, $this->bal($st->id, $i)->avg_cost);   // the negative never drags the average
        $this->assertEquals(8, $this->bal($st->id, $i)->qty);
    }

    public function test_surplus_without_a_cost_comes_in_at_the_average_then_the_estimate(): void
    {
        [$s] = $this->site('AAA');
        $est = $this->item('RICE', ['estimated_cost_cents' => 90]);
        $this->assertSame(90, $this->receive($s->id, $est, 3, null, null, 'adjustment')->unit_cost_cents);
        $this->receive($s->id, $est, 10, 120);
        $this->assertSame(113, $this->receive($s->id, $est, 1, null, null, 'adjustment')->unit_cost_cents);
    }

    public function test_costs_are_kept_per_storage(): void
    {
        [$s] = $this->site('AAA');
        $m = $this->user('manager');
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar']);
        $main = CostingService::defaultStorage($s->id);
        $i = $this->item();
        $this->receive($s->id, $i, 10, 100);
        $this->receive($s->id, $i, 10, 300, $bar->id);
        $this->assertEquals(100, $this->bal($main->id, $i)->avg_cost);
        $this->assertEquals(300, $this->bal($bar->id, $i)->avg_cost);
        $this->assertEqualsWithDelta(200.0, CostingService::siteUnitCost($s->id, $i->id), 0.001);
    }

    public function test_rebuild_reproduces_the_live_balances(): void
    {
        [$s] = $this->site('AAA');
        $i = $this->item();
        $st = CostingService::defaultStorage($s->id);
        $this->receive($s->id, $i, 10, 100);
        $this->receive($s->id, $i, 5, 220);
        $this->receive($s->id, $i, -3, null, null, 'waste');
        $before = $this->bal($st->id, $i)->only(['qty', 'avg_cost']);
        CostingService::rebuild();
        $this->assertEquals($before, $this->bal($st->id, $i)->only(['qty', 'avg_cost']));
    }

    public function test_transfers_carry_the_senders_cost(): void
    {
        [$s1] = $this->site('AAA');
        [$s2] = $this->site('BBB');
        $a = $this->user('manager');
        $b = $this->user('manager');
        Setting::put('require_second_approver', true);
        $i = $this->item();
        $this->receive($s1->id, $i, 10, 175);
        $sc = app(\App\Services\StockControlService::class);
        $t = $sc->saveTransfer($a, null, $s1->id, $s2->id, [['stock_item_id' => $i->id, 'qty' => '4']], null);
        $sc->sendOrCancel($a, $t, 'send');
        $line = $t->lines()->first();
        $sc->receiveTransfer($b, $t, [$line->id => '4']);
        $this->assertEquals(175, $this->bal(CostingService::defaultStorage($s2->id)->id, $i)->avg_cost);
    }

    public function test_negative_stock_is_blocked_unless_allowed_for_those_who_may(): void
    {
        [$s] = $this->site('AAA');
        $m = $this->user('manager');
        $o = $this->user('owner');
        $i = $this->item();
        $p = app(PurchasingService::class);
        $this->receive($s->id, $i, 2, 100);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->move($m, $s->id, $i->id, 'waste', 5, 'spill')));
        Setting::put('negative_stock', 'allow');
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $p->move($m, $s->id, $i->id, 'waste', 5, 'spill')));   // manager lacks stock.negative
        $this->assertSame('OK', $this->code(fn () => $p->move($o, $s->id, $i->id, 'waste', 5, 'spill')));
        $this->assertEquals(-3, $this->bal(CostingService::defaultStorage($s->id)->id, $i)->qty);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $p->move($this->user('viewer'), $s->id, $i->id, 'waste', 1, 'x')));
    }

    public function test_storages_default_rules_and_permissions(): void
    {
        [$s] = $this->site('AAA');
        $m = $this->user('manager');
        $svc = app(StorageService::class);
        $main = CostingService::defaultStorage($s->id);
        $kit = $svc->save($m, null, ['site_id' => $s->id, 'code' => 'kt9', 'name' => 'Kitchen', 'kind' => 'kitchen']);
        $this->assertSame('KT9', $kit->code);
        $this->assertFalse((bool) $kit->is_default);
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, null, ['site_id' => $s->id, 'code' => 'KT9', 'name' => 'Again', 'kind' => 'bar'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, $main, ['code' => 'MAIN', 'name' => 'Main', 'kind' => 'store', 'is_active' => false])));   // default cannot go off
        $svc->save($m, $kit, ['code' => 'KT9', 'name' => 'Kitchen', 'kind' => 'kitchen', 'is_default' => true]);
        $this->assertSame(1, Storage::where('site_id', $s->id)->where('is_default', true)->count());
        $this->assertTrue((bool) $kit->refresh()->is_default);
        $i = $this->item();
        $this->receive($s->id, $i, 3, 100, $main->id);
        $this->assertSame('HAS_STOCK', $this->code(fn () => $svc->save($m, $main, ['code' => 'MAIN', 'name' => 'Main', 'kind' => 'store', 'is_active' => false])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('viewer'), null, ['site_id' => $s->id, 'code' => 'X', 'name' => 'X', 'kind' => 'store'])));
        $local = $this->user('manager', ['all_sites' => false]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($local, null, ['site_id' => $s->id, 'code' => 'Y', 'name' => 'Y', 'kind' => 'store'])));
    }

    public function test_groups_nest_but_never_loop_or_go_too_deep(): void
    {
        $m = $this->user('manager');
        $im = $this->im();
        $a = $im->saveGroup($m, null, ['code' => 'FOOD', 'name' => 'Food']);
        $b = $im->saveGroup($m, null, ['code' => 'DRY', 'name' => 'Dry', 'parent_id' => $a->id]);
        $this->assertSame('INVALID', $this->code(fn () => $im->saveGroup($m, $a, ['code' => 'FOOD', 'name' => 'Food', 'parent_id' => $b->id])));   // loop
        $this->assertSame('INVALID', $this->code(fn () => $im->saveGroup($m, $a, ['code' => 'FOOD', 'name' => 'Food', 'parent_id' => $a->id])));
        $this->assertSame('INVALID', $this->code(fn () => $im->saveGroup($m, null, ['code' => 'food', 'name' => 'Dup'])));
        $this->assertSame('INVALID', $this->code(fn () => $im->saveGroup($m, null, ['code' => 'Z', 'name' => 'Z', 'min_qty' => 9, 'max_qty' => 2])));
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $im->descendants($a->id));
        $parent = $b;
        for ($n = 3; $n <= ItemMasterService::MAX_DEPTH; $n++) {
            $parent = $im->saveGroup($m, null, ['code' => "L$n", 'name' => "L$n", 'parent_id' => $parent->id]);
        }
        $this->assertSame('INVALID', $this->code(fn () => $im->saveGroup($m, null, ['code' => 'TOODEEP', 'name' => 'x', 'parent_id' => $parent->id])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $im->saveGroup($this->user('viewer'), null, ['code' => 'NO', 'name' => 'No'])));
    }

    public function test_group_apply_fills_blanks_or_replaces(): void
    {
        [$s] = $this->site('AAA');
        $m = $this->user('manager');
        $im = $this->im();
        $g = $im->saveGroup($m, null, ['code' => 'MEAT', 'name' => 'Meat', 'markup_pct' => 40, 'tax_code' => 'VAT16', 'min_qty' => 2, 'max_qty' => 20]);
        $kid = $im->saveGroup($m, null, ['code' => 'BEEF', 'name' => 'Beef', 'parent_id' => $g->id]);
        $blank = $this->item('STEAK');
        $set = $this->item('MINCE', ['markup_pct' => 10]);
        StockItem::whereIn('id', [$blank->id, $set->id])->update(['stock_group_id' => $kid->id]);
        $r = $im->applyGroup($m, $g, ['markup_pct', 'tax_code', 'levels'], false);
        $this->assertSame(2, $r['items']);
        $this->assertEquals(40, $blank->refresh()->markup_pct);
        $this->assertEquals(10, $set->refresh()->markup_pct);        // not overwritten
        $this->assertSame('VAT16', $set->tax_code);
        $st = CostingService::defaultStorage($s->id);
        $this->assertEquals(20, \App\Models\StockLevel::where('storage_id', $st->id)->where('stock_item_id', $set->id)->value('max_qty'));
        $im->applyGroup($m, $g, ['markup_pct'], true);
        $this->assertEquals(40, $set->refresh()->markup_pct);
        $this->assertSame('INVALID', $this->code(fn () => $im->applyGroup($m, $g, [], false)));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $im->applyGroup($this->user('viewer'), $g, ['tax_code'], false)));
    }

    public function test_levels_blank_means_no_control_and_zero_is_a_level(): void
    {
        [$s] = $this->site('AAA');
        $m = $this->user('manager');
        $i = $this->item();
        $st = CostingService::defaultStorage($s->id);
        $l = $this->im()->setLevels($m, $i, $st->id, '0', '');
        $this->assertNotNull($l);
        $this->assertEquals(0, $l->min_qty);
        $this->assertNull($l->max_qty);
        $this->assertNull($this->im()->setLevels($m, $i, $st->id, '', ''));
        $this->assertSame(0, \App\Models\StockLevel::where('stock_item_id', $i->id)->count());
        $this->assertSame('INVALID', $this->code(fn () => $this->im()->setLevels($m, $i, $st->id, 9, 3)));
        $this->assertSame('INVALID', $this->code(fn () => $this->im()->setLevels($m, $i, 99999, 1, 3)));
    }

    public function test_packing_units_and_barcodes(): void
    {
        $m = $this->user('manager');
        $i = $this->item();
        $other = $this->item('OIL');
        $im = $this->im();
        $box = $im->savePacking($m, $i, null, ['code' => 'box', 'name' => 'Box of 12', 'qty_base' => 12, 'is_receiving' => '1']);
        $sack = $im->savePacking($m, $i, null, ['code' => 'SACK', 'name' => 'Sack', 'qty_base' => 50, 'is_receiving' => '1']);
        $this->assertFalse((bool) $box->refresh()->is_receiving);   // one receiving unit at a time
        $this->assertSame('INVALID', $this->code(fn () => $im->savePacking($m, $i, null, ['code' => 'BOX', 'name' => 'Dup', 'qty_base' => 1])));
        $this->assertSame('INVALID', $this->code(fn () => $im->savePacking($m, $i, null, ['code' => 'ZERO', 'name' => 'Zero', 'qty_base' => 0])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $im->savePacking($m, $other, $box, ['code' => 'BOX', 'name' => 'x', 'qty_base' => 1])));
        $im->addBarcode($m, $i, '6001234567890', $box->id);
        $this->assertSame('INVALID', $this->code(fn () => $im->addBarcode($m, $other, '6001234567890')));   // unique across items
        $this->assertSame('INVALID', $this->code(fn () => $im->addBarcode($m, $i, 'ab')));
        $this->assertSame('INVALID', $this->code(fn () => $im->addBarcode($m, $other, '6009999999991', $box->id)));   // someone else's unit
        $hit = $im->lookup('6001234567890');
        $this->assertSame($i->id, $hit['item']->id);
        $this->assertSame($box->id, $hit['unit']->id);
        $this->assertNull($im->lookup('0000000000000'));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $im->addBarcode($this->user('viewer'), $i, '6005555555555')));
    }

    public function test_scale_barcodes_round_trip_and_check_digit(): void
    {
        $m = $this->user('manager');
        $i = $this->item('BEEF', ['quick_code' => '123']);
        $im = $this->im();
        $this->assertSame(1, ItemMasterService::ean13Check('400638133393'));   // 4006381333931 is a published EAN-13
        $code = $im->weighedBarcode($i, 1.25);
        $this->assertSame(13, strlen($code));
        $this->assertStringStartsWith('2000123', $code);
        $this->assertSame((int) $code[12], ItemMasterService::ean13Check(substr($code, 0, 12)));
        $hit = $im->lookup($code);
        $this->assertSame($i->id, $hit['item']->id);
        $this->assertEquals(1.25, $hit['qty']);
        $pc = $im->weighedBarcode($i, 6, true);
        $this->assertStringStartsWith('21', $pc);
        $this->assertEquals(6.0, $im->lookup($pc)['qty']);
        $bad = substr($code, 0, 12).(((int) $code[12] + 1) % 10);
        $this->assertNull($im->lookup($bad));   // check digit wrong
        $this->assertSame('NO_PLU', $this->code(fn () => $im->weighedBarcode($this->item('NOPLU', ['quick_code' => 'ABC']), 1)));
        $this->assertSame('BAD_QTY', $this->code(fn () => $im->weighedBarcode($i, 0)));
        Setting::put('scale_prefix_weight', '28');
        $this->assertStringStartsWith('28', $im->weighedBarcode($i, 2));
    }

    public function test_supplier_products_map_codes_and_names(): void
    {
        $m = $this->user('manager');
        $i = $this->item();
        $other = $this->item('OIL');
        $sup = Supplier::create(['name' => 'Unga Ltd', 'is_active' => true]);
        $im = $this->im();
        $sp = $im->saveSupplierProduct($m, null, ['supplier_id' => $sup->id, 'stock_item_id' => $i->id, 'supplier_name' => 'Soko Flour 2kg', 'supplier_code' => 'SF2', 'price' => '185.50']);
        $this->assertSame(18550, $sp->price_cents);
        $this->assertSame($sp->id, $im->fromSupplier($sup->id, 'SF2')->id);
        $this->assertSame($sp->id, $im->fromSupplier($sup->id, null, 'soko flour 2KG')->id);
        $this->assertNull($im->fromSupplier($sup->id, 'NOPE'));
        $this->assertSame('INVALID', $this->code(fn () => $im->saveSupplierProduct($m, null, ['supplier_id' => $sup->id, 'stock_item_id' => $i->id, 'supplier_name' => 'Dup', 'supplier_code' => 'SF2'])));
        $box = $im->savePacking($m, $other, null, ['code' => 'BX', 'name' => 'Box', 'qty_base' => 4]);
        $this->assertSame('INVALID', $this->code(fn () => $im->saveSupplierProduct($m, null, ['supplier_id' => $sup->id, 'stock_item_id' => $i->id, 'supplier_name' => 'x', 'packing_unit_id' => $box->id])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $im->saveSupplierProduct($this->user('viewer'), null, ['supplier_id' => $sup->id, 'stock_item_id' => $i->id, 'supplier_name' => 'x'])));
    }

    public function test_suggested_price_uses_markup_over_cost(): void
    {
        [$s] = $this->site('AAA');
        $i = $this->item('CHEESE', ['markup_pct' => 50]);
        $this->receive($s->id, $i, 5, 200);
        $this->assertSame(300, $this->im()->suggestedPrice($i->refresh(), null, $s->id));
        $this->assertSame(300, $this->im()->suggestedPrice($i, CostingService::defaultStorage($s->id)->id));
    }

    public function test_pages_render_and_are_guarded(): void
    {
        [$s] = $this->site('AAA');
        $o = $this->user('owner');
        $v = $this->user('viewer');
        $i = $this->item();
        $this->receive($s->id, $i, 5, 100);
        foreach (['inventory.items', 'inventory.groups', 'inventory.setup', 'inventory.storages'] as $r) {
            $this->actingAs($o)->get(route($r))->assertOk();
            $this->actingAs($v)->get(route($r))->assertForbidden();
        }
        $this->actingAs($o)->get(route('inventory.item', $i))->assertOk()->assertSee('Flour');
        $this->actingAs($v)->get(route('inventory.item', $i))->assertForbidden();
        $this->actingAs($o)->get(route('inventory.lookup', ['code' => 'nothing-here']))->assertOk();
        $this->actingAs($v)->post(route('inventory.groups.save'), ['code' => 'X', 'name' => 'X'])->assertForbidden();
        $this->actingAs($o)->post(route('inventory.groups.save'), ['code' => '!!', 'name' => 'Bad'])->assertSessionHasErrors('form');
        $this->assertSame(0, StockGroup::count());
    }
}
