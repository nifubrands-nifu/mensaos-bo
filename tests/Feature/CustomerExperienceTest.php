<?php

namespace Tests\Feature;

use App\Models\ConsentRecord;
use App\Models\Customer;
use App\Models\LoyaltyAccount;
use App\Models\Reservation;
use App\Models\Setting;
use App\Models\WaitlistEntry;
use App\Services\CustomerService;
use App\Services\LoyaltyService;
use App\Services\OnlineBookingService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Customer Experience app's extra screens: reservations, waiting list, orders, loyalty summary, message choices, privacy and the audience list. */
class CustomerExperienceTest extends TestCase
{
    private function member(string $email = 'amina@example.com'): array
    {
        $manager = $this->user('manager');
        $svc = app(CustomerService::class);
        $c = $svc->save($manager, null, ['display_name' => 'Amina Otieno']);
        $svc->addContact($manager, $c, ['kind' => 'email', 'value' => $email]);
        app(LoyaltyService::class)->enroll($manager, $c);
        $token = 'mt_'.str_repeat('a', 48);
        DB::table('member_tokens')->insert(['customer_id' => $c->id, 'token_hash' => hash('sha256', $token), 'last_used_at' => now(), 'expires_at' => now()->addDays(30), 'created_at' => now(), 'updated_at' => now()]);

        return [$c, ['Authorization' => 'Bearer '.$token]];
    }

    private function api(string $m, string $path, array $h, array $body = [])
    {
        return $this->withHeaders($h)->json($m, '/api/v1/app/member/'.$path, $body);
    }

    public function test_a_member_sees_their_own_reservations_and_can_cancel_one(): void
    {
        [$c, $h] = $this->member();
        [$site] = $this->site('CXA');
        [$other] = $this->member('other@example.com');
        $mine = Reservation::create(['site_id' => $site->id, 'number' => 'RSV-CXA-000001', 'guest_name' => 'Amina', 'email' => 'amina@example.com', 'party_size' => 4, 'starts_at' => now()->addDays(3), 'status' => 'confirmed']);
        Reservation::create(['site_id' => $site->id, 'number' => 'RSV-CXA-000002', 'guest_name' => 'Someone', 'email' => 'someone@else.com', 'party_size' => 2, 'starts_at' => now()->addDays(3), 'status' => 'confirmed']);

        $r = $this->api('GET', 'reservations', $h)->assertOk();
        $this->assertCount(1, $r->json('upcoming'));
        $this->assertSame('RSV-CXA-000001', $r->json('upcoming.0.number'));

        $this->api('POST', 'reservations/'.$mine->id.'/cancel', $h)->assertOk();
        $this->assertSame('cancelled', $mine->fresh()->status);

        $theirs = Reservation::where('number', 'RSV-CXA-000002')->first();
        $this->api('POST', 'reservations/'.$theirs->id.'/cancel', $h)->assertStatus(404);   // not theirs
        $this->assertSame('confirmed', $theirs->fresh()->status);
    }

    public function test_a_member_can_join_and_leave_the_waiting_list_once(): void
    {
        [$c, $h] = $this->member();
        [$site] = $this->site('CXB');
        $this->api('POST', 'waitlist', $h, ['store' => 'CXB', 'party_size' => 3])->assertOk();
        $this->api('POST', 'waitlist', $h, ['store' => 'CXB', 'party_size' => 3])->assertOk();   // a second tap does not add another place
        $this->assertSame(1, WaitlistEntry::where('customer_id', $c->id)->count());
        $e = WaitlistEntry::where('customer_id', $c->id)->first();
        $this->assertSame('waiting', $e->status);

        $this->api('POST', 'waitlist', $h, ['store' => 'CXB', 'party_size' => 40])->assertStatus(422);
        $this->api('POST', 'waitlist/'.$e->id.'/leave', $h)->assertOk();
        $this->assertSame('left', $e->fresh()->status);
    }

