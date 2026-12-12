<?php

namespace Tests\Feature;

use App\Models\AccountEntry;
use App\Models\Customer;
use App\Models\Event;
use App\Models\FinancialAccount;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyLedger;
use App\Models\MpesaTransaction;
use App\Models\Reservation;
use App\Models\Ticket;
use App\Models\TicketOrder;
use App\Models\TicketType;
use App\Services\BookingService;
use App\Services\CustomerService;
use App\Services\EventService;
use App\Services\FinanceService;
use App\Services\LoyaltyService;
use App\Services\MpesaService;
use App\Services\PesapalService;
use App\Services\TicketingService;
use App\Services\TicketPaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Every kind of spend earns points: tickets, online orders, and bookings belong to the guest who owns the phone number. */
class PointsOnEverySpendTest extends TestCase
{
    private function member(string $phone = '0712345678', string $email = 'amina@example.com'): Customer
    {
        $m = $this->user('manager');
        $svc = app(CustomerService::class);
        $c = $svc->save($m, null, ['display_name' => 'Amina Otieno']);
        $svc->addContact($m, $c, ['kind' => 'email', 'value' => $email]);
        $svc->addContact($m, $c, ['kind' => 'phone', 'value' => $phone]);
        app(LoyaltyService::class)->enroll($m, $c);

        return $c;
    }

    private function rule(): void
    {
        app(LoyaltyService::class)->saveRule($this->user('manager'), now()->toDateString(), ['earn_unit' => '10', 'points_per_unit' => 1, 'redeem_value' => '0.50', 'expiry_months' => 12, 'min_redeem_points' => 5, 'tiers' => '', 'reason' => 'Launch']);
    }

    private function give(Customer $c, int $points): void
    {
        LoyaltyLedger::create(['loyalty_account_id' => LoyaltyAccount::where('customer_id', $c->id)->value('id'), 'type' => 'earn', 'points' => $points, 'reason' => 'test']);
    }

    private function balance(Customer $c): int
    {
        return app(LoyaltyService::class)->balance(LoyaltyAccount::where('customer_id', $c->id)->first());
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

    private function in(TicketType $t, array $over = []): array
    {
        return $over + ['qty' => [$t->id => 2], 'buyer_name' => 'Amina Otieno', 'email' => 'amina@example.com', 'phone' => '0712345678', 'method' => 'mpesa', 'key' => 'k'.random_int(1, 999999)];
    }

    private function place(Event $e, TicketType $t, array $over = [], ?Customer $member = null): array
    {
        return app(TicketPaymentService::class)->place(\App\Models\Site::find($e->site_id), $e, $this->in($t, $over), fn ($o) => 'https://x.test/'.$o->public_token, $member);
    }

    private function stkCallback(string $tok, string $crid, int $amount, string $receipt = 'QK1ABC2DEF', int $code = 0)
    {
        return $this->postJson("/api/hooks/pay/$tok/stk", ['Body' => ['stkCallback' => ['CheckoutRequestID' => $crid, 'ResultCode' => $code, 'ResultDesc' => $code === 0 ? 'ok' : 'Request cancelled by user',
            'CallbackMetadata' => ['Item' => [['Name' => 'Amount', 'Value' => $amount], ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt], ['Name' => 'PhoneNumber', 'Value' => 254712345678], ['Name' => 'TransactionDate', 'Value' => 20271207120000]]]]]]);
    }

    public function test_a_booking_belongs_to_the_guest_who_owns_the_phone_number(): void
    {
        $c = $this->member('0712 345 678');
        [$site] = $this->site('PHA');
        $r = Reservation::create(['site_id' => $site->id, 'number' => 'RSV-PHA-000001', 'guest_name' => 'Amina', 'phone' => '+254712345678', 'party_size' => 2, 'starts_at' => now()->addDay(), 'status' => 'confirmed']);
        $this->assertSame($c->id, $r->fresh()->customer_id);
        $stranger = Reservation::create(['site_id' => $site->id, 'number' => 'RSV-PHA-000002', 'guest_name' => 'Nobody', 'phone' => '0799000111', 'party_size' => 2, 'starts_at' => now()->addDay(), 'status' => 'confirmed']);
        $this->assertNull($stranger->fresh()->customer_id);
        $this->assertSame($c->id, app(CustomerService::class)->findByPhone('0712-345-678')?->id);
    }

    public function test_the_app_finds_bookings_made_with_the_members_phone_in_any_format(): void
    {
        $c = $this->member('0712345678');
        [$site] = $this->site('PHB');
        DB::table('reservations')->insert(['site_id' => $site->id, 'number' => 'RSV-PHB-000001', 'guest_name' => 'Amina', 'phone' => '0712345678', 'party_size' => 2, 'starts_at' => now()->addDays(2), 'status' => 'confirmed', 'duration_min' => 90, 'created_at' => now(), 'updated_at' => now()]);   // saved without the link
        $r = app(\App\Services\CustomerExperience::class)->reservations($c);
        $this->assertCount(1, $r['upcoming']);
    }

