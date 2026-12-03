<?php

namespace Tests\Feature;

use App\Models\CostCorrection;
use App\Models\GoodsReceipt;
use App\Models\LandedCost;
use App\Models\Setting;
use App\Models\StockBalance;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Storage;
use App\Models\StorageTransfer;
use App\Models\Supplier;
use App\Services\CostingService;
use App\Services\CostReconcileService;
use App\Services\InvoiceService;
use App\Services\ItemMasterService;
use App\Services\LandedCostService;
use App\Services\PurchasingService;
use App\Services\StockControlService;
use App\Services\StorageService;
use App\Services\StorageTransferService;
use App\Services\SupplierReturnService;
use App\Services\SupplierStatementService;
use App\Services\SupplierTerms;
use App\Services\WriteOffService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 14c: landed costs, supplier terms and price control, returns, write-offs, storage transfers, per-storage counts, cost corrections, statements. */
class PurchasingDocsTest extends TestCase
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

    /** A received order: 20 kg flour at 1.50 and 10 l milk at 0.80. */
    private function world(): array
    {
        $maker = $this->user('manager');
        $boss = $this->user('manager');
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($maker, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($maker, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $milk = $p->saveStockItem($maker, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l']);
        $po = $p->saveOrder($maker, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50'], ['stock_item_id' => $milk->id, 'qty' => '10', 'unit_cost' => '0.80']], null, null);
        $p->transition($maker, $po, 'submit');
        $p->transition($boss, $po->refresh(), 'approve');
        $po->refresh()->load('lines');
        $rc = $p->receive($maker, $po, 'key1', [$po->lines[0]->id => '20', $po->lines[1]->id => '10'], 'DN1', null)['receipt'];

        return compact('maker', 'boss', 'site', 'sup', 'flour', 'milk', 'po', 'rc');
    }

    private function bal(Storage|int $st, StockItem $i): array
    {
        $b = StockBalance::where('storage_id', is_int($st) ? $st : $st->id)->where('stock_item_id', $i->id)->first();

        return [(float) ($b->qty ?? 0), (float) ($b->avg_cost ?? 0)];
    }

    public function test_landed_cost_is_spread_by_value_and_moves_the_average_and_void_takes_it_back(): void
    {
        ['maker' => $m, 'site' => $s, 'flour' => $flour, 'milk' => $milk, 'rc' => $rc] = $this->world();
        $main = CostingService::defaultStorage($s->id);
        $svc = app(LandedCostService::class);
        $lc = $svc->add($m, $rc, 'Freight', '10.00', 'amount');
        $this->assertSame(1000, array_sum($lc->lines->pluck('delta_cents')->all()));       // not a cent lost
        $this->assertEqualsWithDelta(150 + 790 / 20, $this->bal($main, $flour)[1], 0.01);   // flour carries the odd cent
        $this->assertEqualsWithDelta(80 + 210 / 10, $this->bal($main, $milk)[1], 0.01);
        $this->assertEquals(20, $this->bal($main, $flour)[0]);                             // quantity unchanged
        CostingService::rebuild();                                                          // a replay of the ledger gives the same answer
        $this->assertEqualsWithDelta(189.5, $this->bal($main, $flour)[1], 0.01);
        $svc->void($m, $lc, 'Wrong invoice');
        $this->assertEqualsWithDelta(150, $this->bal($main, $flour)[1], 0.01);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->void($m, $lc->refresh(), 'again')));
        $this->assertDatabaseHas('audit_log', ['action' => 'landed_cost.void', 'reason' => 'Wrong invoice']);
    }

    public function test_landed_cost_by_quantity_rules_and_cost_with_nothing_on_hand(): void
    {
        ['maker' => $m, 'site' => $s, 'flour' => $flour, 'rc' => $rc] = $this->world();
        $svc = app(LandedCostService::class);
        $this->assertSame(1000, $svc->add($m, $rc, 'Duty', '10', 'quantity')->lines->sum('delta_cents'));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($m, $rc, '', '5', 'amount')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($m, $rc, 'X', '0', 'amount')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($m, $rc, 'X', '5', 'weight')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->add($this->user('viewer'), $rc, 'X', '5', 'amount')));
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $flour->id, 'qty' => -20, 'type' => 'waste']);   // all flour gone
        $lc = $svc->add($m, $rc, 'Late freight', '5', 'amount');
        $this->assertSame(1, $lc->lines->where('applied', false)->count());
        $this->assertEquals(0, $this->bal(CostingService::defaultStorage($s->id), $flour)[0]);
        $local = $this->user('manager', ['all_sites' => false]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->add($local, $rc, 'X', '5', 'amount')));
    }

    public function test_payment_day_and_price_control(): void
    {
        ['maker' => $m, 'site' => $s, 'flour' => $flour, 'sup' => $sup] = $this->world();
        $p = app(PurchasingService::class);
        $fri = $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'payment_terms_days' => 10, 'payment_weekday' => '5']);
        $this->assertSame('2026-12-11', SupplierTerms::dueDate($fri, '2026-12-01'));           // already a Friday
        $this->assertSame('2026-12-04', SupplierTerms::dueDate($p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'payment_terms_days' => 0, 'payment_weekday' => '5']), '2026-12-01'));
        $this->assertSame('INVALID', $this->code(fn () => $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'payment_weekday' => '9'])));
        $this->assertSame('INVALID', $this->code(fn () => $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'price_control' => 'sometimes'])));

        app(ItemMasterService::class)->saveSupplierProduct($m, null, ['supplier_id' => $sup->id, 'stock_item_id' => $flour->id, 'supplier_name' => 'Flour 2kg', 'price' => '1.50']);
        $order = fn ($cost) => $p->saveOrder($m, null, $s->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '5', 'unit_cost' => $cost]], null, null);
        $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'price_control' => 'warn']);
        $order('1.80');
        $this->assertCount(1, $p->warnings);
        $order('1.50');
        $this->assertCount(0, $p->warnings);
        $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'price_control' => 'block_above']);
        $this->assertSame('INVALID', $this->code(fn () => $order('1.80')));
        $this->assertSame('OK', $this->code(fn () => $order('1.20')));                          // cheaper is fine
        $p->saveSupplier($m, $sup, ['name' => 'Fresh Foods', 'price_control' => 'block_any']);
        $this->assertSame('INVALID', $this->code(fn () => $order('1.20')));
    }

    public function test_a_return_takes_stock_out_fixes_the_credit_and_can_be_voided(): void
    {
        ['maker' => $m, 'boss' => $boss, 'site' => $s, 'sup' => $sup, 'flour' => $flour] = $this->world();
        Setting::put('require_second_approver', true);
        $main = CostingService::defaultStorage($s->id);
        $svc = app(SupplierReturnService::class);
        $r = $svc->save($m, null, $s->id, $sup->id, null, null, 'Mouldy', [['stock_item_id' => $flour->id, 'qty' => '4']]);
        $this->assertSame('draft', $r->status);
        $this->assertStringStartsWith('RTS-AAA-', $r->number);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->act($m, $r, 'post')));
        $this->assertEquals(20, $this->bal($main, $flour)[0]);
        $svc->act($boss, $r, 'post', null, 'CN-77');
        $r->refresh();
        $this->assertSame(600, $r->credit_cents);                                            // 4 x 1.50 (our cost, as no price was given)
        $this->assertEquals(16, $this->bal($main, $flour)[0]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $r, 'post')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($boss, $r, 'void', ' ')));
        $svc->act($boss, $r, 'void', 'Supplier refused');
        $this->assertEquals(20, $this->bal($main, $flour)[0]);
        $this->assertEquals(150, $this->bal($main, $flour)[1]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $r->refresh(), 'void', 'again')));

        $big = $svc->save($m, null, $s->id, $sup->id, null, null, 'Too much', [['stock_item_id' => $flour->id, 'qty' => '50']]);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->act($boss, $big, 'post')));
        $this->assertSame('draft', $big->refresh()->status);
        $svc->act($m, $big, 'cancel', 'Changed our mind');
        $this->assertSame('cancelled', $big->refresh()->status);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('viewer'), null, $s->id, $sup->id, null, null, 'x', [['stock_item_id' => $flour->id, 'qty' => '1']])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, null, $s->id, $sup->id, null, null, '', [['stock_item_id' => $flour->id, 'qty' => '1']])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, null, $s->id, $sup->id, null, null, 'x', [])));
    }

    public function test_a_write_off_needs_a_reason_posts_as_waste_with_a_value_and_can_be_voided(): void
    {
        ['maker' => $m, 'boss' => $boss, 'site' => $s, 'flour' => $flour] = $this->world();
        Setting::put('require_second_approver', true);
        $main = CostingService::defaultStorage($s->id);
        $svc = app(WriteOffService::class);
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, null, $s->id, null, 'other', '', [['stock_item_id' => $flour->id, 'qty' => '1']])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->save($m, null, $s->id, null, 'nonsense', 'x', [['stock_item_id' => $flour->id, 'qty' => '1']])));
        $w = $svc->save($m, null, $s->id, null, 'spoilage', 'Fridge failed', [['stock_item_id' => $flour->id, 'qty' => '4']]);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->act($m, $w, 'post')));
        $svc->act($boss, $w, 'post');
        $w->refresh();
        $this->assertSame('posted', $w->status);
        $this->assertSame(600, $w->value_cents);
        $this->assertEquals(16, $this->bal($main, $flour)[0]);
        $this->assertSame(1, StockLedger::where('ref_type', 'write_off')->where('type', 'waste')->count());
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($boss, $w, 'void', '')));
        $svc->act($boss, $w, 'void', 'Counted wrong');
        $this->assertEquals(20, $this->bal($main, $flour)[0]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($boss, $w->refresh(), 'void', 'again')));
        $big = $svc->save($m, null, $s->id, null, 'theft', null, [['stock_item_id' => $flour->id, 'qty' => '99']]);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->act($boss, $big, 'post')));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->save($this->user('accountant'), null, $s->id, null, 'theft', null, [['stock_item_id' => $flour->id, 'qty' => '1']])));
    }

    public function test_storage_transfers_carry_cost_and_can_be_voided(): void
    {
        ['maker' => $m, 'site' => $s, 'flour' => $flour] = $this->world();
        $main = CostingService::defaultStorage($s->id);
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar']);
        $svc = app(StorageTransferService::class);
        $t = $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '4']], null, 'str:one');
        $this->assertSame($t->id, $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '4']], null, 'str:one')->id);
        $this->assertSame(1, StorageTransfer::count());
        $this->assertEquals([16.0, 150.0], $this->bal($main, $flour));
        $this->assertEquals([4.0, 150.0], $this->bal($bar, $flour));
        $this->assertSame('INVALID', $this->code(fn () => $svc->transfer($m, $s->id, $bar->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '1']])));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '99']])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->transfer($m, $s->id, $main->id, $bar->id, [])));
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->transfer($this->user('viewer'), $s->id, $main->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '1']])));
        StockLedger::create(['site_id' => $s->id, 'storage_id' => $bar->id, 'stock_item_id' => $flour->id, 'qty' => -3, 'type' => 'waste']);
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->void($m, $t, 'Wrong place')));       // some is gone from the bar
        StockLedger::create(['site_id' => $s->id, 'storage_id' => $bar->id, 'stock_item_id' => $flour->id, 'qty' => 3, 'type' => 'adjustment', 'unit_cost_cents' => 150]);
        $svc->void($m, $t, 'Wrong place');
        $this->assertEquals(20, $this->bal($main, $flour)[0]);
        $this->assertEquals(0, $this->bal($bar, $flour)[0]);
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->void($m, $t->refresh(), 'again')));
    }

    public function test_a_count_can_be_for_one_storage(): void
    {
        ['maker' => $m, 'boss' => $boss, 'site' => $s, 'flour' => $flour] = $this->world();
        Setting::put('require_second_approver', true);
        $main = CostingService::defaultStorage($s->id);
        $bar = app(StorageService::class)->save($m, null, ['site_id' => $s->id, 'code' => 'BAR2', 'name' => 'Bar', 'kind' => 'bar']);
        app(StorageTransferService::class)->transfer($m, $s->id, $main->id, $bar->id, [['stock_item_id' => $flour->id, 'qty' => '4']]);
        $sc = app(StockControlService::class);
        $this->assertSame('INVALID', $this->code(fn () => $sc->startCount($m, $s->id, null, 99999)));
        $c = $sc->startCount($m, $s->id, null, $bar->id);
        $line = \App\Models\StockCountLine::where('stock_count_id', $c->id)->where('stock_item_id', $flour->id)->first();
        $this->assertEquals(4, $line->expected_qty);                                          // the bar's 4, not the site's 20
        $sc->saveCounts($m, $c, [$line->id => '5']);
        $sc->countAction($m, $c, 'submit');
        $sc->countAction($boss, $c->refresh(), 'approve');
        $this->assertEquals(5, $this->bal($bar, $flour)[0]);
        $this->assertEquals(16, $this->bal($main, $flour)[0]);                               // untouched
    }

    public function test_cost_corrections_find_provisional_movements_once(): void
    {
        $m = $this->user('manager');
        [$s] = $this->site('AAA');
        $cheese = app(PurchasingService::class)->saveStockItem($m, null, ['code' => 'CHEESE', 'name' => 'Cheese', 'unit' => 'kg']);
        $main = CostingService::defaultStorage($s->id);
        $out = StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $cheese->id, 'qty' => -2, 'type' => 'waste']);   // nothing on hand, no cost known
        $this->assertTrue((bool) $out->provisional);
        $svc = app(CostReconcileService::class);
        $this->assertCount(1, $svc->pending($m));
        $this->assertSame(0, $svc->run($m)['corrected']);                                      // still no real cost
        StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $cheese->id, 'qty' => 10, 'type' => 'receipt', 'unit_cost_cents' => 300]);
        $r = $svc->run($m);
        $this->assertSame(1, $r['corrected']);
        $this->assertSame(600, $r['delta_cents']);                                              // 2 kg that should have cost 3.00 each
        $this->assertSame(0, $svc->run($m)['corrected']);                                      // once only
        $this->assertSame(1, CostCorrection::count());
        $this->assertEquals(8, $this->bal($main, $cheese)[0]);                                  // stock untouched by the correction
        $ok = StockLedger::create(['site_id' => $s->id, 'stock_item_id' => $cheese->id, 'qty' => -1, 'type' => 'waste']);
        $this->assertFalse((bool) $ok->provisional);                                            // a normal outflow is not provisional
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->run($this->user('viewer'))));
    }

    public function test_the_supplier_statement_adds_invoices_and_takes_off_credits(): void
    {
        ['maker' => $m, 'boss' => $boss, 'site' => $s, 'sup' => $sup, 'flour' => $flour, 'po' => $po] = $this->world();
        $po->load('lines');
        app(InvoiceService::class)->enter($m, $po, 'INV-1', '2026-12-01', '38.00', [['purchase_order_line_id' => $po->lines[0]->id, 'qty' => '20', 'unit_cost' => '1.50'], ['purchase_order_line_id' => $po->lines[1]->id, 'qty' => '10', 'unit_cost' => '0.80']]);
        $ret = app(SupplierReturnService::class);
        $r = $ret->save($m, null, $s->id, $sup->id, null, null, 'Mouldy', [['stock_item_id' => $flour->id, 'qty' => '4', 'credit_price' => '1.50']]);
        $ret->act($boss, $r, 'post');
        $svc = app(SupplierStatementService::class);
        $st = $svc->statement($m, $sup, '2000-01-01', '2100-01-01');
        $this->assertSame(0, $st['opening']);
        $this->assertCount(2, $st['rows']);
        $this->assertSame(3800 - 600, $st['closing']);
        $this->assertSame(3200, $svc->statement($m, $sup, '2100-01-01', '2100-12-31')['opening']);
        $this->assertStringContainsString('Closing balance', $svc->csv($st, $sup));
        $local = $this->user('manager', ['all_sites' => false]);
        $this->assertSame(0, $svc->statement($local, $sup, '2000-01-01', '2100-01-01')['closing']);   // sees no site, sees nothing
    }

    public function test_the_screens_render_post_and_are_guarded(): void
    {
        ['site' => $s, 'sup' => $sup, 'flour' => $flour, 'rc' => $rc] = $this->world();
        $o = $this->user('owner');
        foreach (['docs.returns', 'docs.writeoffs', 'docs.storage_transfers', 'docs.landed', 'docs.statement', 'docs.corrections'] as $r) {
            $this->actingAs($o)->get(route($r))->assertOk();
        }
        $this->get(route('docs.landed', ['receipt' => $rc->id]))->assertOk()->assertSee('Flour');
        $this->get(route('docs.statement', ['supplier' => $sup->id]))->assertOk();
        $this->get(route('docs.statement', ['supplier' => $sup->id, 'csv' => 1]))->assertOk()->assertSee('Closing balance');
        $this->post(route('docs.landed.add'), ['receipt' => $rc->id, 'label' => 'Freight', 'amount' => '5', 'basis' => 'amount'])->assertSessionHasNoErrors();
        $this->assertSame(1, LandedCost::count());
        $this->post(route('docs.landed.add'), ['receipt' => $rc->id, 'label' => '', 'amount' => '5', 'basis' => 'amount'])->assertSessionHasErrors('form');
        $this->post(route('docs.returns.create'), ['site_id' => $s->id, 'supplier_id' => $sup->id, 'reason' => 'Bad', 'lines' => [['stock_item_id' => $flour->id, 'qty' => '2']]])->assertRedirect();
        $this->post(route('docs.writeoffs.create'), ['site_id' => $s->id, 'reason_code' => 'spoilage', 'lines' => [['stock_item_id' => $flour->id, 'qty' => '2']]])->assertRedirect();
        $this->post(route('docs.storage_transfers.post'), ['site_id' => $s->id, 'from_storage_id' => '', 'to_storage_id' => '', 'lines' => [['stock_item_id' => $flour->id, 'qty' => '2']]])->assertSessionHasErrors('form');
        $v = $this->user('viewer');
        foreach (['docs.returns', 'docs.writeoffs', 'docs.storage_transfers', 'docs.landed', 'docs.statement', 'docs.corrections'] as $r) {
            $this->actingAs($v)->get(route($r))->assertForbidden();
        }
        $acct = $this->user('accountant');
        $this->actingAs($acct)->get(route('docs.statement'))->assertOk();
        $this->actingAs($acct)->post(route('docs.landed.add'), ['receipt' => $rc->id, 'label' => 'X', 'amount' => '5', 'basis' => 'amount'])->assertForbidden();
        $this->actingAs($acct)->post(route('docs.writeoffs.create'), ['site_id' => $s->id, 'reason_code' => 'theft', 'lines' => [['stock_item_id' => $flour->id, 'qty' => '1']]])->assertForbidden();
    }
}
