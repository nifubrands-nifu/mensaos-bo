<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Models\Supplier;
use App\Services\PurchasingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12a: suppliers, stock items, purchase order states, receiving, the stock ledger. */
class PurchasingTest extends TestCase
{
    private function setup2(): array
    {
        $maker = $this->user('manager');
        $boss = $this->user('manager');
        [$site] = $this->site('AAA');
        $svc = app(PurchasingService::class);
        $sup = $svc->saveSupplier($maker, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $svc->saveStockItem($maker, null, ['code' => 'flour', 'name' => 'Flour', 'unit' => 'kg', 'reorder_level' => 10]);
        $milk = $svc->saveStockItem($maker, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l']);

        return [$svc, $maker, $boss, $site, $sup, $flour, $milk];
    }

    private function draft(): array
    {
        [$svc, $maker, $boss, $site, $sup, $flour, $milk] = $this->setup2();
        $po = $svc->saveOrder($maker, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50'], ['stock_item_id' => $milk->id, 'qty' => '10', 'unit_cost' => '0.80']], '2026-12-01', null);

        return [$svc, $maker, $boss, $site, $po->refresh(), $flour, $milk];
    }

    public function test_master_data_is_validated(): void
    {
        [$svc, $maker] = $this->setup2();
        $this->assertSame('FLOUR', StockItem::where('name', 'Flour')->value('code'));
        foreach ([['name' => ''], ['name' => 'Fresh Foods'], ['name' => 'X', 'email' => 'nope'], ['name' => 'Y', 'payment_terms_days' => 999]] as $bad) {
            try {
                $svc->saveSupplier($maker, null, $bad);
                $this->fail('accepted');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $this->expectException(ValidationException::class);
        $svc->saveStockItem($maker, null, ['code' => 'FLOUR', 'name' => 'Dup', 'unit' => 'kg']);
    }

    public function test_a_draft_needs_valid_lines_and_the_total_is_computed(): void
    {
        [$svc, $maker, , , $po] = $this->draft();
        $this->assertSame('draft', $po->status);
        $this->assertSame('PO-'.str_pad((string) $po->id, 5, '0', STR_PAD_LEFT), $po->number);
        $this->assertSame(3800, $po->load('lines')->totalCents());   // 20×1.50 + 10×0.80
        $this->assertDatabaseHas('audit_log', ['action' => 'po.create']);
        foreach ([[], [['stock_item_id' => '', 'qty' => '', 'unit_cost' => '']], [['stock_item_id' => 1, 'qty' => '0', 'unit_cost' => '1']], [['stock_item_id' => 1, 'qty' => '1', 'unit_cost' => '-1']],
            [['stock_item_id' => 1, 'qty' => '1', 'unit_cost' => '1'], ['stock_item_id' => 1, 'qty' => '2', 'unit_cost' => '1']]] as $lines) {
            try {
                $svc->saveOrder($maker, null, $po->site_id, $po->supplier_id, $lines, null, null);
                $this->fail('accepted bad lines');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_states_move_only_along_the_allowed_path_with_separation_of_duties(): void
    {
        [$svc, $maker, $boss, , $po] = $this->draft();
        Setting::put('require_second_approver', true);
        try {
            $svc->transition($maker, $po, 'approve');
            $this->fail('approved a draft');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $svc->transition($maker, $po, 'submit');
        try {
            $svc->transition($maker, $po, 'approve');
            $this->fail('self approval');
        } catch (ApiError $e) {
            $this->assertSame('SELF_APPROVAL', $e->errorCode);
        }
        try {
            $svc->transition($boss, $po, 'reject');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertSame('submitted', $po->refresh()->status);
        }
        $svc->transition($boss, $po, 'reject', 'Wrong supplier');
        $this->assertSame('draft', $po->refresh()->status);
        $svc->transition($maker, $po, 'submit');
        $svc->transition($boss, $po, 'approve');
        $this->assertSame('approved', $po->refresh()->status);
        $this->assertSame($boss->id, $po->approved_by);
        $this->assertDatabaseHas('audit_log', ['action' => 'po.approve', 'entity_type' => 'purchase_order']);
        $this->expectException(ApiError::class);   // an approved order is no longer editable
        $svc->saveOrder($maker, $po, $po->site_id, $po->supplier_id, [['stock_item_id' => 1, 'qty' => 1, 'unit_cost' => 1]], null, null);
    }

    public function test_permissions_are_enforced_in_the_service(): void
    {
        [$svc, $maker, , , $po] = $this->draft();
        $svc->transition($maker, $po, 'submit');
        $viewer = $this->user('accountant');
        try {
            $svc->transition($viewer, $po, 'approve');
            $this->fail('approved');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $this->assertSame('submitted', $po->refresh()->status);
    }

    public function test_receiving_adds_stock_at_the_agreed_cost_in_parts_and_cannot_over_receive(): void
    {
        [$svc, $maker, $boss, $site, $po, $flour, $milk] = $this->draft();
        $svc->transition($maker, $po, 'submit');
        $svc->transition($boss, $po, 'approve');
        $lf = $po->lines()->where('stock_item_id', $flour->id)->first();
        $lm = $po->lines()->where('stock_item_id', $milk->id)->first();

        $r = $svc->receive($boss, $po, 'key-1', [$lf->id => '12'], 'DN-77', null);
        $this->assertFalse($r['replayed']);
        $this->assertSame('partially_received', $po->refresh()->status);
        $this->assertEquals(12, StockLedger::where('stock_item_id', $flour->id)->sum('qty'));
        $this->assertSame(150, (int) StockLedger::where('stock_item_id', $flour->id)->value('unit_cost_cents'));

        // retry of the same request: nothing is added twice
        $again = $svc->receive($boss, $po, 'key-1', [$lf->id => '12'], 'DN-77', null);
        $this->assertTrue($again['replayed']);
        $this->assertSame(1, GoodsReceipt::count());
        $this->assertEquals(12, StockLedger::where('stock_item_id', $flour->id)->sum('qty'));

        try {
            $svc->receive($boss, $po, 'key-2', [$lf->id => '9'], null, null);   // only 8 left
            $this->fail('over receipt');
        } catch (ApiError $e) {
            $this->assertSame('OVER_RECEIPT', $e->errorCode);
            $this->assertSame(1, GoodsReceipt::count());
        }
        try {
            $svc->transition($maker, $po, 'cancel', 'oops');
            $this->fail('cancelled after receipt');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $svc->receive($boss, $po, 'key-3', [$lf->id => '8', $lm->id => '10'], null, null);
        $this->assertSame('received', $po->refresh()->status);
        try {
            $svc->receive($boss, $po, 'key-4', [$lf->id => '1'], null, null);
            $this->fail('received on a finished order');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        $rows = collect($svc->onHand($boss, $site->id))->keyBy('code');
        $this->assertEquals(20, $rows['FLOUR']['on_hand']);
        $this->assertFalse($rows['FLOUR']['low']);
        $this->assertDatabaseHas('audit_log', ['action' => 'po.receive']);
    }

    public function test_a_partly_received_order_can_be_closed_with_a_reason(): void
    {
        [$svc, $maker, $boss, , $po, $flour] = $this->draft();
        $svc->transition($maker, $po, 'submit');
        $svc->transition($boss, $po, 'approve');
        $svc->receive($boss, $po, 'k', [$po->lines()->first()->id => '5'], null, null);
        $svc->transition($maker, $po, 'close', 'Supplier cannot deliver the rest');
        $this->assertSame('closed', $po->refresh()->status);
    }

    public function test_waste_and_corrections_need_a_reason_and_cannot_go_below_zero(): void
    {
        [$svc, $maker, $boss, $site, $po, $flour] = $this->draft();
        $svc->transition($maker, $po, 'submit');
        $svc->transition($boss, $po, 'approve');
        $svc->receive($boss, $po, 'k', [$po->lines()->where('stock_item_id', $flour->id)->first()->id => '5'], null, null);
        $svc->move($boss, $site->id, $flour->id, 'waste', '2', 'Spilt');   // positive input still removes
        $this->assertEquals(3, StockLedger::where('stock_item_id', $flour->id)->sum('qty'));
        try {
            $svc->move($boss, $site->id, $flour->id, 'waste', '4', 'Dropped');
            $this->fail('below zero');
        } catch (ApiError $e) {
            $this->assertSame('BELOW_ZERO', $e->errorCode);
        }
        try {
            $svc->move($boss, $site->id, $flour->id, 'adjustment', '1', '');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertEquals(3, StockLedger::where('stock_item_id', $flour->id)->sum('qty'));
        }
        $svc->move($boss, $site->id, $flour->id, 'adjustment', '-1', 'Count was short');
        $low = collect($svc->onHand($boss, $site->id))->firstWhere('code', 'FLOUR');
        $this->assertEquals(2, $low['on_hand']);
        $this->assertTrue($low['low']);   // reorder level is 10
    }

    public function test_site_limited_users_cannot_touch_other_sites(): void
    {
        [$svc, $maker, , $site, $po] = $this->draft();
        [$other] = $this->site('BBB');
        $m = $this->user('manager', ['all_sites' => false]);
        $m->sites()->sync([$other->id]);
        try {
            $svc->transition($m, $po, 'submit');
            $this->fail('crossed sites');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $this->actingAs($m)->get(route('purchasing.show', $po))->assertForbidden();
    }

    public function test_the_screens_work(): void
    {
        [$svc, $maker, $boss, $site, $po] = $this->draft();
        \App\Models\Setting::put('require_second_approver', true);
        $this->actingAs($maker);
        foreach (['purchasing.suppliers', 'purchasing.items', 'purchasing.orders', 'purchasing.new', 'purchasing.stock'] as $name) {
            $this->get(route($name))->assertOk();
        }
        $this->get(route('purchasing.show', $po))->assertOk()->assertSee($po->number);
        $this->get(route('purchasing.edit', $po))->assertOk();
        $this->post(route('purchasing.act', [$po, 'submit']))->assertRedirect();
        $this->assertSame('submitted', $po->refresh()->status);
        $this->post(route('purchasing.act', [$po, 'approve']))->assertRedirect()->assertSessionHasErrors('form');   // the maker cannot approve
        $this->actingAs($boss)->post(route('purchasing.act', [$po, 'approve']))->assertRedirect();
        $this->assertSame('approved', $po->refresh()->status);
        $this->get(route('purchasing.show', $po))->assertOk()->assertSee('Receive goods');
        $viewer = $this->user('viewer');
        $this->actingAs($viewer)->get(route('purchasing.orders'))->assertForbidden();
        $acct = $this->user('accountant');
        $this->actingAs($acct)->get(route('purchasing.orders'))->assertOk();
        $this->actingAs($acct)->post(route('purchasing.receive', $po), ['key' => 'x', 'qty' => []])->assertForbidden();
    }
}
