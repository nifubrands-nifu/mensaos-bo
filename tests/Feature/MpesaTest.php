<?php

namespace Tests\Feature;

use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Services\MpesaService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** M-Pesa money coming in: Safaricom's callbacks, the till's lookups and claims, and the manager page. */
class MpesaTest extends TestCase
{
    private function setup_(): array
    {
        $owner = $this->user('owner');
        app(MpesaService::class)->save($owner, ['shortcode' => '174379', 'environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'enabled' => true]);
        $tok = app(MpesaService::class)->token();
        [$site, $siteToken] = $this->site('AAA');

        return [$owner, $tok, $site, $siteToken];
    }

    private function c2b(string $tok, array $over = [])
    {
        return $this->postJson("/api/hooks/pay/$tok/c2b-confirm", $over + ['TransID' => 'QK12ABC345', 'TransAmount' => '600.00', 'BusinessShortCode' => '174379', 'BillRefNumber' => 'p 1042', 'MSISDN' => '254712345678', 'FirstName' => 'Amina', 'TransTime' => '20271202121500']);
    }

    public function test_a_c2b_confirmation_is_recorded_once_with_the_phone_masked(): void
    {
        [, $tok] = $this->setup_();
        $this->c2b($tok)->assertOk()->assertJsonPath('ResultCode', 0);
        $this->c2b($tok)->assertOk();
        $t = MpesaTransaction::first();
        $this->assertSame(1, MpesaTransaction::count());
        $this->assertSame(60000, (int) $t->amount_cents);
        $this->assertSame('P1042', $t->bill_ref, 'the account number is normalised');
        $this->assertSame('2547•••678', $t->phone_masked);
        $this->assertSame('received', $t->status);
        $this->assertStringNotContainsString('254712345678', json_encode($t->toArray()));
    }

    public function test_a_wrong_secret_does_nothing_but_still_answers(): void
    {
        $this->setup_();
        $this->c2b('wrong')->assertOk();
        $this->assertSame(0, MpesaTransaction::count());
        $this->postJson('/api/hooks/pay/wrong/c2b-validate')->assertOk()->assertJsonPath('ResultCode', 'C2B00012');
    }

    public function test_validation_accepts_when_switched_on_and_rejects_when_off(): void
    {
        [$owner, $tok] = $this->setup_();
        $this->postJson("/api/hooks/pay/$tok/c2b-validate", ['BillRefNumber' => 'anything'])->assertJsonPath('ResultCode', 0);
        app(MpesaService::class)->save($owner, ['shortcode' => '174379', 'environment' => 'sandbox', 'enabled' => false]);
        $this->postJson("/api/hooks/pay/$tok/c2b-validate")->assertJsonPath('ResultCode', 'C2B00012');
    }

    public function test_stk_success_and_failure_callbacks(): void
    {
        [, $tok] = $this->setup_();
        $ok = ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_1', 'ResultCode' => 0, 'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 150], ['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP1'], ['Name' => 'PhoneNumber', 'Value' => 254712345678], ['Name' => 'TransactionDate', 'Value' => 20271202121500]]]]]];
        $this->postJson("/api/hooks/pay/$tok/stk", $ok)->assertOk();
        $this->postJson("/api/hooks/pay/$tok/stk", $ok)->assertOk();
        $this->postJson("/api/hooks/pay/$tok/stk", ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_2', 'ResultCode' => 1032, 'ResultDesc' => 'Request cancelled by user']]])->assertOk();
        $this->assertSame(2, MpesaTransaction::count());
        $a = MpesaTransaction::where('checkout_request_id', 'ws_CO_1')->first();
        $this->assertSame(['stk', 'RCP1', 15000, 'received'], [$a->kind, $a->trans_id, (int) $a->amount_cents, $a->status]);
        $this->assertSame('failed', MpesaTransaction::where('checkout_request_id', 'ws_CO_2')->value('status'));
    }

    public function test_the_till_finds_money_by_account_or_code_and_claims_it_once(): void
    {
        [, $tok, , $siteToken] = $this->setup_();
        $this->c2b($tok);
        $h = ['Authorization' => "Bearer $siteToken"];
        $this->getJson('/api/v1/mpesa/lookup?ref=P-1042', $h)->assertOk()->assertJsonPath('transactions.0.trans_id', 'QK12ABC345')->assertJsonPath('transactions.0.amount_cents', 60000);
        $this->getJson('/api/v1/mpesa/lookup?ref=P9999', $h)->assertOk()->assertJsonCount(0, 'transactions');
        $this->getJson('/api/v1/mpesa/lookup?code=qk12abc345', $h)->assertOk()->assertJsonPath('transaction.status', 'received');
        $this->postJson('/api/v1/mpesa/claim', ['trans_id' => 'QK12ABC345', 'order_ref' => '77'], $h)->assertOk()->assertJsonPath('transaction.status', 'claimed');
        $this->postJson('/api/v1/mpesa/claim', ['trans_id' => 'QK12ABC345', 'order_ref' => '77'], $h)->assertOk();   // the same bill asking again
        $this->postJson('/api/v1/mpesa/claim', ['trans_id' => 'QK12ABC345', 'order_ref' => '78'], $h)->assertStatus(409)->assertJsonPath('code', 'ALREADY_CLAIMED');
        $this->getJson('/api/v1/mpesa/lookup?ref=P1042', $h)->assertJsonCount(0, 'transactions');
        $this->postJson('/api/v1/mpesa/claim', ['trans_id' => 'NOSUCH', 'order_ref' => '1'], $h)->assertStatus(404);
    }

    public function test_the_till_needs_its_site_token(): void
    {
        $this->setup_();
        $this->getJson('/api/v1/mpesa/relay')->assertStatus(401);
        $this->getJson('/api/v1/mpesa/relay', ['Authorization' => 'Bearer nope'])->assertStatus(401);
    }

    public function test_relay_tells_the_till_where_stk_results_go_without_secrets_in_the_settings(): void
    {
        [, $tok, , $siteToken] = $this->setup_();
        $r = $this->getJson('/api/v1/mpesa/relay', ['Authorization' => "Bearer $siteToken"])->assertOk();
        $this->assertStringEndsWith("/api/hooks/pay/$tok/stk", $r->json('stk_url'));
        $this->assertSame('174379', $r->json('shortcode'));
        $this->assertArrayNotHasKey('consumer_key', app(MpesaService::class)->settings(), 'keys are never shown back');
        $this->assertNotSame('ck', Setting::get('mpesa')['consumer_key'], 'stored encrypted');
    }

    public function test_the_stk_result_can_be_looked_up_by_checkout_id(): void
    {
        [, $tok, , $siteToken] = $this->setup_();
        $this->postJson("/api/hooks/pay/$tok/stk", ['Body' => ['stkCallback' => ['CheckoutRequestID' => 'ws_CO_9', 'ResultCode' => 0, 'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => 90], ['Name' => 'MpesaReceiptNumber', 'Value' => 'RCP9']]]]]]);
        $this->getJson('/api/v1/mpesa/lookup?checkout=ws_CO_9', ['Authorization' => "Bearer $siteToken"])->assertOk()->assertJsonPath('transaction.trans_id', 'RCP9')->assertJsonPath('transaction.amount_cents', 9000);
        $this->getJson('/api/v1/mpesa/lookup?checkout=none', ['Authorization' => "Bearer $siteToken"])->assertOk()->assertJsonPath('transaction', null);
    }

    public function test_registering_the_addresses_with_safaricom(): void
    {
        [$owner, $tok] = $this->setup_();
        Http::fake(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*c2b/v2/registerurl' => Http::response(['ResponseCode' => '0', 'ResponseDescription' => 'Success'])]);
        $this->actingAs($owner)->post('/mpesa/register')->assertRedirect();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'registerurl') && str_contains($r['ConfirmationURL'], "/api/hooks/pay/$tok/c2b-confirm") && $r['ShortCode'] === '174379');
        $this->assertNotNull(app(MpesaService::class)->settings()['registered_at']);
    }

    public function test_the_page_lists_filters_exports_and_is_for_finance(): void
    {
        [$owner, $tok] = $this->setup_();
        $this->c2b($tok);
        $this->c2b($tok, ['TransID' => 'ZZ99', 'BillRefNumber' => 'T7', 'TransAmount' => '100.00']);
        $this->actingAs($owner)->get('/mpesa')->assertOk()->assertSee('QK12ABC345')->assertSee('700.00');
        $this->get('/mpesa?q=zz99')->assertOk()->assertSee('ZZ99')->assertDontSee('QK12ABC345');
        $csv = $this->get('/mpesa/export')->assertOk()->getContent();
        $this->assertStringContainsString('QK12ABC345', $csv);
        $this->actingAs($this->user('viewer'))->get('/mpesa')->assertForbidden();
        $this->actingAs($this->user('accountant'))->post('/mpesa/settings', ['environment' => 'live'])->assertRedirect();
    }

    public function test_only_finance_managers_change_settings(): void
    {
        $this->actingAs($this->user('manager'))->post('/mpesa/rotate')->assertRedirect();
        $this->actingAs($this->user('viewer'))->post('/mpesa/settings', ['environment' => 'live'])->assertForbidden();
    }

    private function qrOn(): array
    {
        [$owner, $tok, $site, $siteToken] = $this->setup_();
        app(MpesaService::class)->save($owner, ['shortcode' => '174379', 'environment' => 'sandbox', 'enabled' => true, 'qr_enabled' => true, 'merchant_name' => 'MensaOS Cafe', 'qr_type' => 'BG']);

        return [$owner, $tok, $site, $siteToken];
    }

    public function test_the_till_can_ask_for_a_dynamic_qr_for_one_payment(): void
    {
        [, , , $siteToken] = $this->qrOn();
        Http::fake(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*qrcode/v1/generate' => Http::response(['ResponseCode' => '00', 'QRCode' => 'iVBORw0KGgo='])]);
        $r = $this->withToken($siteToken)->postJson('/api/v1/mpesa/qr', ['amount_cents' => 125000, 'ref' => 'p 77'])->assertOk()->assertJsonPath('image', 'iVBORw0KGgo=')->assertJsonPath('ref', 'P77');
        Http::assertSent(fn ($q) => str_contains($q->url(), 'qrcode/v1/generate') && $q['MerchantName'] === 'MensaOS Cafe' && $q['Amount'] === '1250' && $q['TrxCode'] === 'BG' && $q['CPI'] === '174379' && $q['RefNo'] === 'P77');
        $this->assertTrue(app(MpesaService::class)->relay()['qr_enabled']);
    }

    public function test_the_qr_needs_to_be_switched_on_and_the_site_token(): void
    {
        [, , , $siteToken] = $this->setup_();
        $this->withToken($siteToken)->postJson('/api/v1/mpesa/qr', ['amount_cents' => 5000, 'ref' => 'P1'])->assertStatus(409);
        $this->flushHeaders()->postJson('/api/v1/mpesa/qr', ['amount_cents' => 5000, 'ref' => 'P1'])->assertStatus(401);
        $this->assertFalse(app(MpesaService::class)->relay()['qr_enabled']);
    }

    public function test_a_safaricom_refusal_is_passed_on_clearly(): void
    {
        [, , , $siteToken] = $this->qrOn();
        Http::fake(['*oauth/v1/generate*' => Http::response(['access_token' => 't']), '*qrcode/v1/generate' => Http::response(['errorMessage' => 'Invalid CPI'], 400)]);
        $this->withToken($siteToken)->postJson('/api/v1/mpesa/qr', ['amount_cents' => 5000, 'ref' => 'P1'])->assertStatus(502)->assertSee('Invalid CPI');
    }

    public function test_money_paid_through_a_till_qr_is_found_by_amount_and_time_when_no_reference_came_back(): void
    {
        [, $tok, , $siteToken] = $this->qrOn();
        $when = now()->setTimezone('Africa/Nairobi')->format('YmdHis');
        $this->c2b($tok, ['TransID' => 'QR1', 'BillRefNumber' => '', 'TransAmount' => '1250.00', 'TransTime' => $when])->assertOk();
        $this->c2b($tok, ['TransID' => 'QR2', 'BillRefNumber' => 'T7', 'TransAmount' => '1250.00', 'TransTime' => $when])->assertOk();
        $this->c2b($tok, ['TransID' => 'QR3', 'BillRefNumber' => '', 'TransAmount' => '99.00', 'TransTime' => $when])->assertOk();
        $q = http_build_query(['amount_cents' => 125000, 'since' => now()->subMinutes(2)->toIso8601String(), 'ref' => 'P77']);
        $r = $this->withToken($siteToken)->getJson('/api/v1/mpesa/lookup?'.$q)->assertOk();
        $this->assertSame(['QR1'], collect($r->json('transactions'))->pluck('trans_id')->all(), 'only unreferenced money of that exact amount, not another bill\'s');
    }
}
