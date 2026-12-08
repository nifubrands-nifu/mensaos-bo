<?php

namespace Tests\Feature;

use App\Models\EtimsEvent;
use App\Models\FinancialAccount;
use App\Models\GlAccount;
use App\Models\SalesRecord;
use App\Models\Setting;
use App\Services\EtimsSales;
use App\Services\SalesRecordService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sales Record: post, receive, receipts; eTIMS events for sales, payments and refunds; deposits wait for full payment. */
class EtimsSalesTest extends TestCase
{
    private function world(bool $etims = true, string $code = '000'): array
    {
        $o = $this->user('owner');
        [$site] = $this->site('AAA');
        $fa = FinancialAccount::create(['name' => 'Cash AAA', 'kind' => 'cash', 'currency' => 'KES', 'site_id' => $site->id, 'is_active' => true]);
        if ($etims) {
            Setting::put('etims_enabled', 1);
            Setting::put('etims_url', 'https://etims.test');
            Setting::put('etims_tin', 'P051234567X');
            Setting::put('etims_item_class', '5059690800');
        }
        Http::fake(['etims.test/*' => Http::response($code === '000' ? ['resultCd' => '000', 'resultMsg' => 'ok', 'data' => ['rcptNo' => 77, 'sdcId' => 'SDC1']] : ['resultCd' => $code, 'resultMsg' => 'Bad PIN'], 200)]);

        return [$o, $site, $fa, app(SalesRecordService::class)];
    }

    private function record(SalesRecordService $svc, $o, $site, string $mode = 'cash', string $unit = '1000'): SalesRecord
    {
        return $svc->create($o, ['site_id' => $site->id, 'customer_name' => 'Walk-in Ltd', 'mode' => $mode, 'record_date' => now()->toDateString(), 'lines' => [['description' => 'Scrap metal', 'qty' => '1', 'unit' => $unit, 'tax_pct' => '16']]]);
    }

    public function test_a_sale_is_posted_and_money_received_with_numbered_receipts(): void
    {
        [$o, $site, $fa, $svc] = $this->world(false);
        $r = $this->record($svc, $o, $site);
        $this->assertSame('draft', $r->status);
        $this->assertSame(116000, (int) $r->total_cents);
        $this->assertStringStartsWith('SR-', $r->number);
        $r = $svc->post($o, $r);
        $this->assertSame('posted', $r->status);
        $c1 = $svc->receive($o, $r, '500', 'cash', $fa->id, null);
        $this->assertStringStartsWith('RCP-', $c1->number);
        $this->assertSame('deposit', $c1->kind);
        $c2 = $svc->receive($o, $r->refresh(), '660', 'mpesa', $fa->id, 'QWE123');
        $this->assertSame('payment', $c2->kind);
        $this->assertSame(0, $r->refresh()->balance());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $svc->receive($o, $r, '1', 'cash', $fa->id, null);
    }

    public function test_a_cash_sale_is_reported_once_when_fully_paid_and_a_deposit_is_not(): void
    {
        [$o, $site, $fa, $svc] = $this->world();
        $r = $svc->post($o, $this->record($svc, $o, $site));
        $svc->receive($o, $r, '500', 'cash', $fa->id, null);                       // a deposit
        $this->assertSame(0, EtimsEvent::where('kind', 'sale')->count(), 'a deposit is not reported');
        Http::assertNothingSent();
        $svc->receive($o, $r->refresh(), '660', 'cash', $fa->id, null);            // fully paid
        $sale = EtimsEvent::where('kind', 'sale')->where('doc_type', 'sales_record')->firstOrFail();
        $this->assertSame('accepted', $sale->status);
        $this->assertSame('77', (string) $sale->cu_invoice_no);
        $this->assertSame(1, EtimsEvent::where('kind', 'sale')->count());
        Http::assertSentCount(1);
        $sent = Http::recorded()[0][0]->data();
        $this->assertEquals(1160.00, $sent['totAmt']);
        $this->assertEquals(160.00, $sent['totTaxAmt']);
        $this->assertSame('S', $sent['rcptTyCd']);
        $this->assertSame(1, EtimsEvent::where('kind', 'payment')->count(), 'only the final payment is logged against the reported sale');
    }

    public function test_a_credit_sale_is_reported_when_posted_and_payments_are_logged_not_resent(): void
    {
        [$o, $site, $fa, $svc] = $this->world();
        $r = $svc->post($o, $this->record($svc, $o, $site, 'credit'));
        $this->assertSame('accepted', EtimsEvent::where('kind', 'sale')->firstOrFail()->status);
        $svc->receive($o, $r, '300', 'bank', $fa->id, 'TRF-1');
        $this->assertSame(1, EtimsEvent::where('kind', 'payment')->count());
        $this->assertSame('recorded', EtimsEvent::where('kind', 'payment')->firstOrFail()->status);
        Http::assertSentCount(1);
    }

    public function test_voiding_a_reported_sale_sends_a_refund_and_an_unsent_one_is_cancelled(): void
    {
        [$o, $site, $fa, $svc] = $this->world();
        $r = $svc->post($o, $this->record($svc, $o, $site, 'credit'));
        $svc->void($o, $r->refresh(), 'Entered twice');
        $refund = EtimsEvent::where('kind', 'credit_note')->firstOrFail();
        $this->assertSame('accepted', $refund->status);
        $this->assertSame('R', $refund->request['rcptTyCd']);
        $this->assertGreaterThan(0, $refund->request['orgInvcNo']);

        $d = $svc->post($o, $this->record($svc, $o, $site));                          // cash and unpaid: never reported
        $svc->void($o, $d->refresh(), 'Cancelled');
        $this->assertSame(0, EtimsEvent::where('doc_id', $d->id)->count());
    }

    public function test_a_refused_report_is_kept_and_can_be_sent_again(): void
    {
        [$o, $site, $fa, $svc] = $this->world(true, '900');
        $r = $svc->post($o, $this->record($svc, $o, $site, 'credit'));
        $ev = EtimsEvent::where('kind', 'sale')->firstOrFail();
        $this->assertSame('rejected', $ev->status);
        $this->assertSame('Bad PIN', $ev->error);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['etims.test/*' => Http::response(['resultCd' => '000', 'data' => ['rcptNo' => 5]], 200)]);
        $n = app(EtimsSales::class)->sendPending();
        $this->assertSame(1, $n['sent']);
        $this->assertSame('accepted', $ev->refresh()->status);
    }

    public function test_the_screens_render(): void
    {
        [$o, $site, $fa, $svc] = $this->world(false);
        $r = $svc->post($o, $this->record($svc, $o, $site));
        $c = $svc->receive($o, $r, '100', 'cash', $fa->id, null);
        $this->actingAs($o)->get(route('sales.index'))->assertOk()->assertSee($r->number);
        $this->actingAs($o)->get(route('sales.create'))->assertOk();
        $this->actingAs($o)->get(route('sales.show', $r))->assertOk()->assertSee('Receive a payment')->assertSee($c->number);
        $this->actingAs($o)->get(route('sales.print', $r))->assertRedirect();
        $this->actingAs($o)->get(route('documents.print', ['type' => 'sales_receipt', 'id' => $c->id]))->assertOk()->assertSee($c->number);
        $this->actingAs($o)->get(route('finclose.tax'))->assertOk()->assertSee('Sales and refunds sent to eTIMS');
    }
}
