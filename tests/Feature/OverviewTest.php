<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\FinanceService;
use App\Services\InvoiceService;
use App\Services\OverviewService;
use App\Services\PurchasingService;
use Tests\TestCase;

/** The business overview: sales, stock, purchasing and finance sections, each only for who may see it. */
class OverviewTest extends TestCase
{
    private function world(): array
    {
        Setting::put('require_second_approver', true);
        $a = $this->user('manager');
        $b = $this->user('manager');
        $acct = $this->user('accountant');
        [$site] = $this->site('OVR');
        $p = app(PurchasingService::class);
        $sup = $p->saveSupplier($a, null, ['name' => 'Fresh Foods', 'payment_terms_days' => 30]);
        $flour = $p->saveStockItem($a, null, ['code' => 'FLOUR', 'name' => 'Flour', 'unit' => 'kg', 'reorder_level' => 50]);
        $po = $p->saveOrder($a, null, $site->id, $sup->id, [['stock_item_id' => $flour->id, 'qty' => '20', 'unit_cost' => '10']], null, null);
        $p->transition($a, $po, 'submit');
        $p->transition($b, $po, 'approve');
        $line = $po->lines()->first();
        $p->receive($b, $po, 'k', [$line->id => '20'], null, null);
        $inv = app(InvoiceService::class)->enter($a, $po->refresh(), 'INV-1', now()->subDays(40)->toDateString(), '200.00', [['purchase_order_line_id' => $line->id, 'qty' => '20', 'unit_cost' => '10']]);
        app(InvoiceService::class)->act($b, $inv, 'approve');
        $fin = app(FinanceService::class);
        $bank = $fin->saveAccount($acct, null, ['name' => 'Main bank', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '1000', 'is_active' => '1']);

        return [$a, $acct, $site, $bank];
    }

    public function test_the_sections_carry_the_right_figures(): void
    {
        [$a, $acct, $site] = $this->world();
        $svc = app(OverviewService::class);
        $sites = \App\Models\Site::all();
        $this->assertSame('KES', $svc->currency($sites));

        $st = $svc->stock($a, $sites);
        $this->assertSame(1, $st['items']);
        $this->assertSame(1, $st['low']);                  // 20 kg on hand, reorder level 50
        $this->assertEquals(40, $st['low_list'][0]['pct']);

        $pu = $svc->purchasing($a, $sites, 'KES');
        $this->assertSame(0, $pu['open_orders']);          // the order is fully received
        $this->assertEquals(200.0, $pu['received30']);
        $this->assertSame('Fresh Foods', $pu['charts'][2]['labels'][0]);

        $fi = $svc->finance($acct, $sites, 'KES');
        $this->assertEquals(1000.0, $fi['cash_total']);
        $this->assertEquals(200.0, $fi['owed']);
        $this->assertEquals(200.0, $fi['overdue']);        // invoiced 40 days ago on 30-day terms
        $this->assertSame(['Fresh Foods'], $fi['charts'][1]['labels']);
    }

    public function test_each_section_is_hidden_from_people_without_the_permission(): void
    {
        [$a, $acct] = $this->world();
        $svc = app(OverviewService::class);
        $sites = \App\Models\Site::all();
        $viewer = $this->user('viewer');
        $this->assertNull($svc->stock($viewer, $sites));
        $this->assertNull($svc->purchasing($viewer, $sites, 'KES'));
        $this->assertNull($svc->finance($viewer, $sites, 'KES'));
        $this->assertNotNull($svc->finance($a, $sites, 'KES'));   // managers may see finance
    }

    public function test_the_page_shows_the_four_sections_and_their_charts(): void
    {
        [$a, $acct] = $this->world();
        $page = $this->actingAs($acct)->get('/')->assertOk()->assertSee('Business overview', false)->assertSee('Stock', false)->assertSee('Purchasing', false)->assertSee('Finance', false)
            ->assertSee('Owed to suppliers', false)->assertSee('Cash and bank', false)->assertSee('id="cOwed"', false)->assertSee('id="cAccounts"', false)->assertSee('id="cStockLow"', false);
        $this->assertStringContainsString('chart.js@4', $page->getContent());
        $v = $this->user('viewer');
        $this->actingAs($v)->get('/')->assertOk()->assertDontSee('Owed to suppliers', false)->assertDontSee('id="cStockLow"', false);
    }
}
