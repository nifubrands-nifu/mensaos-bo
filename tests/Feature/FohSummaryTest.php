<?php

namespace Tests\Feature;

use App\Models\Sale;
use App\Models\SaleLine;
use App\Models\SalePayment;
use App\Services\FohSummary;
use Tests\TestCase;

/** Front of house summary: covers, spend per guest, dishes, waiters, chefs and payments. */
class FohSummaryTest extends TestCase
{
    private function sale($site, int $n, int $guests, int $cents, string $waiter, string $type, array $lines, array $pays, string $at = '2026-12-10 18:30:00'): Sale
    {
        $s = Sale::create(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'waiter' => $waiter, 'order_type' => $type, 'guests' => $guests, 'closed_at' => $at, 'business_date' => substr($at, 0, 10), 'total_cents' => $cents, 'currency' => 'KES']);
        foreach ($lines as [$name, $qty, $total, $cat, $place, $chef, $secs]) {
            SaleLine::create(['sale_id' => $s->id, 'site_id' => $site->id, 'name' => $name, 'qty' => $qty, 'unit_cents' => intdiv($total, max(1, (int) $qty)), 'total_cents' => $total, 'category' => $cat, 'production_place' => $place, 'chef' => $chef, 'prep_seconds' => $secs]);
        }
        foreach ($pays as $i => [$label, $method, $amt, $ref]) {
            SalePayment::create(['site_id' => $site->id, 'pos_payment_id' => $n * 10 + $i, 'pos_order_id' => $n, 'method' => $method, 'tender_label' => $label, 'amount_cents' => $amt, 'refunded_cents' => $ref, 'paid_at' => $at]);
        }

