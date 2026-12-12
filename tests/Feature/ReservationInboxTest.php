<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Services\OnlineBookingService;
use Tests\TestCase;

/** The reservation request inbox: requests as cards, accept and decline. */
class ReservationInboxTest extends TestCase
{
    private function request(string $name = 'Amina Otieno'): Reservation
    {
        [$site] = $this->site('INB', 'Africa/Nairobi');
        $s = OnlineBookingService::settings($site);
        app(OnlineBookingService::class)->saveSettings($this->user('owner'), $site, array_merge($s, ['blackout_dates' => implode(',', $s['blackout_dates']), 'enabled' => true, 'auto_confirm' => false, 'covers' => 20, 'max_party' => 8, 'min_notice_min' => 0]));
        $out = app(OnlineBookingService::class)->book($site, ['guest_name' => $name, 'phone' => '0712 345 678', 'party_size' => 2, 'date' => now('Africa/Nairobi')->addDays(2)->toDateString(), 'time' => '19:00', 'notes' => 'Window seat please', 'key' => bin2hex(random_bytes(10))]);

        return Reservation::findOrFail($out['reservation']->id);
    }

    public function test_a_request_shows_as_a_card_and_can_be_accepted(): void
    {
        $x = $this->request();
        $this->assertSame('requested', $x->status);
        $u = $this->user('manager');
        $this->actingAs($u)->get(route('bq.requests'))->assertOk()->assertSee('Amina Otieno')->assertSee('Window seat please')->assertSee('Accept')->assertSee('Decline');
        $this->actingAs($u)->get(route('bq.reservations'))->assertOk()->assertSee('Requests');
        $this->actingAs($u)->post(route('bq.reservation.move', $x), ['to' => 'confirmed'])->assertRedirect();
        $this->assertSame('confirmed', $x->refresh()->status);
        $this->actingAs($u)->get(route('bq.requests'))->assertOk()->assertSee('accepted');
    }

    public function test_declining_needs_a_reason_and_records_it(): void
    {
        $x = $this->request('Peter Kamau');
        $u = $this->user('manager');
        $this->actingAs($u)->post(route('bq.reservation.move', $x), ['to' => 'cancelled', 'reason' => ''])->assertSessionHasErrors();
        $this->assertSame('requested', $x->refresh()->status);
        $this->actingAs($u)->post(route('bq.reservation.move', $x), ['to' => 'cancelled', 'reason' => 'We are fully booked at that time'])->assertRedirect();
        $this->assertSame('cancelled', $x->refresh()->status);
        $this->actingAs($u)->get(route('bq.requests'))->assertSee('declined')->assertSee('fully booked');
    }

    public function test_someone_without_booking_rights_cannot_see_or_decide(): void
    {
        $x = $this->request();
        $v = $this->user('viewer');
        $this->actingAs($v)->get(route('bq.requests'))->assertForbidden();
        $this->actingAs($v)->post(route('bq.reservation.move', $x), ['to' => 'confirmed'])->assertForbidden();
        $this->assertSame('requested', $x->refresh()->status);
    }
}