    public function test_a_member_pays_part_of_a_ticket_order_with_points_and_gets_them_back_if_it_fails(): void
    {
        Mail::fake();
        $this->rule();
        $c = $this->member();
        $this->give($c, 400);
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $out = $this->place($e, $type, ['redeem_points' => 100], $c);   // 2 tickets at 500; each point is worth 0.50
        $o = $out['order'];
        $this->assertSame(95000, $o->total_cents);
        $this->assertSame(5000, $o->discount_cents);
        $this->assertSame(100, $o->points_redeemed);
        $this->assertSame(300, $this->balance($c));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'stkpush') && $r['Amount'] === 950);

        app(TicketPaymentService::class)->fail($o, 'Cancelled on the phone');
        $this->assertSame(400, $this->balance($c));   // the points come back
    }

    public function test_points_cannot_be_spent_without_signing_in_or_beyond_what_the_order_is_worth(): void
    {
        Mail::fake();
        $this->rule();
        $c = $this->member();
        $this->give($c, 5000);
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        try {
            $this->place($e, $type, ['redeem_points' => 10]);   // a phone number alone never unlocks points
        } finally {
            $this->assertSame(5000, $this->balance($c));
            $this->assertSame(0, TicketOrder::count());
        }
    }

    public function test_a_paid_ticket_order_earns_points_for_the_phone_owner_once_and_a_refund_takes_them_back(): void
    {
        Mail::fake();
        $this->rule();
        $c = $this->member('0712345678');
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $o = $this->place($e, $type)['order'];   // not signed in: matched by the phone number given
        $this->assertSame($c->id, $o->customer_id);
        $this->stkCallback(app(MpesaService::class)->token(), 'ws_CO_1', 1000)->assertOk();

        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(100, $this->balance($c));   // 1,000 spent, 1 point per 10
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(100, $this->balance($c));   // not twice

        TicketOrder::where('id', $o->id)->update(['status' => 'refunded']);
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(0, $this->balance($c));
    }

    public function test_points_used_do_not_earn_points(): void
    {
        Mail::fake();
        $this->rule();
        $c = $this->member('0712345678');
        $this->give($c, 400);
        [, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $o = $this->place($e, $type, ['redeem_points' => 100], $c)['order'];
        $this->stkCallback(app(MpesaService::class)->token(), 'ws_CO_1', 950)->assertOk();
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(300 + 95, $this->balance($c));   // earned on the 950 actually paid
    }

    public function test_a_refunded_ticket_order_returns_the_points_used_and_takes_back_the_points_earned(): void
    {
        Mail::fake();
        $this->rule();
        $c = $this->member('0712345678');
        $this->give($c, 400);
        [$owner, $e, , $type] = $this->world();
        $this->fakeSafaricom();
        $o = $this->place($e, $type, ['redeem_points' => 100], $c)['order'];
        $this->stkCallback(app(MpesaService::class)->token(), 'ws_CO_1', 950)->assertOk();
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(395, $this->balance($c));

        app(TicketingService::class)->refund($owner, $o->refresh(), 'Event cancelled');
        $this->assertSame(495, $this->balance($c));   // the 100 points used come back
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(400, $this->balance($c));   // the 95 earned go
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $this->assertSame(400, $this->balance($c));
    }

    public function test_the_ticket_page_signs_a_guest_in_with_an_emailed_code(): void
    {
        config(['backoffice.member.enabled' => true]);
        Mail::fake();
        [$site] = $this->site('TKS');
        $this->postJson("/tickets/TKS/member/code", ['email' => 'new@example.com'])->assertOk()->assertJson(['ok' => true]);
        $code = null;
        Mail::assertSent(\App\Mail\MemberCodeMail::class, function ($m) use (&$code) {
            $code = $m->code;

            return true;
        });
        $this->postJson("/tickets/TKS/member/verify", ['email' => 'new@example.com', 'code' => '000000'])->assertStatus(422);
        $r = $this->postJson("/tickets/TKS/member/verify", ['email' => 'new@example.com', 'code' => (string) $code])->assertOk();
        $this->assertStringStartsWith('mt_', $r->json('token'));
        $info = $this->postJson("/tickets/TKS/member", ['member' => $r->json('token')])->assertOk();
        $this->assertSame(0, $info->json('points'));   // a new member starts with none
        $this->postJson("/tickets/TKS/member", ['member' => 'mt_nope'])->assertStatus(401);
    }
}