    public function test_the_waiting_list_can_be_switched_off(): void
    {
        [$c, $h] = $this->member();
        $this->site('CXC');
        Setting::put('member_experience_features', json_encode(['waitlist' => false]));
        $this->api('POST', 'waitlist', $h, ['store' => 'CXC', 'party_size' => 2])->assertStatus(404);
    }

    public function test_order_history_shows_only_this_members_closed_sales_with_their_points(): void
    {
        [$c, $h] = $this->member();
        [$other] = $this->member('other@example.com');
        [$site] = $this->site('CXD');
        $mk = fn ($cust, $n, $total) => DB::table('sales')->insertGetId(['site_id' => $site->id, 'pos_order_id' => $n, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'total_cents' => $total, 'customer_id' => $cust->id, 'order_type' => 'dine_in', 'currency' => 'KES']);
        $mine = $mk($c, 1, 5000);
        $mk($other, 2, 9000);
        DB::table('sale_lines')->insert(['sale_id' => $mine, 'site_id' => $site->id, 'name' => 'Pilau', 'qty' => 2, 'unit_cents' => 2500, 'total_cents' => 5000]);

        $r = $this->api('GET', 'orders', $h)->assertOk();
        $this->assertCount(1, $r->json('items'));
        $this->assertSame(5000, $r->json('items.0.total_cents'));
        $this->assertSame(['2 × Pilau'], $r->json('items.0.lines'));
    }

    public function test_the_loyalty_summary_has_tiers_and_how_to_earn_and_redeem(): void
    {
        [$c, $h] = $this->member();
        app(LoyaltyService::class)->saveRule($this->user('manager'), now()->toDateString(), ['earn_unit' => '10', 'points_per_unit' => 1, 'redeem_value' => '0.50', 'expiry_months' => 12, 'min_redeem_points' => 5, 'tiers' => "Silver,100,150\nGold,500,200", 'reason' => 'Launch']);
        $r = $this->api('GET', 'loyalty', $h)->assertOk();
        $this->assertCount(2, $r->json('loyalty.tiers'));
        $this->assertSame(1, $r->json('loyalty.earn.points_per_unit'));
        $this->assertSame(5, $r->json('loyalty.redeem.min_points'));
        $this->assertFalse($r->json('loyalty.redeem.can_redeem'));   // no points yet
    }

    public function test_message_choices_record_consent_and_interests(): void
    {
        [$c, $h] = $this->member();
        $this->api('PUT', 'preferences', $h, ['channels' => ['sms' => true, 'email' => false], 'interests' => ['Events', 'Not a real topic']])->assertOk();
        $p = $this->api('GET', 'preferences', $h)->json();
        $this->assertTrue($p['channels']['sms']);
        $this->assertFalse($p['channels']['email']);
        $this->assertSame(['Events'], $p['interests']);   // an unknown topic is ignored
        $this->assertTrue(app(CustomerService::class)->consentNow($c->id)['sms.marketing']);

        $this->api('PUT', 'preferences', $h, ['channels' => ['sms' => false]])->assertOk();
        $this->assertFalse(app(CustomerService::class)->consentNow($c->id)['sms.marketing']);
        $this->assertSame(['Events'], $this->api('GET', 'preferences', $h)->json('interests'));   // channels alone do not wipe interests
    }

    public function test_the_privacy_notice_must_be_accepted_again_when_it_changes(): void
    {
        [$c, $h] = $this->member();
        $this->api('POST', 'privacy/accept', $h)->assertOk();
        $p = $this->api('GET', 'privacy', $h)->json();
        $this->assertSame($p['version'], $p['accepted_version']);

        Setting::put('member_privacy_version', '2');
        $p = $this->api('GET', 'privacy', $h)->json();
        $this->assertNotSame($p['version'], $p['accepted_version']);
        $this->assertGreaterThan(0, ConsentRecord::where('customer_id', $c->id)->where('purpose', 'privacy_notice')->count());
    }

