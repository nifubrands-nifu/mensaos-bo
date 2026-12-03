<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Site;
use App\Services\OnlineBookingService;
use App\Services\PosReservations;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OnlineBookingTest extends TestCase
{
    private Site $site;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->site, $this->token] = $this->site('ONL', 'Africa/Nairobi');
        $this->settings(['enabled' => true, 'covers' => 10, 'max_party' => 6, 'min_notice_min' => 0, 'slot_minutes' => 30, 'duration_min' => 90]);
    }

    private function settings(array $over): void
    {
        $cur = OnlineBookingService::settings($this->site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $this->site, array_merge($cur, ['blackout_dates' => implode(',', $cur['blackout_dates'])], $over));
    }

    private function day(int $plus = 2): string
    {
        return now('Africa/Nairobi')->addDays($plus)->toDateString();
    }

    private function in(array $over = []): array
    {
        return $over + ['guest_name' => 'Amina Otieno', 'phone' => '0712 345 678', 'party_size' => 2, 'date' => $this->day(), 'time' => '19:00', 'key' => bin2hex(random_bytes(10))];
    }

    private function book(array $over = []): array
    {
        return app(OnlineBookingService::class)->book($this->site, $this->in($over));
    }

    public function test_slots_follow_opening_hours_notice_and_closed_days(): void
    {
        $svc = app(OnlineBookingService::class);
        $times = collect($svc->slots($this->site, $this->day(), 2)['slots'])->pluck('time');
        $this->assertSame('12:00', $times->first());
        $this->assertSame('22:00', $times->last());
        $this->settings(['closed_weekdays' => [Carbon::parse($this->day())->dayOfWeek]]);
        $this->assertSame([], $svc->slots($this->site, $this->day(), 2)['slots']);
        $this->settings(['closed_weekdays' => [], 'blackout_dates' => $this->day()]);
        $this->assertStringContainsString('closed', $svc->slots($this->site, $this->day(), 2)['reason']);
        $this->settings(['blackout_dates' => '']);
        $this->assertStringContainsString('call us', $svc->slots($this->site, $this->day(), 9)['reason']);
        $this->assertSame([], $svc->slots($this->site, $this->day(500), 2)['slots']);
        $this->assertSame([], $svc->slots($this->site, now('Africa/Nairobi')->subDay()->toDateString(), 2)['slots']);
        $this->assertSame([], $svc->slots($this->site, 'garbage', 2)['slots']);
    }

    public function test_a_booking_is_confirmed_and_uses_up_seats_for_overlapping_times_only(): void
    {
        $out = $this->book(['party_size' => 6]);
        $this->assertSame('confirmed', $out['reservation']->status);
        $this->assertSame('online', $out['reservation']->source);
        $this->assertNotNull($out['token']);
        $at = fn (string $t) => collect(app(OnlineBookingService::class)->slots($this->site, $this->day(), 2)['slots'])->firstWhere('time', $t);
        $this->assertSame(4, $at('19:00')['free']);
        $this->assertSame(4, $at('20:00')['free']);        // 19:00 + 90 min overlaps 20:00
        $this->assertSame(10, $at('21:00')['free']);       // over by then
        $this->assertSame(10, $at('17:30')['free']);
    }

    public function test_the_last_seats_cannot_be_taken_twice(): void
    {
        $this->book(['party_size' => 6]);
        $this->book(['party_size' => 4]);
        $this->expectExceptionMessage('just been taken');
        $this->book(['party_size' => 2]);
    }

    public function test_sending_the_form_twice_makes_one_reservation(): void
    {
        $key = bin2hex(random_bytes(10));
        $a = $this->book(['key' => $key]);
        $b = $this->book(['key' => $key]);
        $this->assertSame($a['reservation']->id, $b['reservation']->id);
        $this->assertNull($b['token']);
        $this->assertSame(1, Reservation::count());
    }

    public function test_requests_wait_for_staff_when_auto_confirm_is_off(): void
    {
        $this->settings(['auto_confirm' => false]);
        $this->assertSame('requested', $this->book()['reservation']->status);
    }

    public function test_bad_details_are_refused_and_nothing_is_created(): void
    {
        foreach ([['guest_name' => ''], ['phone' => 'call me'], ['email' => 'nope'], ['party_size' => 0], ['party_size' => 99], ['time' => '03:00'], ['date' => now('Africa/Nairobi')->subDay()->toDateString()]] as $bad) {
            try {
                $this->book($bad);
                $this->fail('accepted '.json_encode($bad));
            } catch (ValidationException|\App\Support\ApiError) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, Reservation::count());
    }

    public function test_online_booking_switched_off_refuses(): void
    {
        $this->settings(['enabled' => false]);
        $this->get('/book/ONL')->assertNotFound();
        $this->expectExceptionMessage('not available');
        $this->book();
    }

    public function test_public_page_booking_flow_and_secret_link(): void
    {
        $this->get('/book/onl')->assertOk()->assertSee('Reserve a table');
        $this->getJson('/book/ONL/slots?date='.$this->day().'&party=2')->assertOk()->assertJsonPath('slots.0.time', '12:00');
        $r = $this->post('/book/ONL', $this->in());
        $r->assertRedirect();
        $url = $r->headers->get('Location');
        $this->get($url)->assertOk()->assertSee('RSV-ONL-000001')->assertHeader('Cache-Control');
        $res = Reservation::firstOrFail();
        $this->assertNotSame(basename($url), $res->manage_token_hash);                                  // only a hash is stored
        $this->assertSame(64, strlen($res->manage_token_hash));
        $this->get('/book/ONL/r/RSV-ONL-000001/wrongtoken')->assertNotFound();
        $this->get('/book/ONL/r/RSV-ONL-000001/'.str_repeat('a', 32))->assertNotFound();
        $this->post($url.'/cancel')->assertSessionHas('ok');
        $this->assertSame('cancelled', $res->refresh()->status);
        $this->flushSession();
        $this->post($url.'/cancel')->assertSessionMissing('ok');   // already cancelled: no second confirmation
        $this->assertSame('cancelled', $res->refresh()->status);
    }

    public function test_honeypot_creates_nothing(): void
    {
        $this->post('/book/ONL', $this->in(['website' => 'http://spam.example']))->assertRedirect();
        $this->assertSame(0, Reservation::count());
    }

    public function test_guest_cannot_cancel_too_close_to_the_time(): void
    {
        $this->settings(['cancel_cutoff_min' => 180]);
        $out = $this->book(['date' => $this->day(), 'time' => '12:00']);
        $out['reservation']->update(['starts_at' => now()->addMinutes(60)]);        // the booking is an hour away: inside the 180 minute cut-off
        $this->expectExceptionMessage('too close');
        app(OnlineBookingService::class)->cancelByGuest($this->site, $out['reservation']);
    }

    public function test_settings_need_the_setup_permission_and_site_scope(): void
    {
        $this->expectException(\App\Support\ApiError::class);
        app(OnlineBookingService::class)->saveSettings($this->user('viewer'), $this->site, OnlineBookingService::settings($this->site));
    }

    public function test_the_pos_feed_carries_online_bookings_and_cancellations(): void
    {
        $a = $this->book(['date' => $this->day(1)])['reservation'];
        $b = $this->book(['date' => $this->day(1), 'guest_name' => 'Gone Guest', 'time' => '13:00']);
        app(\App\Services\BookingService::class)->cancelBy($b['reservation'], 'Cancelled online by the guest');
        $feed = $this->getJson('/api/v1/sync/bookings', $this->bearer($this->token))->assertOk()->json('reservations');
        $byNum = collect($feed)->keyBy('number');
        $this->assertSame('confirmed', $byNum[$a->number]['status']);
        $this->assertSame('online', $byNum[$a->number]['source']);
        $this->assertSame('cancelled', $byNum[$b['reservation']->number]['status']);
    }

    // ---- till -> back office

    private function pos(array $p, string $id): void
    {
        $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => [['event_id' => $id, 'type' => 'reservation.synced', 'occurred_at' => now()->toIso8601String(), 'payload' => $p]]], $this->bearer($this->token))->assertOk();
    }

    public function test_the_till_can_mark_arrival_seating_and_cancellation_and_old_news_cannot_undo_it(): void
    {
        $r = $this->book()['reservation'];
        $this->pos(['ref' => $r->number, 'status' => 'booked', 'starts_at' => $r->starts_at->toIso8601String(), 'arrived_at' => now()->toIso8601String()], 'e1');
        $this->assertNotNull($r->refresh()->arrived_at);
        $this->assertSame('confirmed', $r->status);
        $this->pos(['ref' => $r->number, 'status' => 'seated', 'starts_at' => $r->starts_at->toIso8601String(), 'table' => 'T07'], 'e2');
        $this->assertSame(['seated', 'T07'], [$r->refresh()->status, $r->table_label]);
        $this->pos(['ref' => $r->number, 'status' => 'booked', 'starts_at' => $r->starts_at->toIso8601String()], 'e3');          // a late, older event
        $this->assertSame('seated', $r->refresh()->status);
        $this->pos(['ref' => $r->number, 'status' => 'seated', 'starts_at' => $r->starts_at->toIso8601String(), 'table' => 'T07'], 'e2');   // a replay
        $this->assertSame(1, \App\Models\PosEvent::where('event_id', 'e2')->count());
    }

    public function test_a_reservation_made_at_the_till_appears_once_in_the_back_office(): void
    {
        $p = ['ref' => 'P-12', 'status' => 'booked', 'guest' => 'Phone Guest', 'phone' => '0700000000', 'party_size' => 3, 'starts_at' => now()->addDay()->toIso8601String(), 'duration_min' => 90];
        $this->pos($p, 'n1');
        $this->pos($p, 'n2');                                                                  // same booking, different event id
        $this->assertSame(1, Reservation::where('pos_ref', 'P-12')->count());
        $this->assertSame('pos', Reservation::where('pos_ref', 'P-12')->value('source'));
        $this->pos(['ref' => 'P-12', 'status' => 'canceled', 'starts_at' => $p['starts_at'], 'cancel_reason' => 'Guest rang'], 'n3');
        $this->assertSame('cancelled', Reservation::where('pos_ref', 'P-12')->value('status'));
        $this->pos(['ref' => 'P-12', 'status' => 'seated', 'starts_at' => $p['starts_at']], 'n4');
        $this->assertSame('cancelled', Reservation::where('pos_ref', 'P-12')->value('status'));      // final
    }

    public function test_a_till_cannot_touch_another_sites_reservation_or_invent_numbers(): void
    {
        [$other] = $this->site('OTH');
        $mine = $this->book()['reservation'];
        $this->pos(['ref' => 'RSV-ONL-999999', 'status' => 'seated', 'starts_at' => now()->toIso8601String()], 'x1');
        $this->assertSame('ignored', \App\Models\PosEvent::where('event_id', 'x1')->value('status'));
        (new PosReservations)->apply($other, ['ref' => $mine->number, 'status' => 'canceled', 'starts_at' => now()->toIso8601String()], now());
        $this->assertSame('confirmed', $mine->refresh()->status);
    }
}
