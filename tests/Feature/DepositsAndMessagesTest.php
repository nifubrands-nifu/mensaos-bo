<?php

namespace Tests\Feature;

use App\Models\DepositEntry;
use App\Models\DepositRule;
use App\Models\GuestMessage;
use App\Models\Reservation;
use App\Models\Site;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\DepositRuleService;
use App\Services\GuestMessageService;
use App\Services\OnlineBookingService;
use App\Services\ReservationDeposits;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class DepositsAndMessagesTest extends TestCase
{
    private Site $site;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->site, $this->token] = $this->site('DEP', 'Africa/Nairobi');
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['blackout_dates' => '', 'enabled' => true, 'covers' => 100, 'max_party' => 20, 'min_notice_min' => 0, 'slot_minutes' => 30,
            'channels' => ['email' => true, 'sms' => true, 'whatsapp' => true]]));
    }

    private function day(int $plus = 3): Carbon
    {
        return now('Africa/Nairobi')->addDays($plus)->startOfDay();
    }

    private function rule(array $over = []): DepositRule
    {
        return app(DepositRuleService::class)->save($this->user('owner'), $this->site, null, $over + ['name' => 'Rule', 'priority' => 10, 'mode' => 'per_guest', 'amount' => '5', 'hold_hours' => 24, 'refund_policy' => 'until', 'refund_hours' => 24, 'min_party' => 1]);
    }

    private function at(Carbon $day, string $hm): Carbon
    {
        return BookingService::when($this->site->id, $day->toDateString(), $hm);
    }

    private function book(array $over = []): Reservation
    {
        $day = $this->day();

        return app(OnlineBookingService::class)->book($this->site, $over + ['guest_name' => 'Amina', 'phone' => '0712345678', 'email' => 'amina@example.com', 'party_size' => 4, 'date' => $day->toDateString(), 'time' => '19:00',
            'key' => bin2hex(random_bytes(10)), 'notify' => ['email', 'sms']])['reservation'];
    }

    // ---------------------------------------------------------------- rules

    public function test_a_rule_applies_by_day_date_time_area_and_party(): void
    {
        $day = $this->day();
        $terrace = Venue::create(['site_id' => $this->site->id, 'name' => 'Terrace', 'kind' => 'restaurant', 'seated_capacity' => 40, 'online_bookable' => true, 'is_active' => true]);
        $svc = app(DepositRuleService::class);
        $this->assertNull($svc->resolve($this->site, $this->at($day, '19:00'), 4, null));                    // no rules: no deposit

        $this->rule(['name' => 'Weekends', 'weekdays' => [$day->dayOfWeek]]);
        $this->assertSame(2000, $svc->resolve($this->site, $this->at($day, '19:00'), 4, null)['cents']);     // 500 per guest x 4
        $other = $this->at($day->copy()->addDay(), '19:00');
        $this->assertNull($svc->resolve($this->site, $other, 4, null));                                      // another weekday

        $this->rule(['name' => 'Dinner terrace big', 'priority' => 20, 'venue_id' => $terrace->id, 'time_from' => '18:00', 'time_to' => '22:00', 'min_party' => 6, 'mode' => 'flat', 'amount' => '30']);
        $this->assertSame(3000, $svc->resolve($this->site, $this->at($day, '19:00'), 6, $terrace->id)['cents']);
        $this->assertSame(2000, $svc->resolve($this->site, $this->at($day, '19:00'), 4, $terrace->id)['cents']);   // party too small for the big rule
        $this->assertSame(2000, $svc->resolve($this->site, $this->at($day, '12:00'), 4, $terrace->id)['cents']);   // outside its time window
        $this->assertSame(2000 + 1000, $svc->resolve($this->site, $this->at($day, '19:00'), 6, null)['cents']);    // no area: the weekday rule, 500 x 6
    }

    public function test_a_zero_rule_exempts_and_the_cap_limits(): void
    {
        $day = $this->day();
        $svc = app(DepositRuleService::class);
        $this->rule(['max_amount' => '20']);
        $this->assertSame(2000, $svc->resolve($this->site, $this->at($day, '19:00'), 10, null)['cents']);    // capped
        $this->rule(['name' => 'Lunch free', 'priority' => 50, 'time_to' => '15:00', 'amount' => '0']);
        $this->assertNull($svc->resolve($this->site, $this->at($day, '13:00'), 10, null));                   // exempt at lunch
        $this->assertNotNull($svc->resolve($this->site, $this->at($day, '19:00'), 10, null));
    }

    public function test_a_date_range_and_inactive_rules(): void
    {
        $day = $this->day();
        $svc = app(DepositRuleService::class);
        $r = $this->rule(['date_from' => $day->copy()->addDays(10)->toDateString(), 'date_to' => $day->copy()->addDays(12)->toDateString()]);
        $this->assertNull($svc->resolve($this->site, $this->at($day, '19:00'), 2, null));
        $this->assertNotNull($svc->resolve($this->site, $this->at($day->copy()->addDays(11), '19:00'), 2, null));
        $svc->save($this->user('owner'), $this->site, $r, ['name' => 'Rule', 'priority' => 10, 'mode' => 'per_guest', 'amount' => '5', 'hold_hours' => 24, 'refund_policy' => 'until', 'refund_hours' => 24, 'min_party' => 1,
            'is_active' => false, 'date_from' => $r->date_from->toDateString(), 'date_to' => $r->date_to->toDateString()]);
        $this->assertNull($svc->resolve($this->site, $this->at($day->copy()->addDays(11), '19:00'), 2, null));
    }

    public function test_rules_are_validated_and_need_the_setup_permission_and_site(): void
    {
        try {
            $this->rule(['name' => '', 'mode' => 'bogus', 'amount' => 'abc', 'time_from' => '25:00', 'min_party' => 0, 'refund_policy' => 'x']);
            $this->fail('expected validation errors');
        } catch (ValidationException $e) {
            foreach (['name', 'mode', 'time_from', 'min_party', 'refund_policy'] as $k) {
                $this->assertArrayHasKey($k, $e->errors());
            }
        }
        $this->expectException(ApiError::class);
        app(DepositRuleService::class)->save($this->user('cashier'), $this->site, null, ['name' => 'x']);
    }

    // ---------------------------------------------------------------- booking and ledger

    public function test_a_booking_copies_the_ask_and_terms_and_later_rule_changes_do_not_touch_it(): void
    {
        $rule = $this->rule();
        $r = $this->book();
        $this->assertSame('due', $r->deposit_status);
        $this->assertSame(2000, $r->deposit_cents);
        $this->assertNotNull($r->deposit_due_at);
        $this->assertSame('until', $r->deposit_terms['policy']);
        $rule->update(['amount_cents' => 99900]);
        $this->assertSame(2000, $r->refresh()->deposit_cents);
    }

    public function test_the_hold_starts_when_staff_confirm_a_request(): void
    {
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['blackout_dates' => '', 'auto_confirm' => false]));
        $this->rule();
        $r = $this->book();
        $this->assertSame('requested', $r->status);
        $this->assertNull($r->deposit_due_at);
        app(BookingService::class)->move($this->user('owner'), $r, 'confirmed', null, null);
        $this->assertNotNull($r->refresh()->deposit_due_at);
    }

    public function test_money_is_recorded_idempotently_and_needs_finance_permission(): void
    {
        $this->rule(['amount' => '500']);   // 500 per guest x 4 = 2000.00, which the money below is measured against
        $r = $this->book();
        $svc = app(ReservationDeposits::class);
        $acct = $this->user('accountant');
        $svc->receive($acct, $r, 500_00, 'mobile_money', 'QWE123', 'k-1');
        $svc->receive($acct, $r, 500_00, 'mobile_money', 'QWE123', 'k-1');                                // a retry
        $this->assertSame(1, DepositEntry::count());
        $this->assertSame('due', $r->refresh()->deposit_status);                                          // part paid
        $svc->receive($acct, $r, 1500_00, 'cash', null, 'k-2');
        $this->assertSame('paid', $r->refresh()->deposit_status);
        $this->assertSame(2000_00, ReservationDeposits::held($r));
        $this->assertTrue(GuestMessage::where('kind', 'deposit_received')->exists());

        try {
            $svc->receive($this->user('manager'), $r, 100, 'cash', null);
            $this->fail('manager has no finance permission');
        } catch (ApiError $e) {
            $this->assertSame(403, $e->status);
        }
        $this->expectException(ValidationException::class);
        $svc->receive($acct, $r, 100, 'bank', '', 'k-3');                                                 // a transfer needs a reference
    }

    public function test_the_ledger_is_append_only(): void
    {
        $this->rule(['amount' => '500']);   // 500 per guest x 4 = 2000.00, which the money below is measured against
        $r = $this->book();
        app(ReservationDeposits::class)->receive($this->user('accountant'), $r, 100_00, 'cash', null, 'k-1');
        $e = DepositEntry::first();
        $this->expectException(\LogicException::class);
        $e->update(['amount_cents' => 1]);
    }

    public function test_refund_cannot_exceed_what_is_held_and_forfeit_keeps_it(): void
    {
        $this->rule(['amount' => '500']);   // 500 per guest x 4 = 2000.00, which the money below is measured against
        $r = $this->book();
        $svc = app(ReservationDeposits::class);
        $a = $this->user('accountant');
        $svc->receive($a, $r, 2000_00, 'cash', null, 'k-1');
        try {
            $svc->refund($a, $r, 3000_00, 'cash', null, 'Guest request');
            $this->fail('over-refund');
        } catch (ValidationException) {
        }
        $svc->refund($a, $r, 500_00, 'cash', null, 'Part refund', 'k-r1');
        $this->assertSame(1500_00, ReservationDeposits::held($r->refresh()));
        $svc->forfeit($a, $r, 'Manager decision');
        $this->assertSame(0, ReservationDeposits::held($r->refresh()));
        $this->assertSame('forfeited', $r->deposit_status);
    }

    // ---------------------------------------------------------------- settle

    public function test_cancelling_inside_the_refund_window_forfeits_and_outside_it_is_refundable(): void
    {
        $this->rule(['amount' => '500', 'refund_policy' => 'until', 'refund_hours' => 24]);
        $early = $this->book();
        app(ReservationDeposits::class)->receive($this->user('accountant'), $early, 2000_00, 'cash', null, 'k-1');
        app(OnlineBookingService::class)->cancelByGuest($this->site, $early->refresh());
        $this->assertSame('refund_due', $early->refresh()->deposit_status);

        $late = $this->book(['time' => '20:00']);
        app(ReservationDeposits::class)->receive($this->user('accountant'), $late, 2000_00, 'cash', null, 'k-2');
        $late->update(['deposit_terms' => ['policy' => 'until', 'refund_hours' => 24, 'refund_by' => now()->subHour()->toIso8601String()]]);     // refunds have closed
        app(BookingService::class)->cancelBy($late->refresh(), 'Guest cancelled late');
        $this->assertSame('forfeited', $late->refresh()->deposit_status);
        $this->assertSame('forfeit', DepositEntry::where('reservation_id', $late->id)->orderByDesc('id')->first()->type);
    }

    public function test_the_house_cancelling_is_always_refundable_and_a_no_show_forfeits(): void
    {
        $this->rule(['amount' => '500', 'refund_policy' => 'never']);
        $a = $this->book();
        app(ReservationDeposits::class)->receive($this->user('accountant'), $a, 2000_00, 'cash', null, 'k-1');
        app(BookingService::class)->move($this->user('owner'), $a, 'cancelled', 'We are closed', null);
        $this->assertSame('refund_due', $a->refresh()->deposit_status);

        $b = $this->book(['time' => '20:30']);
        app(ReservationDeposits::class)->receive($this->user('accountant'), $b, 2000_00, 'cash', null, 'k-2');
        $b->update(['starts_at' => now()->subHour()]);
        app(BookingService::class)->move($this->user('owner'), $b->refresh(), 'no_show', null, null);
        $this->assertSame('forfeited', $b->refresh()->deposit_status);
    }

    public function test_unpaid_deposits_release_the_table_when_time_runs_out(): void
    {
        $this->rule(['amount' => '500', 'hold_hours' => 1]);
        $r = $this->book();
        $this->assertSame(0, app(ReservationDeposits::class)->expireUnpaid());
        $r->update(['deposit_due_at' => now()->subMinute()]);
        $this->assertSame(1, app(ReservationDeposits::class)->expireUnpaid());
        $this->assertSame('cancelled', $r->refresh()->status);
        $this->assertSame('lapsed', $r->deposit_status);
        $paid = $this->book(['time' => '21:00']);
        app(ReservationDeposits::class)->receive($this->user('accountant'), $paid, 2000_00, 'cash', null, 'k-9');
        $this->assertSame(0, app(ReservationDeposits::class)->expireUnpaid());                           // paid: never released
    }

    // ---------------------------------------------------------------- messages

    public function test_a_booking_queues_one_message_per_chosen_channel_and_never_twice(): void
    {
        $r = $this->book();
        $this->assertSame(2, GuestMessage::where('reservation_id', $r->id)->count());
        $this->assertSame(0, app(GuestMessageService::class)->queue($r, 'confirmation'));                // same event: no duplicate
        $this->assertSame(['email', 'sms'], GuestMessage::where('reservation_id', $r->id)->orderBy('channel')->pluck('channel')->all());
        $this->assertSame('+254712345678', GuestMessage::where('channel', 'sms')->first()->to);
    }

    public function test_channels_the_site_has_off_or_that_lack_a_contact_are_skipped(): void
    {
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['blackout_dates' => '', 'channels' => ['email' => true, 'sms' => false, 'whatsapp' => false]]));
        $r = $this->book(['email' => '', 'notify' => ['sms', 'whatsapp']]);
        $this->assertSame(0, GuestMessage::where('reservation_id', $r->id)->count());
        $this->expectException(ValidationException::class);
        $this->book(['email' => '', 'notify' => ['email'], 'key' => bin2hex(random_bytes(10))]);          // asked for email, gave none
    }

    public function test_phone_numbers_are_normalised(): void
    {
        $this->assertSame('+254712345678', GuestMessageService::phone('0712 345 678', '+254'));
        $this->assertSame('+254712345678', GuestMessageService::phone('+254 712-345-678', '+254'));
        $this->assertSame('+254712345678', GuestMessageService::phone('254712345678', '+254'));
        $this->assertNull(GuestMessageService::phone('12', '+254'));
        $this->assertNull(GuestMessageService::phone('abc', '+254'));
    }

    public function test_templates_render_and_unknown_placeholders_are_refused(): void
    {
        $this->assertSame('Hi Amina at Cafe', GuestMessageService::render('Hi {name} at {site}', ['name' => 'Amina', 'site' => 'Cafe']));
        $cur = OnlineBookingService::settings($this->site);
        $this->expectException(ValidationException::class);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['blackout_dates' => '', 'templates' => ['confirmation' => 'Hello {password}']]));
    }

    public function test_email_is_sent_and_sms_without_a_provider_fails_with_a_reason_and_can_be_resent(): void
    {
        Mail::fake();
        $r = $this->book();
        $out = app(GuestMessageService::class)->process();
        Mail::assertSentCount(1);
        $sms = GuestMessage::where('channel', 'sms')->where('reservation_id', $r->id)->first()->refresh();
        $this->assertSame('queued', $sms->status);                                                         // first failure is retried later, not lost
        $this->assertStringContainsString('switched on', $sms->last_error);
        $this->assertSame('sent', GuestMessage::where('channel', 'email')->first()->status);
        $this->assertGreaterThanOrEqual(1, $out['sent']);
        $this->expectException(ApiError::class);
        app(GuestMessageService::class)->deliver(GuestMessage::where('channel', 'email')->first(), true);  // a sent message is not resent
    }

    public function test_the_deposit_quote_and_the_public_form_show_the_ask_before_booking(): void
    {
        $this->rule();
        $day = $this->day();
        $q = $this->getJson(route('book.quote', ['code' => 'DEP', 'date' => $day->toDateString(), 'time' => '19:00', 'party' => 4]))->assertOk()->json();
        $this->assertTrue($q['deposit']);
        $this->assertSame(2000, $q['cents']);
        $this->getJson(route('book.quote', ['code' => 'DEP', 'date' => 'junk', 'time' => '19:00', 'party' => 4]))->assertOk()->assertJson(['deposit' => false]);
        $this->get(route('book.form', 'DEP'))->assertOk()->assertSee('Send my confirmation by');
    }

    public function test_the_pos_feed_carries_deposit_state_but_never_the_email(): void
    {
        $this->rule(['amount' => '500']);   // 500 per guest x 4 = 2000.00, which the money below is measured against
        $r = $this->book(['date' => now('Africa/Nairobi')->addDays(2)->toDateString(), 'time' => '12:00']);
        $r->update(['starts_at' => now()->addHours(3)]);                          // inside the window the tills are sent
        app(ReservationDeposits::class)->receive($this->user('accountant'), $r, 2000_00, 'cash', null, 'k-1');
        $res = $this->getJson('/api/v1/sync/bookings', $this->bearer($this->token))->assertOk()->json('reservations');
        $row = collect($res)->firstWhere('number', $r->number);
        $this->assertNotNull($row);
        $this->assertSame('paid', $row['deposit_status']);
        $this->assertSame(2000_00, $row['deposit_held_cents']);
        $this->assertSame('received', $row['deposit_entries'][0]['type']);
        $this->assertArrayNotHasKey('email', $row);
    }
}
