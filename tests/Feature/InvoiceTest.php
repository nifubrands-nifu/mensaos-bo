<?php

namespace Tests\Feature;

use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\SupplierInvoice;
use App\Services\InvoiceService;
use App\Services\PurchasingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 12d: supplier invoices and the three-way match. */
class InvoiceTest extends TestCase
{
    private function world(bool $receive = true): array
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('manager');
        $b = $this->user('manager');
        [$site] = $this->site('AAA');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg']);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '1.50']], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $line = $po->lines()->first();
        if ($receive) {
            $p->receive($b, $po, 'k1', [$line->id => '12'], 'DN-1', null);
        }

        return [app(InvoiceService::class), $a, $b, $po->refresh(), $line];
    }

    private function lines($line, $qty, $cost): array
    {
        return [['purchase_order_line_id' => $line->id, 'qty' => $qty, 'unit_cost' => $cost]];
    }

    public function test_a_matching_invoice_has_no_exceptions_and_the_due_date_follows_the_terms(): void
    {
        [$svc, $a, $b, $po, $line] = $this->world();
        $inv = $svc->enter($a, $po, 'INV-1', '2026-11-01', '18.00', $this->lines($line, '12', '1.50'));
        $this->assertNull($inv->exceptions);
        $this->assertSame('2026-12-01', $inv->due_date->toDateString());
        $this->assertSame(1800, $inv->lines_total_cents);
        $svc->act($b, $inv, 'approve');
        $this->assertSame('approved', $inv->refresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'invoice.approve']);
    }

    public function test_differences_are_flagged_and_need_a_reason_to_approve(): void
    {
        [$svc, $a, $b, $po, $line] = $this->world();
        // 15 kg invoiced but 12 received, at 1.80 instead of 1.50, and the printed total is off
        $inv = $svc->enter($a, $po, 'INV-2', '2026-11-01', '30.00', $this->lines($line, '15', '1.80'));
        $text = implode(' | ', $inv->exceptions);
        $this->assertStringContainsString('only 12', $text);
        $this->assertStringContainsString('ordered at 1.50', $text);
        $this->assertStringContainsString('differs from its lines', $text);
        try {
            $svc->act($b, $inv, 'approve');
            $this->fail('approved without a reason');
        } catch (ValidationException) {
            $this->assertSame('entered', $inv->refresh()->status);
        }
        $svc->act($b, $inv, 'approve', 'Supplier raised the price; agreed by phone');
        $this->assertSame('approved', $inv->refresh()->status);
        $this->assertDatabaseHas('audit_log', ['action' => 'invoice.approve', 'reason' => 'Supplier raised the price; agreed by phone']);
    }

    public function test_a_small_price_difference_within_tolerance_is_not_flagged(): void
    {
        [$svc, $a, , $po, $line] = $this->world();
        $inv = $svc->enter($a, $po, 'INV-3', '2026-11-01', '18.12', $this->lines($line, '12', '1.51'));   // 0.67% over
        $this->assertNull($inv->exceptions);
    }

    public function test_the_same_invoice_cannot_be_entered_twice_and_quantities_are_not_invoiced_twice(): void
    {
        [$svc, $a, , $po, $line] = $this->world();
        $svc->enter($a, $po, 'INV-4', '2026-11-01', '9.00', $this->lines($line, '6', '1.50'));
        try {
            $svc->enter($a, $po, 'INV-4', '2026-11-02', '9.00', $this->lines($line, '6', '1.50'));
            $this->fail('duplicate number');
        } catch (ValidationException) {
            $this->assertSame(1, SupplierInvoice::count());
        }
        $this->assertEquals(6, $svc->uninvoiced($po->load('lines'))[$line->id]);
        $second = $svc->enter($a, $po, 'INV-5', '2026-11-02', '13.50', $this->lines($line, '9', '1.50'));   // 6 left, invoiced 9
        $this->assertStringContainsString('only 6', $second->exceptions[0]);
        $svc->act($a, $second, 'void', 'Wrong quantity');
        $this->assertEquals(6, $svc->uninvoiced($po->load('lines'))[$line->id]);   // a void invoice frees its quantity
    }

    public function test_rules_states_and_permissions(): void
    {
        [$svc, $a, $b, $po, $line] = $this->world();
        $inv = $svc->enter($a, $po, 'INV-6', '2026-11-01', '18.00', $this->lines($line, '12', '1.50'));
        try {
            $svc->act($a, $inv, 'approve');
            $this->fail('self approval');
        } catch (ApiError $e) {
            $this->assertSame('SELF_APPROVAL', $e->errorCode);
        }
        try {
            $svc->act($this->user('accountant'), $inv, 'approve');
            $this->fail('accountant approved');
        } catch (ApiError $e) {
            $this->assertSame('FORBIDDEN', $e->errorCode);
        }
        $svc->act($a, $inv, 'dispute', 'Price looks wrong');
        $this->assertSame('disputed', $inv->refresh()->status);
        try {
            $svc->act($b, $inv, 'approve');
            $this->fail('disputed approved without reason');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->act($b, $inv, 'approve', 'Resolved with the supplier');
        try {
            $svc->act($a, $inv, 'void', 'oops');
            $this->fail('voided after approval');
        } catch (ApiError $e) {
            $this->assertSame('BAD_STATE', $e->errorCode);
        }
        foreach ([['', '2026-11-01', '1'], ['X', '2026-13-45', '1'], ['Y', '2026-11-01', 'abc']] as [$no, $d, $t]) {
            try {
                $svc->enter($a, $po, $no, $d, $t, $this->lines($line, '1', '1.50'));
                $this->fail('accepted bad header');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_an_order_with_nothing_received_cannot_be_invoiced(): void
    {
        [$svc, $a, , $po, $line] = $this->world(false);
        $this->expectException(ApiError::class);
        $svc->enter($a, $po, 'INV-7', '2026-11-01', '1.50', $this->lines($line, '1', '1.50'));
    }

    public function test_payables_show_approved_invoices_with_lateness_and_respect_sites(): void
    {
        [$svc, $a, $b, $po, $line] = $this->world();
        $inv = $svc->enter($a, $po, 'INV-8', now()->subDays(40)->toDateString(), '18.00', $this->lines($line, '12', '1.50'));   // due 10 days ago
        $this->assertSame([], $svc->payables($a));   // not approved yet
        $svc->act($b, $inv, 'approve');
        $p = $svc->payables($a);
        $this->assertCount(1, $p);
        $this->assertSame(10, $p[0]['days_late']);
        [$other] = $this->site('BBB');
        $m = $this->user('manager', ['all_sites' => false]);
        $m->sites()->sync([$other->id]);
        $this->assertSame([], $svc->payables($m));
        $this->actingAs($m)->get(route('invoices.show', $inv))->assertForbidden();
    }

    public function test_the_screens_work(): void
    {
        [$svc, $a, $b, $po, $line] = $this->world();
        $this->actingAs($a)->get(route('invoices.index'))->assertOk();
        $this->get(route('invoices.new', ['po' => $po->id]))->assertOk()->assertSee('Flour');
        $this->post(route('invoices.store'), ['po' => $po->id, 'invoice_no' => 'W-1', 'invoice_date' => '2026-11-01', 'stated_total' => '18', 'lines' => [['purchase_order_line_id' => $line->id, 'qty' => '12', 'unit_cost' => '1.50']]])->assertRedirect();
        $inv = SupplierInvoice::firstOrFail();
        $this->get(route('invoices.show', $inv))->assertOk()->assertSee('Matches the order');
        $this->post(route('invoices.act', [$inv, 'approve']))->assertSessionHasErrors('form');   // the one who entered it cannot approve
        $this->actingAs($b)->post(route('invoices.act', [$inv, 'approve']))->assertRedirect();
        $this->assertSame('approved', $inv->refresh()->status);
        $this->actingAs($this->user('accountant'))->get(route('invoices.index'))->assertOk();
        $this->actingAs($this->user('viewer'))->get(route('invoices.index'))->assertForbidden();
    }
}
