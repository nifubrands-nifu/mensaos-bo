<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReprocessing;
use App\Models\Shift;
use App\Services\ShiftReprocessService;
use App\Support\ApiError;
use Tests\TestCase;

/** Phase 11k: moving closed sales to another till shift, with preview, reason, audit and idempotency (guide 1.7). */
class ShiftReprocessTest extends TestCase
{
    private function setUpSales(): array
    {
        [$site] = $this->site('AAA');
        foreach ([1, 2] as $id) {
            Shift::create(['site_id' => $site->id, 'pos_shift_id' => $id, 'cashier' => 'C'.$id, 'status' => $id === 1 ? 'closed' : 'open', 'opened_at' => now()->subHours(8 - $id)]);
        }
        foreach ([[10, 1000, 'cash'], [11, 500, 'card']] as [$o, $t, $method]) {
            Sale::create(['site_id' => $site->id, 'pos_order_id' => $o, 'status' => 'closed', 'waiter' => 'W', 'closed_at' => now(), 'business_date' => now()->toDateString(), 'total_cents' => $t, 'paid_cents' => $t, 'currency' => 'KES', 'pos_shift_id' => 1]);
            SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => $o, 'pos_order_id' => $o, 'method' => $method, 'amount_cents' => $t, 'pos_shift_id' => 1, 'paid_at' => now()]);
        }

        return [$site, Sale::where('site_id', $site->id)->pluck('id', 'pos_order_id')->all()];
    }

    public function test_preview_shows_what_each_shift_gains_and_loses_without_changing_anything(): void
    {
        $o = $this->user('owner');
        [$site, $ids] = $this->setUpSales();
        $p = app(ShiftReprocessService::class)->preview($o, $site->id, array_values($ids), 2);
        $this->assertSame(2, $p['sales']);
        $by = collect($p['shifts'])->keyBy('shift');
        $this->assertSame(-2, $by[1]['sales']);
        $this->assertSame(-1500, $by[1]['sales_cents']);
        $this->assertSame(1000, $by[2]['cash_cents']);
        $this->assertSame(500, $by[2]['other_cents']);
        $this->assertSame(1, Sale::find($ids[10])->pos_shift_id);   // nothing moved
    }

    public function test_apply_moves_sales_and_payments_logs_and_is_idempotent(): void
    {
        $o = $this->user('owner');
        [$site, $ids] = $this->setUpSales();
        $svc = app(ShiftReprocessService::class);
        $r = $svc->apply($o, $site->id, [$ids[10]], 2, 'Rung on the wrong till', 'key-1');
        $this->assertSame(1, $r['moved']);
        $this->assertSame(2, (int) Sale::find($ids[10])->pos_shift_id);
        $this->assertSame(2, (int) SalePayment::where('pos_order_id', 10)->value('pos_shift_id'));
        $this->assertSame(1, (int) Sale::find($ids[11])->pos_shift_id);
        $this->assertEquals(1000, Sale::find($ids[10])->total_cents);   // amounts untouched
        $this->assertDatabaseHas('audit_log', ['action' => 'sales.reprocessed']);
        $log = SaleReprocessing::firstOrFail();
        $this->assertSame([1, 2], [(int) $log->from_shift_id, (int) $log->to_shift_id]);

        $again = $svc->apply($o, $site->id, [$ids[10]], 2, 'Rung on the wrong till', 'key-1');
        $this->assertSame(0, $again['moved']);
        $this->assertSame(1, SaleReprocessing::count());
        $this->assertSame(1, \App\Models\AuditEntry::where('action', 'sales.reprocessed')->count());
    }

    public function test_permission_reason_site_and_target_are_enforced(): void
    {
        $viewer = $this->user('accountant');
        $o = $this->user('owner');
        [$site, $ids] = $this->setUpSales();
        $svc = app(ShiftReprocessService::class);
        foreach ([
            fn () => $svc->apply($viewer, $site->id, [$ids[10]], 2, 'A good reason', 'k'),
            fn () => $svc->apply($o, $site->id, [$ids[10]], 2, 'no', 'k'),
            fn () => $svc->apply($o, $site->id, [$ids[10]], 99, 'A good reason', 'k'),
            fn () => $svc->apply($o, $site->id, [], 2, 'A good reason', 'k'),
        ] as $try) {
            try {
                $try();
                $this->fail('should have been refused');
            } catch (ApiError) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, SaleReprocessing::count());
        $m = $this->user('manager', ['all_sites' => false]);   // sees no sites
        $this->expectException(ApiError::class);
        $svc->preview($m, $site->id, [$ids[10]], 2);
    }

    public function test_a_later_pos_event_cannot_move_a_corrected_sale_back(): void
    {
        $o = $this->user('owner');
        [$site, $ids] = $this->setUpSales();
        app(ShiftReprocessService::class)->apply($o, $site->id, [$ids[10]], 2, 'Wrong shift', 'key-9');
        $this->assertSame(2, ShiftReprocessService::shiftFor($site->id, 10, 1));
        $this->assertSame(1, ShiftReprocessService::shiftFor($site->id, 11, 1));
    }

    public function test_the_page_renders_and_previews(): void
    {
        $o = $this->user('owner');
        [$site, $ids] = $this->setUpSales();
        $this->actingAs($o)->get('/sales/reprocess?site='.$site->id)->assertOk()->assertSee('#10', false);
        $this->actingAs($o)->post('/sales/reprocess', ['site' => $site->id, 'do' => 'preview', 'sales' => [$ids[10]], 'to_shift' => 2])->assertOk()->assertSee('would move', false);
        $this->actingAs($o)->post('/sales/reprocess/apply', ['site' => $site->id, 'sales' => [$ids[10]], 'to_shift' => 2, 'reason' => 'Wrong till', 'key' => 'page-1'])->assertRedirect();
        $this->assertSame(2, (int) Sale::find($ids[10])->pos_shift_id);
    }
}
