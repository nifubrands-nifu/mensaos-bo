<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Event;
use App\Models\PayrollRun;
use App\Models\PurchaseOrder;
use App\Models\StockItem;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Services\PurchasingService;
use App\Services\TxnDelete;
use App\Support\ApiError;
use App\Support\DateRange;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** Every transaction list can be viewed by date or range, edited while still a draft, and deleted only while it has touched nothing. */
class TransactionManageTest extends TestCase
{
    public function test_date_range_presets_and_custom(): void
    {
        $now = CarbonImmutable::parse('2026-12-15');
        $m = DateRange::parse(['range' => 'month'], $now);
        $this->assertSame(['2026-12-01', '2026-12-31', 'month'], [$m->from, $m->to, $m->preset]);
        $l = DateRange::parse(['range' => 'lastmonth'], $now);
        $this->assertSame(['2026-11-01', '2026-11-30'], [$l->from, $l->to]);
        $t = DateRange::parse(['range' => 'today'], $now);
        $this->assertSame(['2026-12-15', '2026-12-15'], [$t->from, $t->to]);
    }

    public function test_custom_range_swaps_and_ignores_bad_dates(): void
    {
        $r = DateRange::parse(['from' => '2026-12-20', 'to' => '2026-12-01']);
        $this->assertSame(['2026-12-01', '2026-12-20'], [$r->from, $r->to]);
        $bad = DateRange::parse(['from' => '2026-02-31', 'to' => 'nonsense']);
        $this->assertFalse($bad->active());
        $this->assertSame('All dates', $bad->label());
    }

    private function draftPo(): array
    {
        $u = $this->user('manager');
        [$site] = $this->site('AAA');
        $svc = app(PurchasingService::class);
        $sup = $svc->saveSupplier($u, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $item = $svc->saveStockItem($u, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $svc->saveOrder($u, null, $site->id, $sup->id, [['stock_item_id' => $item->id, 'qty' => '5', 'unit_cost' => '2.00']], '2026-12-01', null);

        return [$u, $po, $site];
    }

    public function test_draft_purchase_order_can_be_deleted_and_is_audited(): void
    {
        [$u, $po] = $this->draftPo();
        $this->assertTrue(TxnDelete::can($u, 'purchase_order', $po));
        $msg = app(TxnDelete::class)->delete($u, 'purchase_order', $po->id, 'entered twice');
        $this->assertStringContainsString('deleted', $msg);
        $this->assertNull(PurchaseOrder::find($po->id));
        $this->assertTrue(AuditEntry::where('action', 'purchase_order.deleted')->where('entity_id', (string) $po->id)->exists());
    }

    public function test_submitted_order_cannot_be_deleted(): void
    {
        [$u, $po] = $this->draftPo();
        $po->update(['status' => 'submitted']);
        $this->expectException(ApiError::class);
        app(TxnDelete::class)->delete($u, 'purchase_order', $po->id);
    }

    public function test_viewer_cannot_delete(): void
    {
        [, $po] = $this->draftPo();
        $viewer = $this->user('viewer');
        $this->assertNotNull(TxnDelete::blocker($viewer, 'purchase_order', $po));
    }

    public function test_draft_transfer_deletes_but_sent_does_not(): void
    {
        $u = $this->user('manager');
        [$a] = $this->site('AAA');
        [$b] = $this->site('BBB');
        $t = StockTransfer::create(['number' => 'TRF-1', 'from_site_id' => $a->id, 'to_site_id' => $b->id, 'status' => 'draft', 'created_by' => $u->id]);
        $this->assertTrue(TxnDelete::can($u, 'stock_transfer', $t));
        $t->update(['status' => 'sent']);
        $this->assertNotNull(TxnDelete::blocker($u, 'stock_transfer', $t));
    }

    public function test_calculated_payroll_run_can_be_deleted_but_approved_cannot(): void
    {
        $u = $this->user('owner');
        $run = PayrollRun::create(['period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'currency' => 'KES', 'status' => 'calculated', 'created_by' => $u->id, 'number' => 'PR-1']);
        $this->assertTrue(TxnDelete::can($u, 'payroll_run', $run));
        $run->update(['status' => 'approved']);
        $this->assertNotNull(TxnDelete::blocker($u, 'payroll_run', $run));
    }

    public function test_unknown_type_is_refused(): void
    {
        $this->expectException(ApiError::class);
        TxnDelete::type('nope');
    }

    public function test_delete_route_redirects_with_message(): void
    {
        [$u, $po] = $this->draftPo();
        $this->actingAs($u)->post(route('txn.delete', ['purchase_order', $po->id]))->assertRedirect(route('purchasing.orders'))->assertSessionHas('ok');
        $this->assertNull(PurchaseOrder::find($po->id));
    }

    public function test_lists_accept_date_filters(): void
    {
        $u = $this->user('owner');
        foreach (['expenses.index', 'invoices.index', 'stockctl.transfers', 'req.index', 'payroll.index', 'bq.events'] as $name) {
            $this->actingAs($u)->get(route($name, ['from' => '2026-01-01', 'to' => '2026-12-31']))->assertOk();
            $this->actingAs($u)->get(route($name, ['range' => 'month']))->assertOk();
        }
    }
}
