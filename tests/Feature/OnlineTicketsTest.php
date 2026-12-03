<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\Event;
use App\Models\FinancialAccount;
use App\Models\MpesaTransaction;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\FinanceService;
use App\Services\MpesaService;
use App\Services\PesapalService;
use App\Services\TicketingService;
use App\Services\TicketPaymentService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Buying tickets on the public page: holds, M-Pesa STK push, Pesapal card payments, callbacks and the money. */
class OnlineTicketsTest extends TestCase
{
    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (\Illuminate\Validation\ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    /** @return array{0: \App\Models\User, 1: Event, 2: FinancialAccount, 3: TicketType, 4: \App\Models\Site} */
    private function world(int $capacity = 5, string $price = '500'): array
    {
        $m = $this->user('manager');
        $owner = $this->user('owner');
        [$site] = $this->site('AAA');
        $b = app(BookingService::class);
        $v = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Garden', 'kind' => 'outdoor', 'seated_capacity' => 300, 'standing_capacity' => 500]);
        $c = app(CustomerService::class)->save($m, null, ['type' => 'person', 'display_name' => 'Host']);
        $ev = app(EventService::class);
        $e = $ev->create($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'customer' => $c->number, 'name' => 'Jazz Night', 'kind' => 'other', 'date' => now()->addDays(3)->format('Y-m-d'), 'start_time' => '19:00', 'end_time' => '23:00', 'guests_expected' => 200]);
        $ev->addLine($m, $e, ['kind' => 'service', 'description' => 'Hire', 'unit_price' => '1000']);
        $ev->issueQuote($m, $e);
        $acct = app(FinanceService::class)->saveAccount($this->user('accountant'), null, ['site_id' => $site->id, 'name' => 'Online money', 'kind' => 'bank', 'currency' => 'KES', 'opening' => '0', 'is_active' => '1']);
        $t = app(TicketingService::class);
        $t->enable($m, $e->refresh(), true);
        $type = $t->saveType($m, $e->refresh(), null, ['name' => 'General', 'price' => $price, 'capacity' => (string) $capacity, 'per_order_max' => '4']);
        $t->setOnline($m, $e->refresh(), true, $acct->id);
        app(MpesaService::class)->save($owner, ['shortcode' => '174379', 'environment' => 'sandbox', 'consumer_key' => 'ck', 'consumer_secret' => 'cs', 'passkey' => 'pk', 'enabled' => true]);
        app(PesapalService::class)->save($owner, ['environment' => 'sandbox', 'consumer_key' => 'pk', 'consumer_secret' => 'ps', 'enabled' => true]);

        return [$owner, $e->refresh(), $acct, $type, $site];
    }

