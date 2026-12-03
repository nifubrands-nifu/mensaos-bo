<?php

namespace Tests\Feature;

use App\Models\PurchaseAdjustment;
use App\Models\PurchaseAdjustmentItem;
use App\Models\Setting;
use App\Services\InvoiceService;
use App\Services\PurchaseAdjustmentService;
use App\Services\PurchasingService;
use App\Services\StockReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Purchase adjustments engine: one-off line discounts, invoice adjustments, approval, price history, reports. */
class PurchaseAdjustmentsTest extends TestCase
{
    private function world(array $lineExtra = [], bool $receive = true): array
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('manager');
        $b = $this->user('manager');
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50'] + $lineExtra], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $line = $po->lines()->first();
        if ($receive) {
            $p->receive($b, $po, 'k1', [$line->id => '12'], 'DN-1', null);
        }

        return [$a, $b, $po->refresh(), $line->refresh(), $flour];
    }

    private function item(string $code): PurchaseAdjustmentItem
    {
        return PurchaseAdjustmentItem::where('code', $code)->firstOrFail();
    }

    public function test_line_discount_maths_for_percent_and_fixed(): void
    {
        $p = PurchaseAdjustmentService::lineDiscount(10, 200, 'percent', '10');
        $this->assertSame([2000, 200, 1800, 180], [$p['gross'], $p['discount'], $p['net'], $p['unit']]);
        $f = PurchaseAdjustmentService::lineDiscount(10, 200, 'fixed', '5');
        $this->assertSame([2000, 500, 1500, 150], [$f['gross'], $f['discount'], $f['net'], $f['unit']]);
        $none = PurchaseAdjustmentService::lineDiscount(10, 200, null, null);
        $this->assertSame(0, $none['discount']);
    }

    public function test_a_discount_larger_than_the_line_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        PurchaseAdjustmentService::lineDiscount(2, 100, 'fixed', '5');
    }

    public function test_purchase_line_discount_is_one_off_and_receipt_uses_the_discounted_cost(): void
    {
        [, , $po, $line, $flour] = $this->world(['discount_type' => 'percent', 'discount_value' => '10']);
        $this->assertSame(150, (int) $line->standard_unit_cost_cents);
        $this->assertSame(135, (int) $line->unit_cost_cents);
        $this->assertSame(300, (int) $line->discount_cents);
        $rl = DB::table('goods_receipt_lines')->first();
        $this->assertSame(135, (int) $rl->unit_cost_cents);
        $h = DB::table('purchase_price_history')->first();
        $this->assertSame(150, (int) $h->standard_cents);
        $this->assertSame(135, (int) $h->actual_cents);
        $this->assertGreaterThan(0, (int) $h->discount_cents);
        // the item master price is never overwritten
        $this->assertNotSame(135, (int) ($flour->refresh()->estimated_cost_cents ?? 0));
    }

    public function test_invoice_adjustment_reduces_the_total_and_waits_for_approval(): void
    {
        [$a, $b, $po, $line] = $this->world();
        $svc = app(InvoiceService::class);
        $adj = [['adjustment_item_id' => $this->item('ADJ-DISC')->id, 'amount' => '2.00']];
        // 12 x 1.50 = 18.00, less a 2.00 discount = 16.00
        $inv = $svc->enter($a, $po, 'INV-A', '2026-11-01', '16.00', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50']], $adj);
        $this->assertSame(-200, (int) $inv->adjustments_total_cents);
        $this->assertStringContainsString('needs approval', json_encode($inv->exceptions));   // it waits for approval, nothing else is wrong
        $a1 = PurchaseAdjustment::where('supplier_invoice_id', $inv->id)->firstOrFail();
        $this->assertSame('pending', $a1->approval_status);
        try {
            $svc->act($b, $inv, 'approve');
            $this->fail('approved with a pending adjustment');
        } catch (\Throwable) {
            $this->assertNotSame('approved', $inv->refresh()->status);
        }
        app(PurchaseAdjustmentService::class)->decide($b, $a1, 'approve');
        $svc->act($b, $inv->refresh(), 'approve');
        $this->assertSame('approved', $inv->refresh()->status);
        $this->assertNotNull($a1->refresh()->posted_at);
    }

    public function test_the_same_adjustment_twice_is_rejected(): void
    {
        [$a, , $po, $line] = $this->world();
        $row = ['adjustment_item_id' => $this->item('ADJ-DISC')->id, 'amount' => '1.00', 'reference' => 'X'];
        $this->expectException(ValidationException::class);
        app(InvoiceService::class)->enter($a, $po, 'INV-D', '2026-11-01', '16.00', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50']], [$row, $row]);
    }

    public function test_discounts_cannot_exceed_the_invoice_lines(): void
    {
        [$a, , $po, $line] = $this->world();
        $this->expectException(ValidationException::class);
        app(InvoiceService::class)->enter($a, $po, 'INV-E', '2026-11-01', '0.00', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50']],
            [['adjustment_item_id' => $this->item('ADJ-DISC')->id, 'amount' => '50.00']]);
    }

    public function test_the_new_reports_and_abc_xyz_thresholds_run(): void
    {
        $o = $this->user('manager');
        $svc = app(StockReportService::class);
        $this->assertNotNull($svc->run($o, 'supplier_discounts', []));
        $this->assertNotNull($svc->run($o, 'supplier_allowances', []));
        $this->assertNotNull($svc->run($o, 'abc_xyz', ['a_cut' => 70, 'b_cut' => 90]));
    }

    public function test_one_invoice_can_discount_some_lines_and_not_others(): void
    {
        [$a, $b, $po, $line, $flour] = $this->world();
        $po2 = $po->refresh();
        $svc = app(InvoiceService::class);
        // 12 x 1.50 = 18.00 less 10% = 16.20 (only this line is discounted)
        $inv = $svc->enter($a, $po2, 'INV-L', '2026-11-01', '16.20', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50', 'discount_type' => 'percent', 'discount_value' => '10']]);
        $l = $inv->lines()->first();
        $this->assertSame([150, 135, 180, 1620], [(int) $l->gross_unit_cost_cents, (int) $l->unit_cost_cents, (int) $l->discount_cents, (int) $l->net_cents]);
        $this->assertSame(1620, (int) $inv->lines_total_cents);
        $this->assertNull($inv->exceptions);   // a discount agreed on the invoice is not a price difference
        $this->assertSame(1, DB::table('supplier_invoice_lines')->where('discount_cents', '>', 0)->count());
    }

    public function test_an_invoice_line_discount_larger_than_the_line_is_rejected(): void
    {
        [$a, , $po, $line] = $this->world();
        $this->expectException(ValidationException::class);
        app(InvoiceService::class)->enter($a, $po, 'INV-M', '2026-11-01', '0.00', [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50', 'discount_type' => 'fixed', 'discount_value' => '99']]);
    }
}
