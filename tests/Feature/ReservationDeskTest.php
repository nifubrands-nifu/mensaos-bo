<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Venue;
use App\Services\BookingService;
use App\Services\ReservationDeskService;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The reservation desk: day numbers, venue timeline, analytics, activity, the walk-in and the redesigned pages. */
class ReservationDeskTest extends TestCase
{
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $v = app(BookingService::class)->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Terrace', 'kind' => 'outdoor', 'seated_capacity' => 60, 'standing_capacity' => 80]);

        return [$m, $site, $v, app(BookingService::class)];
    }

    private function book(BookingService $b, $m, $site, ?Venue $v, string $date, string $time, int $party, string $name, array $over = []): Reservation
    {
        return $b->create($m, $over + ['site_id' => $site->id, 'venue_id' => $v?->id, 'guest_name' => $name, 'party_size' => $party, 'date' => $date, 'time' => $time]);
    }

    public function test_the_day_counts_covers_and_the_timeline_places_bookings(): void
    {
        Carbon::setTestNow('2027-03-10 06:00:00');
        [$m, $site, $v, $b] = $this->world();
        $d = '2027-03-10';
        $a = $this->book($b, $m, $site, $v, $d, '12:30', 4, 'Lunch Party');
        $this->book($b, $m, $site, $v, $d, '19:00', 2, 'Dinner Two');
        $c = $this->book($b, $m, $site, $v, $d, '20:00', 2, 'Gone');
        $b->move($m, $c, 'cancelled', 'Changed plans');

        $desk = app(ReservationDeskService::class);
        $t = $desk->today($m);
        $this->assertSame(2, $t['today']);                                                       // the cancelled one is not expected
        $this->assertSame(4, $t['lunch']);
        $this->assertSame(2, $t['dinner']);

        $tl = $desk->timeline($m, $site, $d);
        $this->assertSame(2, $tl['count']);
        $terrace = collect($tl['rows'])->first(fn ($r) => $r['venue']?->id === $v->id);
        $this->assertCount(2, $terrace['items']);
        $lunch = collect($terrace['items'])->firstWhere('id', $a->id);
        $this->assertEqualsWithDelta((12.5 - 8) / 16 * 100, $lunch['left'], 0.1);                 // 12:30 on an 08:00 to 24:00 axis
        $this->assertEqualsWithDelta(1.5 / 16 * 100, $lunch['width'], 0.1);                       // the default 90 minutes
        Carbon::setTestNow();
    }

    public function test_analytics_counts_cancellations_no_shows_and_returning_guests(): void
    {
        Carbon::setTestNow('2027-02-01 09:00:00');                                                  // bookings cannot be made in the past, so book first, then move the clock on
        [$m, $site, $v, $b] = $this->world();
        $first = $this->book($b, $m, $site, $v, '2027-02-20', '19:00', 2, 'Old Guest', ['phone' => '0700111222']);
        $r1 = $this->book($b, $m, $site, $v, '2027-03-02', '19:00', 2, 'Old Guest', ['phone' => '0700111222']);           // returning
        $r2 = $this->book($b, $m, $site, $v, '2027-03-03', '19:00', 4, 'New Guest', ['phone' => '0700333444']);
        $r3 = $this->book($b, $m, $site, $v, '2027-03-04', '19:00', 6, 'Cancel', ['phone' => '0700555666']);
        $r4 = $this->book($b, $m, $site, $v, '2027-03-05', '19:00', 4, 'Absent', ['phone' => '0700777888']);
        Carbon::setTestNow('2027-03-15 09:00:00');
        $b->move($m, $r3, 'cancelled', 'No');
        $b->move($m, $r4, 'no_show');

        [$from, $to] = ReservationDeskService::bounds('month');
        $a = app(ReservationDeskService::class)->analytics($m, $from, $to);
        $this->assertSame(4, $a['total']);
        $this->assertSame(25.0, $a['cancelled']);
        $this->assertSame(25.0, $a['no_show']);
        $this->assertSame(4.0, (float) $a['avg_party']);
        $this->assertSame(25.0, $a['returning']);                                                  // one of four phones was seen before
        $this->assertSame(4, array_sum($a['sources']));
        Carbon::setTestNow();
    }

    public function test_pages_render_and_a_walk_in_is_seated_at_once(): void
    {
        [$m, $site, $v] = $this->world();
        foreach (['bq.reservations', 'bq.timeline', 'bq.analytics', 'bq.activity'] as $name) {
            $this->actingAs($m)->get(route($name))->assertOk();
        }
        $this->actingAs($m)->get(route('bq.reservations', ['range' => 'today', 'status' => 'confirmed']))->assertOk()->assertSee('New entry');
        $this->actingAs($m)->get(route('bq.timeline', ['date' => 'garbage']))->assertOk();

        $this->actingAs($m)->post(route('bq.reservation.store'), ['type' => 'walkin', 'site_id' => $site->id, 'venue_id' => $v->id, 'party_size' => 3, 'table_label' => 'T4'])->assertRedirect();
        $r = Reservation::firstOrFail();
        $this->assertSame('seated', $r->status);
        $this->assertSame('Walk-in', $r->guest_name);
        $this->assertSame('T4', $r->table_label);
        $this->actingAs($m)->get(route('bq.activity'))->assertOk()->assertSee($r->number);

        $this->assertSame(403, $this->actingAs($this->user('viewer'))->get(route('bq.timeline'))->status());
    }
}