    public function test_a_member_can_download_their_data_and_only_their_own(): void
    {
        [$c, $h] = $this->member();
        [$other] = $this->member('other@example.com');
        $d = $this->api('GET', 'export', $h)->assertOk()->json('data');
        $this->assertSame('Amina Otieno', $d['profile']['name']);
        $this->assertStringNotContainsString('other@example.com', json_encode($d));
    }

    public function test_the_place_lists_only_what_is_switched_on(): void
    {
        [$c, $h] = $this->member();
        [$site] = $this->site('CXE');
        $p = $this->api('GET', 'place?store=CXE', $h)->assertOk()->json('place');
        $this->assertNull($p['book_url']);        // online booking is off for this place
        $this->assertSame('/events/CXE', $p['events_url']);
        $this->assertTrue($p['waitlist']);

        Setting::put('member_experience_features', json_encode(['events' => false]));
        $this->assertNull($this->api('GET', 'place?store=CXE', $h)->json('place.events_url'));
        $this->api('GET', 'place?store=NOPE', $h)->assertStatus(404);
    }

    public function test_the_app_screens_can_be_framed_by_the_app_only(): void
    {
        $this->site('CXF');
        $r = $this->get('/events/CXF')->assertOk();
        $this->assertSame("frame-ancestors 'self'", $r->headers->get('Content-Security-Policy'));
        $this->assertSame('SAMEORIGIN', $r->headers->get('X-Frame-Options'));
        $this->get('/login')->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_the_audience_lists_only_members_who_said_yes_and_narrows_by_interest(): void
    {
        [$a, $ha] = $this->member('yes@example.com');
        [$b, $hb] = $this->member('no@example.com');
        $this->api('PUT', 'preferences', $ha, ['channels' => ['email' => true], 'interests' => ['Brunch']])->assertOk();
        $this->api('PUT', 'preferences', $hb, ['channels' => ['email' => false], 'interests' => ['Brunch']])->assertOk();

        $owner = $this->user('owner');
        $r = $this->actingAs($owner)->get(route('loyalty.audience', ['channel' => 'email']))->assertOk();
        $r->assertSee('yes@example.com', false)->assertDontSee('no@example.com', false);
        $this->actingAs($owner)->get(route('loyalty.audience', ['channel' => 'email', 'interest' => 'Events']))->assertOk()->assertDontSee('yes@example.com', false);
        $csv = $this->actingAs($owner)->get(route('loyalty.audience.csv', ['channel' => 'email', 'interest' => 'Brunch']))->assertOk();
        $this->assertStringContainsString('yes@example.com', $csv->streamedContent());
        $this->assertStringNotContainsString('no@example.com', $csv->streamedContent());
    }

    public function test_points_are_credited_by_the_scheduled_command(): void
    {
        [$c, $h] = $this->member();
        [$site] = $this->site('CXG');
        app(LoyaltyService::class)->saveRule($this->user('manager'), now()->toDateString(), ['earn_unit' => '10', 'points_per_unit' => 1, 'redeem_value' => '0.50', 'expiry_months' => 12, 'min_redeem_points' => 5, 'tiers' => '', 'reason' => 'Launch']);
        DB::table('sales')->insert(['site_id' => $site->id, 'pos_order_id' => 9, 'status' => 'closed', 'business_date' => now()->toDateString(), 'closed_at' => now(), 'total_cents' => 5000, 'customer_id' => $c->id, 'currency' => 'KES']);
        $this->artisan('loyalty:accrue')->assertSuccessful();
        $acct = LoyaltyAccount::where('customer_id', $c->id)->first();
        $first = app(LoyaltyService::class)->balance($acct);
        $this->assertGreaterThan(0, $first);
        $this->artisan('loyalty:accrue')->assertSuccessful();   // running again does not double the points
        $this->assertSame($first, app(LoyaltyService::class)->balance($acct));
    }
}