        return $s;
    }

    private function day()
    {
        [$site] = $this->site('FOH');
        $this->sale($site, 1, 4, 400000, 'Wanjiru', 'Dine-in', [['Nyama choma', 4, 300000, 'Mains', 'GRILL', 'Chef Otieno', 600], ['Soda', 4, 100000, 'Drinks', 'BAR', null, null]], [['Cash', 'cash', 400000, 0]]);
        $this->sale($site, 2, 2, 150000, 'Wanjiru', 'Dine-in', [['Nyama choma', 1, 75000, 'Mains', 'GRILL', 'Chef Otieno', 300], ['Salad', 1, 75000, 'Mains', 'KITCHEN', 'Chef Achieng', 120]], [['M-Pesa', 'mpesa', 150000, 50000]], '2026-12-10 20:10:00');
        $this->sale($site, 3, 0, 60000, 'Brian', 'Takeaway', [['Soda', 2, 60000, 'Drinks', 'BAR', null, null]], [['Cash', 'cash', 60000, 0]], '2026-12-10 12:05:00');
        Sale::create(['site_id' => $site->id, 'pos_order_id' => 9, 'status' => 'voided', 'waiter' => 'Brian', 'guests' => 9, 'closed_at' => '2026-12-10 13:00:00', 'business_date' => '2026-12-10', 'total_cents' => 999900, 'currency' => 'KES']);

        return $site;
    }

    public function test_it_adds_up_covers_spend_dishes_waiters_chefs_and_payments(): void
    {
        $site = $this->day();
        $f = app(FohSummary::class)->run($this->user('owner'), $site->id, '2026-12-10', '2026-12-10');
        $k = $f['kpis'];
        $this->assertSame(3, $k['orders'], 'a voided sale is left out');
        $this->assertSame(6, $k['guests']);
        $this->assertSame(610000, $k['sales']);
        $this->assertSame(intdiv(550000, 6), $k['per_guest'], 'only orders with guests entered count towards spend per guest');
        $this->assertSame(67, $k['coverage']);
        $this->assertSame(203333, $k['avg_order']);

        $top = $f['top'][0];
        $this->assertSame('Soda', $top['name'], 'soda sold six, nyama choma five');
        $this->assertEquals(6.0, $top['qty']);
        $this->assertSame(160000, $top['sales']);
        $this->assertEquals(50.0, $top['share']);
        $this->assertSame('Nyama choma', $f['top'][1]['name']);
        $this->assertSame(375000, $f['top'][1]['sales']);
        $this->assertEquals(round(5 / 12 * 100, 1), $f['top'][1]['share']);
        $this->assertEquals(12.0, $k['dishes']);

        $w = collect($f['waiters'])->keyBy('name');
        $this->assertSame(['orders' => 2, 'guests' => 6, 'sales' => 550000], ['orders' => $w['Wanjiru']['orders'], 'guests' => $w['Wanjiru']['guests'], 'sales' => $w['Wanjiru']['sales']]);
        $this->assertSame(91666, $w['Wanjiru']['per_guest']);
        $this->assertNull($w['Brian']['per_guest'], 'no guests entered means no spend per guest');
        $this->assertSame(['Dine-in', 'Takeaway'], array_column($f['types'], 'name'));

        $c = collect($f['chefs'])->keyBy('name');
        $this->assertSame(2, $c['Chef Otieno']['lines']);
        $this->assertSame(450, $c['Chef Otieno']['avg_s']);
        $this->assertSame(1, $c['Chef Achieng']['lines']);
        $this->assertCount(2, $f['chefs'], 'lines without a chef are not listed');

        $p = collect($f['payments'])->keyBy('name');
        $this->assertSame(460000, $p['Cash']['net']);
        $this->assertSame(100000, $p['M-Pesa']['net'], 'refunds come off');
        $this->assertSame(50000, $p['M-Pesa']['refunded']);
        $this->assertSame(560000, $f['kpis']['net']);
        $this->assertEquals(round(460000 / 560000 * 100, 1), $p['Cash']['share']);

        $this->assertSame(['12:00', '18:00', '20:00'], array_column($f['hours'], 'hour'));
        $this->assertSame(['GRILL', 'BAR', 'KITCHEN'], array_column($f['places'], 'name'));
    }

    public function test_the_period_site_and_range_are_respected(): void
    {
        $site = $this->day();
        [$other] = $this->site('OTH');
        $this->sale($other, 50, 3, 90000, 'Zed', 'Dine-in', [['Tea', 3, 90000, 'Drinks', 'BAR', null, null]], [['Cash', 'cash', 90000, 0]]);
        $svc = app(FohSummary::class);
        $u = $this->user('owner');
        $this->assertSame(3, $svc->run($u, $site->id, '2026-12-10', '2026-12-10')['kpis']['orders']);
        $this->assertSame(1, $svc->run($u, $other->id, '2026-12-10', '2026-12-10')['kpis']['orders']);
        $this->assertSame(4, $svc->run($u, null, '2026-12-10', '2026-12-10')['kpis']['orders']);
        $this->assertTrue($svc->run($u, $site->id, '2026-12-11', '2026-12-11')['empty']);
        $r = $svc->run($u, null, '2026-12-12', '2026-12-10');
        $this->assertSame('2026-12-10', $r['from'], 'dates given the wrong way round are put right');
        $long = $svc->run($u, null, '2020-01-01', '2026-12-10');
        $this->assertSame(FohSummary::MAX_DAYS + 1, $long['kpis']['days'], 'a very long range is cut');
    }

    public function test_the_page_and_download_work_and_need_the_sales_right(): void
    {
        $site = $this->day();
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('foh.index', ['site' => $site->id, 'from' => '2026-12-10', 'to' => '2026-12-10']))->assertOk()->assertSee('Top dishes')->assertSee('Nyama choma')->assertSee('Wanjiru')->assertSee('Chef Otieno')->assertSee('M-Pesa');
        $this->actingAs($o)->get(route('foh.index', ['from' => '2026-12-01', 'to' => '2026-12-01']))->assertOk()->assertSee('No closed sales');
        $this->actingAs($o)->get(route('foh.index', ['from' => 'garbage', 'to' => '<script>']))->assertOk();
        $csv = $this->actingAs($o)->get(route('foh.csv', ['site' => $site->id, 'from' => '2026-12-10', 'to' => '2026-12-10']))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('Front of house summary,2026-12-10,2026-12-10', $csv);
        $this->assertStringContainsString('Nyama choma,5,3750', $csv);
        $this->assertStringContainsString('Chef Otieno', $csv);
        $this->assertStringContainsString('Takeaway', $csv);
    }

    public function test_a_sale_that_carries_chef_names_from_the_till_is_stored_with_them(): void
    {
        [$site] = $this->site('FOH');
        $in = app(\App\Services\Ingestor::class);
        $r = new \ReflectionMethod($in, 'lines');
        $sale = Sale::create(['site_id' => $site->id, 'pos_order_id' => 77, 'status' => 'closed', 'total_cents' => 1000, 'closed_at' => now(), 'business_date' => now()->toDateString(), 'currency' => 'KES']);
        $r->invoke($in, $sale, [['name' => 'Ugali', 'qty' => 1, 'total_cents' => 1000, 'chef' => 'Chef Otieno', 'prep_seconds' => 240], ['name' => 'Tea', 'qty' => 1, 'total_cents' => 0, 'chef' => str_repeat('x', 300), 'prep_seconds' => 'soon']]);
        $l = SaleLine::where('sale_id', $sale->id)->orderBy('id')->get();
        $this->assertSame(['Chef Otieno', 240], [$l[0]->chef, $l[0]->prep_seconds]);
        $this->assertSame(100, mb_strlen($l[1]->chef));
        $this->assertNull($l[1]->prep_seconds, 'a time that is not a number is ignored');
    }
}
