<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\StockCount;
use App\Models\StockItem;
use App\Models\StockLedger;
use App\Services\PurchasingService;
use App\Services\StockControlService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12b: stock counts and transfers between sites. */
class StockControlTest extends TestCase
{
    private function world(): array
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('manager');
        $b = $this->user('manager');
        [$s1] = $this->site('AAA');
        [$s2] = $this->site('BBB');
        $p = app(PurchasingService::class);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $milk = $p->saveStockItem($a, null, ['code' => 'MILK', 'name' => 'Milk', 'unit' => 'l']);
        foreach ([[$flour, 10], [$milk, 4]] as [$i, $q]) {
            StockLedger::create(['site_id' => $s1->id, 'stock_item_id' => $i->id, 'qty' => $q, 'type' => 'receipt']);
        }

        return [app(StockControlService::class), $a, $b, $s1, $s2, $flour, $milk];
    }

    private function on(int $site, StockItem $i): float
    {
        return (float) StockLedger::where('site_id', $site)->where('stock_item_id', $i->id)->sum('qty');
    }

    public function test_a_count_posts_only_approved_variances_and_needs_a_second_person(): void
    {
        [$svc, $a, $b, $s1, , $flour, $milk] = $this->world();
        $c = $svc->startCount($a, $s1->id, null);
        $this->assertSame('open', $c->status);
        try {
            $svc->startCount($b, $s1->id, null);
            $this->fail('second count');
        } catch (ApiError $e) {
            $this->assertSame('COUNT_IN_PROGRESS', $e->errorCode);
        }
        $lf = $c->lines()->where('stock_item_id', $flour->id)->first();
        $lm = $c->lines()->where('stock_item_id', $milk->id)->first();
        $this->assertEquals(10, $lf->expected_qty);
        try {
            $svc->countAction($a, $c, 'submit');
            $this->fail('empty submit');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->saveCounts($a, $c, [$lf->id => '8.5', $lm->id => '']);
        $svc->countAction($a, $c, 'submit');
        try {
            $svc->countAction($a, $c, 'approve');
            $this->fail('self approval');
        } catch (ApiError $e) {
            $this->assertSame('SELF_APPROVAL', $e->errorCode);
        }
        $this->assertEquals(10, $this->on($s1->id, $flour));   // nothing posted yet
        $svc->countAction($b, $c, 'approve');
        $this->assertEquals(8.5, $this->on($s1->id, $flour));
        $this->assertEquals(4, $this->on($s1->id, $milk));      // not counted, left alone
        $this->assertSame(1, StockLedger::where('type', 'count')->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'count.approve']);
        try {
            $svc->countAction($b, $c, 'approve');
            $this->fail('approved twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertSame(1, StockLedger::where('type', 'count')->count());
        }
    }

    public function test_a_count_is_refused_when_stock_moved_underneath_it_and_can_be_sent_back_or_cancelled(): void
    {
        [$svc, $a, $b, $s1, , $flour] = $this->world();
        $c = $svc->startCount($a, $s1->id, null);
        $lf = $c->lines()->where('stock_item_id', $flour->id)->first();
        $svc->saveCounts($a, $c, [$lf->id => '0']);   // expected 10, counted 0: −10
        $svc->countAction($a, $c, 'submit');
        try {
            $svc->countAction($b, $c, 'reject');
            $this->fail('no reason');
        } catch (ValidationException) {
            $this->assertSame('submitted', $c->refresh()->status);
        }
        $svc->countAction($b, $c, 'reject', 'Recount the dry store');
        $this->assertSame('open', $c->refresh()->status);
        $svc->countAction($a, $c, 'submit');
        app(PurchasingService::class)->move($b, $s1->id, $flour->id, 'waste', '3', 'Spilt');   // stock is now 7, the −10 no longer fits
        try {
            $svc->countAction($b, $c, 'approve');
            $this->fail('stale');
        } catch (ApiError $e) {
            $this->assertSame('STALE_COUNT', $e->errorCode);
        }
        $svc->countAction($b, $c, 'cancel', 'Stock moved');
        $this->assertSame('cancelled', $c->refresh()->status);
        $this->assertSame(0, StockLedger::where('type', 'count')->count());
        $this->assertNotNull($svc->startCount($a, $s1->id, null));   // a new count may start once the old one is finished
    }

    public function test_a_transfer_moves_stock_only_when_sent_and_received_and_records_a_shortfall(): void
    {
        [$svc, $a, $b, $s1, $s2, $flour, $milk] = $this->world();
        $t = $svc->saveTransfer($a, null, $s1->id, $s2->id, [['stock_item_id' => $flour->id, 'qty' => '6'], ['stock_item_id' => $milk->id, 'qty' => '4']], null);
        $this->assertSame('draft', $t->status);
        $this->assertEquals(10, $this->on($s1->id, $flour));
        $svc->sendOrCancel($a, $t, 'send');
        $this->assertEquals(4, $this->on($s1->id, $flour));
        $this->assertEquals(0, $this->on($s2->id, $flour));
        try {
            $svc->sendOrCancel($a, $t, 'send');
            $this->fail('sent twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertEquals(4, $this->on($s1->id, $flour));
        }
        $lf = $t->lines()->where('stock_item_id', $flour->id)->first();
        try {
            $svc->receiveTransfer($b, $t, [$lf->id => '7'], null);
            $this->fail('more than sent');
        } catch (ApiError $e) {
            $this->assertSame('OVER_RECEIPT', $e->errorCode);
        }
        try {
            $svc->receiveTransfer($b, $t, [$lf->id => '5'], null);
            $this->fail('short without a reason');
        } catch (ValidationException) {
            $this->assertSame('sent', $t->refresh()->status);
        }
        $svc->receiveTransfer($b, $t, [$lf->id => '5'], 'One bag split');
        $this->assertSame('received', $t->refresh()->status);
        $this->assertEquals(5, $this->on($s2->id, $flour));
        $this->assertEquals(4, $this->on($s2->id, $milk));   // blank = all arrived
        $this->assertEquals(5, $lf->refresh()->received_qty);
        $this->assertDatabaseHas('audit_log', ['action' => 'transfer.receive', 'reason' => 'One bag split']);
        try {
            $svc->receiveTransfer($b, $t, [], null);
            $this->fail('received twice');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
            $this->assertEquals(5, $this->on($s2->id, $flour));
        }
    }

    public function test_transfer_rules(): void
    {
        [$svc, $a, , $s1, $s2, $flour] = $this->world();
        foreach ([[$s1->id, [['stock_item_id' => $flour->id, 'qty' => '1']]], [$s2->id, []], [$s2->id, [['stock_item_id' => $flour->id, 'qty' => '0']]]] as $i => [$to, $lines]) {
            try {
                $svc->saveTransfer($a, null, $s1->id, $to, $lines, null);
                $this->fail("accepted $i");
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $t = $svc->saveTransfer($a, null, $s1->id, $s2->id, [['stock_item_id' => $flour->id, 'qty' => '50']], null);
        try {
            $svc->sendOrCancel($a, $t, 'send');
            $this->fail('not enough stock');
        } catch (ApiError $e) {
            $this->assertSame('INSUFFICIENT_STOCK', $e->errorCode);
            $this->assertSame('draft', $t->refresh()->status);
            $this->assertSame(0, StockLedger::where('type', 'transfer_out')->count());
        }
        $svc->sendOrCancel($a, $t, 'cancel', 'Not needed');
        $this->assertSame('cancelled', $t->refresh()->status);
    }

    public function test_site_scope_and_permissions(): void
    {
        [$svc, $a, , $s1, $s2, $flour] = $this->world();
        $t = $svc->saveTransfer($a, null, $s1->id, $s2->id, [['stock_item_id' => $flour->id, 'qty' => '2']], null);
        $svc->sendOrCancel($a, $t, 'send');
        $onlyFrom = $this->user('manager', ['all_sites' => false]);
        $onlyFrom->sites()->sync([$s1->id]);
        try {
            $svc->receiveTransfer($onlyFrom, $t, [], null);   // only the receiving site may book it
            $this->fail('received at the wrong site');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $acct = $this->user('accountant');
        try {
            $svc->startCount($acct, $s1->id, null);
            $this->fail('accountant counted');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
    }

    public function test_the_screens_work(): void
    {
        [$svc, $a, $b, $s1, $s2, $flour] = $this->world();
        $this->actingAs($a);
        foreach (['stockctl.counts', 'stockctl.transfers', 'stockctl.transfer.new'] as $n) {
            $this->get(route($n))->assertOk();
        }
        $this->post(route('stockctl.count.start'), ['site' => $s1->id])->assertRedirect();
        $c = StockCount::firstOrFail();
        $this->get(route('stockctl.count', $c))->assertOk()->assertSee('Flour');
        $line = $c->lines()->where('stock_item_id', $flour->id)->first();
        $this->post(route('stockctl.count.save', $c), ['do' => 'submit', 'counted' => [$line->id => '9']])->assertRedirect();
        $this->assertSame('submitted', $c->refresh()->status);
        $this->post(route('stockctl.count.act', [$c, 'approve']))->assertSessionHasErrors('form');
        $this->actingAs($b)->post(route('stockctl.count.act', [$c, 'approve']))->assertRedirect();
        $this->assertEquals(9, $this->on($s1->id, $flour));
        $this->actingAs($a)->post(route('stockctl.transfer.create'), ['from_site_id' => $s1->id, 'to_site_id' => $s2->id, 'lines' => [['stock_item_id' => $flour->id, 'qty' => '3']]])->assertRedirect();
        $t = \App\Models\StockTransfer::firstOrFail();
        $this->get(route('stockctl.transfer', $t))->assertOk()->assertSee($t->number);
        $this->post(route('stockctl.transfer.act', [$t, 'send']))->assertRedirect();
        $this->actingAs($b)->post(route('stockctl.transfer.act', [$t, 'receive']), [])->assertRedirect();
        $this->assertEquals(3, $this->on($s2->id, $flour));
        $this->actingAs($this->user('viewer'))->get(route('stockctl.counts'))->assertForbidden();
    }
}
