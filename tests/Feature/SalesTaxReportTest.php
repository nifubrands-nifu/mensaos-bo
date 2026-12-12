<?php

namespace Tests\Feature;

use App\Models\ConfigEntry;
use App\Services\TaxReportService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Tax, levy and service charge kept per sale and reported for KRA reconciliation; the setup page. */
class SalesTaxReportTest extends TestCase
{
    private function close(string $token, int $id, array $tax, int $fee = 0): void
    {
        $at = now()->toDateString().'T10:00:00Z';
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [['event_id' => "order.closed:$id", 'type' => 'order.closed', 'occurred_at' => $at, 'payload' => ['order_id' => $id, 'order_type' => 'table', 'closed_at' => $at,
            'currency' => 'KES', 'subtotal_cents' => 10000, 'fee_cents' => $fee, 'tax_cents' => array_sum(array_column($tax, 'amount_cents')), 'total_cents' => 10000 + $fee, 'tax_lines' => $tax, 'lines' => []]]]], $this->bearer($token))->assertOk();
    }

    public function test_each_tax_levy_and_service_charge_is_kept_and_reported_without_doubling(): void
    {
        [$site, $token] = $this->site();
        $vat = ['code' => 'VAT', 'name' => 'VAT 16%', 'kind' => 'tax', 'rate' => 16, 'inclusive' => true, 'taxable_cents' => 8621, 'amount_cents' => 1379];
        $lev = ['code' => 'TL', 'name' => 'Tourism levy', 'kind' => 'levy', 'rate' => 2, 'inclusive' => false, 'taxable_cents' => 8621, 'amount_cents' => 172];
        $this->close($token, 1, [$vat, $lev], 500);
        $this->close($token, 2, [$vat]);
        $this->close($token, 1, [$vat, $lev], 500);   // a re-sent sale must not double
        $this->assertSame(3, DB::table('sale_taxes')->count());
        $res = app(TaxReportService::class)->run($this->user('owner'), 'sales_tax_summary', ['site' => $site->id]);
        $by = collect($res['rows'])->keyBy('code');
        $this->assertSame(2758, (int) $by['VAT']['amount']);
        $this->assertSame(2, (int) $by['VAT']['receipts']);
        $this->assertSame(172, (int) $by['TL']['amount']);
        $this->assertSame('Levy', $by['TL']['kind']);
        $this->assertSame(500, (int) $by['SERVICE']['amount']);
        $per = app(TaxReportService::class)->run($this->user('owner'), 'sales_tax_receipts', ['site' => $site->id]);
        $this->assertCount(2, $per['rows']);
        $this->assertStringContainsString('TL 1.72', collect($per['rows'])->firstWhere('receipt', '#1')['detail']);
    }

    public function test_setup_page_lists_taxes_and_the_vat_preset_adds_once(): void
    {
        $this->actingAs($this->user('owner'))->get(route('taxes.setup'))->assertOk()->assertSee('Taxes');
        $this->actingAs($this->user('owner'))->post(route('taxes.preset'))->assertRedirect(route('taxes.setup'));
        $e = ConfigEntry::where('entity', 'tax')->where('code', 'VAT')->first();
        $this->assertNotNull($e);
        $this->assertEquals(16, $e->data['rate']);
        $this->actingAs($this->user('owner'))->post(route('taxes.preset'))->assertSessionHasErrors('form');
        $this->assertSame(1, ConfigEntry::where('entity', 'tax')->where('code', 'VAT')->count());
        $this->actingAs($this->user('viewer'))->post(route('taxes.preset'))->assertForbidden();
    }
}