    private function fakeSafaricom(string $crid = 'ws_CO_1'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);   // a second fake() keeps the first stubs
        Http::fake([
            '*/oauth/v1/generate*' => Http::response(['access_token' => 'tok']),
            '*/mpesa/stkpush/v1/processrequest' => Http::response(['ResponseCode' => '0', 'CheckoutRequestID' => $crid, 'CustomerMessage' => 'Sent']),
        ]);
    }

    private function fakePesapal(string $state = 'Completed', int $statusCode = 1, float $amount = 1000.0, string $ref = 'TKO-000001'): void
    {
        $this->freshHttp();
        Http::fake([
            '*/api/Auth/RequestToken' => Http::response(['token' => 'bearer', 'status' => '200']),
            '*/api/URLSetup/RegisterIPN' => Http::response(['ipn_id' => 'ipn-1', 'status' => '200']),
            '*/api/Transactions/SubmitOrderRequest' => Http::response(['order_tracking_id' => 'trk-1', 'merchant_reference' => $ref, 'redirect_url' => 'https://pay.example/redirect/trk-1', 'status' => '200']),
            '*/api/Transactions/GetTransactionStatus*' => Http::response(['status_code' => $statusCode, 'payment_status_description' => $state, 'amount' => $amount, 'currency' => 'KES', 'confirmation_code' => 'CARD123', 'merchant_reference' => $ref, 'payment_method' => 'Visa']),
        ]);
    }

    private function registerCard($owner): void
    {
        $this->fakePesapal();
        $this->assertTrue(app(PesapalService::class)->registerIpn($owner)['ok']);
    }

    private function in(TicketType $t, array $over = []): array
    {
        return $over + ['qty' => [$t->id => 2], 'buyer_name' => 'Amina Otieno', 'email' => 'amina@example.com', 'phone' => '0712345678', 'method' => 'mpesa', 'key' => 'k'.random_int(1, 999999)];
    }

    private function place(Event $e, TicketType $t, array $over = []): array
    {
        return app(TicketPaymentService::class)->place(\App\Models\Site::find($e->site_id), $e, $this->in($t, $over), fn ($o) => 'https://x.test/'.$o->public_token);
    }

    private function stkCallback(string $tok, string $crid, int $amount, string $receipt = 'QK1ABC2DEF', int $code = 0)
    {
        return $this->postJson("/api/hooks/pay/$tok/stk", ['Body' => ['stkCallback' => ['CheckoutRequestID' => $crid, 'ResultCode' => $code, 'ResultDesc' => $code === 0 ? 'ok' : 'Request cancelled by user',
            'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt], ['Name' => 'PhoneNumber', 'Value' => 254712345678], ['Name' => 'TransactionDate', 'Value' => 20271207120000]]]]]]);
    }

    public function test_an_mpesa_order_holds_tickets_asks_the_phone_and_is_paid_by_the_callback_once(): void
    {
        Mail::fake();
        [, $e, $acct, $type] = $this->world();
        $this->fakeSafaricom();
        $out = $this->place($e, $type);
        $o = $out['order'];
        $this->assertSame('wait', $out['next']);
        $this->assertSame('pending', $o->status);
        $this->assertSame('ws_CO_1', $o->provider_ref);
        $this->assertSame(2, Ticket::where('ticket_order_id', $o->id)->where('status', 'hold')->count());
        $this->assertSame(0, AccountEntry::where('financial_account_id', $acct->id)->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'stkpush') && $r['PhoneNumber'] === '254712345678' && $r['Amount'] === 1000);

        $tok = app(MpesaService::class)->token();
        $this->stkCallback($tok, 'ws_CO_1', 1000)->assertOk();
        $this->stkCallback($tok, 'ws_CO_1', 1000)->assertOk();   // Safaricom repeats itself
        $o->refresh();
        $this->assertSame('paid', $o->status);
        $this->assertSame('QK1ABC2DEF', $o->reference);
        $this->assertSame(2, Ticket::where('ticket_order_id', $o->id)->where('status', 'valid')->count());
        $this->assertSame(1, AccountEntry::where('financial_account_id', $acct->id)->count());
        $this->assertSame(100000, FinancialAccount::find($acct->id)->balanceCents());
        $this->assertSame('claimed', MpesaTransaction::first()->status);
        Mail::assertSentCount(1);
    }

    public function test_held_tickets_count_against_capacity_until_the_hold_runs_out(): void
    {
        [, $e, , $type] = $this->world(3);
        $this->fakeSafaricom();
        $this->place($e, $type);                                                       // holds 2 of 3
        $this->assertSame('SOLD_OUT', $this->code(fn () => $this->place($e, $type)));   // 2 more do not fit
        $this->assertSame('SOLD_OUT', $this->code(fn () => app(TicketingService::class)->sell($this->user('manager'), $e, ['qty' => [$type->id => 2], 'method' => 'cash', 'financial_account_id' => FinancialAccount::first()->id])));

        Carbon::setTestNow(now()->addMinutes(11));
        $out = $this->place($e, $type);                                                // the first hold lapsed
        $this->assertSame('pending', $out['order']->status);
        $this->assertSame('expired', TicketOrder::orderBy('id')->first()->status);
        Carbon::setTestNow();
    }

    public function test_a_cancelled_stk_push_gives_the_tickets_back_and_a_short_payment_does_not_settle(): void
    {
        [, $e, $acct, $type] = $this->world();
        $this->fakeSafaricom('crid-1');
        $a = $this->place($e, $type)['order'];
        $tok = app(MpesaService::class)->token();
        $this->stkCallback($tok, 'crid-1', 0, '', 1032);
        $this->assertSame('failed', $a->refresh()->status);
        $this->assertSame(0, Ticket::where('ticket_order_id', $a->id)->where('status', '!=', 'void')->count());

        $this->fakeSafaricom('crid-2');
        $b = $this->place($e, $type)['order'];
        $this->stkCallback($tok, 'crid-2', 400, 'QK9SHORT0');   // paid 400 of 1000
        $this->assertSame('pending', $b->refresh()->status);
        $this->assertSame(0, AccountEntry::where('financial_account_id', $acct->id)->count());
        $this->assertStringContainsString('check with the buyer', (string) $b->failure);
    }

    public function test_a_payment_after_the_hold_ran_out_revives_the_tickets_or_is_flagged_for_a_refund(): void
    {
        Mail::fake();
        [, $e, $acct, $type] = $this->world(2);
        $this->fakeSafaricom('late-1');
        $a = $this->place($e, $type)['order'];
        Carbon::setTestNow(now()->addMinutes(11));
        app(TicketingService::class)->releaseExpired();
        $this->assertSame('expired', $a->refresh()->status);
        $this->stkCallback(app(MpesaService::class)->token(), 'late-1', 1000);          // paid late, room left
        $this->assertSame('paid', $a->refresh()->status);
        $this->assertSame(2, Ticket::where('ticket_order_id', $a->id)->where('status', 'valid')->count());

        $this->fakeSafaricom('late-2');
        $c = TicketOrder::create(['number' => 'TKO-X', 'event_id' => $e->id, 'site_id' => $e->site_id, 'buyer_name' => 'B', 'total_cents' => 100000, 'method' => 'mpesa', 'status' => 'expired', 'channel' => 'online', 'public_token' => str_repeat('a', 40), 'provider' => 'mpesa', 'provider_ref' => 'late-2']);
        Ticket::create(['code' => 'ZZZZZZZZZ1', 'ticket_order_id' => $c->id, 'event_id' => $e->id, 'ticket_type_id' => $type->id, 'price_cents' => 50000, 'status' => 'void']);
        Ticket::create(['code' => 'ZZZZZZZZZ2', 'ticket_order_id' => $c->id, 'event_id' => $e->id, 'ticket_type_id' => $type->id, 'price_cents' => 50000, 'status' => 'void']);
        $this->stkCallback(app(MpesaService::class)->token(), 'late-2', 1000, 'QK2LATE');   // the event is full now
        $this->assertSame('late_paid', $c->refresh()->status);
        $this->assertSame(0, Ticket::where('ticket_order_id', $c->id)->where('status', '!=', 'void')->count());
        $this->assertSame(200000, FinancialAccount::find($acct->id)->balanceCents(), 'the money is in the books either way');
        $manager = $this->user('manager');
        app(TicketingService::class)->refund($this->user('owner'), $c->refresh(), 'Sold out before payment');
        $this->assertSame('refunded', $c->refresh()->status);
        Carbon::setTestNow();
    }

    public function test_card_orders_go_to_pesapal_and_are_paid_only_when_pesapal_confirms_it(): void
    {
        Mail::fake();
        [$owner, $e, $acct, $type] = $this->world();
        $this->registerCard($owner);
        $this->assertTrue(app(PesapalService::class)->ready());
        $this->fakePesapal('Pending', 0, 0.0, 'TKO-000001');
        $out = $this->place($e, $type, ['method' => 'card']);
        $o = $out['order'];
        $this->assertSame('redirect', $out['next']);
        $this->assertSame('https://pay.example/redirect/trk-1', $out['url']);
        $this->assertSame('trk-1', $o->provider_ref);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'SubmitOrderRequest') && $r['amount'] == 1000.0 && $r['currency'] === 'KES' && $r['notification_id'] === 'ipn-1' && $r['billing_address']['first_name'] === 'Amina');

        $tok = app(PesapalService::class)->token();
        $this->getJson("/api/hooks/pay/$tok/card?OrderTrackingId=trk-1&OrderMerchantReference=TKO-000001&OrderNotificationType=IPNCHANGE")->assertOk()->assertJsonPath('status', 200);
        $this->assertSame('pending', $o->refresh()->status, 'a notification alone settles nothing: Pesapal still says unpaid');

        $this->fakePesapal('Completed', 1, 1000.0, 'TKO-000001');
        $this->getJson("/api/hooks/pay/$tok/card?OrderTrackingId=trk-1&OrderMerchantReference=TKO-000001")->assertOk();
        $this->getJson("/api/hooks/pay/$tok/card?OrderTrackingId=trk-1&OrderMerchantReference=TKO-000001")->assertOk();
        $o->refresh();
        $this->assertSame('paid', $o->status);
        $this->assertSame('CARD123', $o->reference);
        $this->assertSame(1, AccountEntry::where('financial_account_id', $acct->id)->count());
        Mail::assertSentCount(1);
    }

    public function test_a_forged_card_notification_or_a_wrong_secret_marks_nothing_paid(): void
    {
        [$owner, $e, , $type] = $this->world();
        $this->registerCard($owner);
        $this->fakePesapal('Pending', 0, 0.0, 'TKO-000001');
        $o = $this->place($e, $type, ['method' => 'card'])['order'];
        $this->fakePesapal('Completed', 1, 1000.0, 'TKO-000001');
        $this->getJson('/api/hooks/pay/not-the-secret/card?OrderTrackingId=trk-1')->assertOk();
        $this->assertSame('pending', $o->refresh()->status);
        $this->fakePesapal('Completed', 1, 1000.0, 'TKO-999999');   // Pesapal says another order's reference
        $this->getJson('/api/hooks/pay/'.app(PesapalService::class)->token().'/card?OrderTrackingId=trk-1')->assertOk();
        $this->assertSame('pending', $o->refresh()->status);
        $this->fakePesapal('Completed', 1, 100.0, 'TKO-000001');    // paid too little
        $this->getJson('/api/hooks/pay/'.app(PesapalService::class)->token().'/card?OrderTrackingId=trk-1')->assertOk();
        $this->assertSame('pending', $o->refresh()->status);
    }

    public function test_the_public_pages_work_and_the_order_page_polls_for_the_result(): void
    {
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $this->get("/tickets/AAA/{$e->id}")->assertOk()->assertSee('Jazz Night')->assertSee('General');
        $res = $this->post("/tickets/AAA/{$e->id}", $this->in($type));
        $o = TicketOrder::first();
        $res->assertRedirect(route('tk.order', ['AAA', $o->public_token]));
        $this->get(route('tk.order', ['AAA', $o->public_token]))->assertOk()->assertSee('Waiting for your payment');
        $this->getJson(route('tk.state', ['AAA', $o->public_token]))->assertOk()->assertJsonPath('status', 'pending');
        $this->stkCallback(app(MpesaService::class)->token(), 'ws_CO_1', 1000);
        $this->get(route('tk.order', ['AAA', $o->public_token]))->assertOk()->assertSee($o->number)->assertSee(Ticket::first()->code);
        $this->get('/tickets/AAA/order/'.str_repeat('0', 40))->assertNotFound();
        $this->get('/tickets/ZZZ/'.$e->id)->assertNotFound();
    }

    public function test_the_honeypot_and_a_repeated_key_do_not_make_extra_orders_and_bad_input_is_refused(): void
    {
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $this->post("/tickets/AAA/{$e->id}", $this->in($type, ['website' => 'http://spam.example']));
        $this->assertSame(0, TicketOrder::count());
        $in = $this->in($type, ['key' => 'same-key']);
        $this->post("/tickets/AAA/{$e->id}", $in);
        $this->post("/tickets/AAA/{$e->id}", $in);
        $this->assertSame(1, TicketOrder::count());
        $this->assertSame('INVALID', $this->code(fn () => $this->place($e, $type, ['email' => 'nope'])));
        $this->assertSame('INVALID', $this->code(fn () => $this->place($e, $type, ['phone' => '123'])));          // not a Safaricom number
        $this->assertSame('INVALID', $this->code(fn () => $this->place($e, $type, ['qty' => [$type->id => 9]])));   // above the per-order limit
        $this->assertSame('INVALID', $this->code(fn () => $this->place($e, $type, ['method' => 'cash'])));
    }

    public function test_free_tickets_need_no_payment_and_the_page_is_closed_when_online_sales_are_off(): void
    {
        Mail::fake();
        [, $e, , , ] = $this->world();
        $m = $this->user('manager');
        $free = app(TicketingService::class)->saveType($m, $e, null, ['name' => 'Guest list', 'price' => '', 'capacity' => '10']);
        $out = $this->place($e, $free, ['qty' => [$free->id => 2]]);
        $this->assertSame('paid', $out['next']);
        $this->assertSame('paid', $out['order']->refresh()->status);
        $this->assertSame(2, Ticket::where('ticket_order_id', $out['order']->id)->where('status', 'valid')->count());
        app(TicketingService::class)->setOnline($m, $e->refresh(), false, null);
        $this->get("/tickets/AAA/{$e->id}")->assertNotFound();
        $this->assertSame('BAD_STATE', $this->code(fn () => $this->place($e->refresh(), $free, ['qty' => [$free->id => 1]])));
    }

    public function test_unpaid_tickets_do_not_open_the_gate_or_count_as_sold(): void
    {
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $o = $this->place($e, $type)['order'];
        $svc = app(TicketingService::class);
        $code = Ticket::where('ticket_order_id', $o->id)->value('code');
        $res = $svc->checkIn($this->user('manager'), $e, $code, true);
        $this->assertSame('void', $res['result']);
        $this->assertStringContainsString('not paid', $res['message']);
        $s = $svc->summary($e);
        $this->assertSame(0, $s['sold']);
        $this->assertSame(0, $s['revenue_cents']);
        $this->assertSame(3, $s['types'][0]['left']);
    }

    public function test_setup_is_guarded_secrets_are_encrypted_and_the_stk_needs_the_passkey(): void
    {
        [$owner] = $this->world();
        $this->assertStringNotContainsString('"pk"', json_encode(Setting::get('pesapal')));
        $this->assertStringNotContainsString('"ps"', json_encode(Setting::get('pesapal')));
        $this->assertArrayNotHasKey('consumer_secret', app(PesapalService::class)->settings());
        $this->assertSame('FORBIDDEN', $this->code(fn () => app(PesapalService::class)->save($this->user('viewer'), ['environment' => 'live', 'enabled' => true])));
        $this->assertFalse(app(PesapalService::class)->ready(), 'the notification address is not registered yet');
        Setting::put('mpesa', ['enabled' => true, 'shortcode' => '174379', 'consumer_key' => encrypt('a'), 'consumer_secret' => encrypt('b'), 'hook_token' => 't']);
        $this->assertFalse(app(MpesaService::class)->stkReady(), 'no passkey');
        $this->assertArrayNotHasKey('mpesa', app(TicketPaymentService::class)->methods());
        $this->actingAs($owner)->get(route('pesapal.index'))->assertOk()->assertSee('Card payments');
        $this->actingAs($this->user('viewer'))->post(route('pesapal.save'), ['environment' => 'live'])->assertForbidden();
    }

    public function test_phone_numbers_become_safaricom_numbers(): void
    {
        $this->assertSame('254712345678', MpesaService::msisdn('0712 345 678'));
        $this->assertSame('254112345678', MpesaService::msisdn('+254 112 345 678'));
        $this->assertSame('254712345678', MpesaService::msisdn('254712345678'));
        $this->assertNull(MpesaService::msisdn('0212345678'));
        $this->assertNull(MpesaService::msisdn('12345'));
    }

    public function test_a_lost_mpesa_callback_is_found_by_asking_safaricom(): void
    {
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom('q-1');
        $o = $this->place($e, $type)['order'];
        $o->forceFill(['created_at' => now()->subMinute()])->save();
        Http::fake(['*/oauth/v1/generate*' => Http::response(['access_token' => 'tok']), '*/mpesa/stkpushquery/v1/query' => Http::response(['ResultCode' => '1032', 'ResultDesc' => 'Request cancelled by user'])]);
        Cache::flush();
        $this->assertSame('failed', app(TicketPaymentService::class)->refresh($o)->status);
    }
}
