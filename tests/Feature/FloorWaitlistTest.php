<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\VenueTable;
use App\Models\WaitlistEntry;
use App\Services\BookingService;
use App\Services\FloorPlanService;
use App\Services\WaitlistService;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Floor plan tables, giving reservations tables without double-booking, and the waitlist. */
class FloorWaitlistTest extends TestCase
{
    private function world(): array
    {
        $m = $this->user('manager');
        [$site] = $this->site('AAA');
        $b = app(BookingService::class);
        $v = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Salon', 'kind' => 'dining', 'seated_capacity' => 60, 'standing_capacity' => 80]);

        return [$m, $site, $v, $b, app(FloorPlanService::class)];
    }

    private function res(BookingService $b, $m, $site, $v, string $time, int $party = 2, string $name = 'Guest'): Reservation
    {
        return $b->create($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'guest_name' => $name, 'party_size' => $party, 'date' => now()->format('Y-m-d'), 'time' => $time]);
    }

    private function code(callable $fn): string
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->errorCode;
        } catch (ValidationException) {
            return 'INVALID';
        }

        return 'OK';
    }

    public function test_tables_are_validated_scoped_and_laid_out(): void
    {
        Carbon::setTestNow('2027-05-03 06:00:00');
        [$m, , $v, , $f] = $this->world();
        $this->assertSame('FORBIDDEN', $this->code(fn () => $f->saveTable($this->user('viewer'), null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 2])));
        $t = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 4, 'shape' => 'round']);
        $this->assertSame('round', $t->shape);
        $this->assertSame('INVALID', $this->code(fn () => $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 2])));      // duplicate name
        $this->assertSame('INVALID', $this->code(fn () => $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T2', 'seats' => 0])));
        $f->moveTable($m, $t, 40.5, 60);
        $this->assertEquals(40.5, $t->fresh()->x);
        $this->assertSame('INVALID', $this->code(fn () => $f->moveTable($m, $t, 140, 10)));
        Carbon::setTestNow();
    }

    public function test_a_table_cannot_hold_two_overlapping_reservations_or_a_party_too_big(): void
    {
        Carbon::setTestNow('2027-05-03 06:00:00');
        [$m, $site, $v, $b, $f] = $this->world();
        $t = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 4]);
        $a = $this->res($b, $m, $site, $v, '19:00', 4, 'Anna');
        $f->assign($m, $a, $t->id);
        $this->assertSame('T1', $a->fresh()->table_label);

        $overlap = $this->res($b, $m, $site, $v, '19:30', 2, 'Ben');                              // inside Anna's 90 minutes
        $this->assertSame('TABLE_BUSY', $this->code(fn () => $f->assign($m, $overlap, $t->id)));
        $later = $this->res($b, $m, $site, $v, '21:00', 2, 'Cy');
        $this->assertSame('OK', $this->code(fn () => $f->assign($m, $later, $t->id)));            // after Anna has finished
        $big = $this->res($b, $m, $site, $v, '12:00', 6, 'Big');
        $this->assertSame('TOO_SMALL', $this->code(fn () => $f->assign($m, $big, $t->id)));
        $this->assertSame('OK', $this->code(fn () => $f->assign($m, $big, $t->id, true)));        // tables pushed together

        $other = $b->saveVenue($m, null, ['site_id' => $site->id, 'name' => 'Terrace', 'kind' => 'outdoor', 'seated_capacity' => 20]);
        $x = $f->saveTable($m, null, ['venue_id' => $other->id, 'label' => 'X1', 'seats' => 4]);
        $this->assertSame('INVALID', $this->code(fn () => $f->assign($m, $overlap, $x->id)));      // a table of another venue

        $this->assertSame('IN_USE', $this->code(fn () => $f->deleteTable($m, $t)));                // live reservations hold it
        $this->assertSame('TABLE_BUSY', $this->code(fn () => $b->update($m, $later, ['venue_id' => $v->id, 'guest_name' => 'Cy', 'party_size' => 2, 'date' => now()->format('Y-m-d'), 'time' => '19:15'])));
        Carbon::setTestNow();
    }

    public function test_the_snapshot_shows_free_reserved_and_occupied(): void
    {
        Carbon::setTestNow('2027-05-03 06:00:00');
        [$m, $site, $v, $b, $f] = $this->world();
        $t1 = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 4]);
        $t2 = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T2', 'seats' => 4]);
        $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T3', 'seats' => 4]);
        $a = $this->res($b, $m, $site, $v, '12:00');
        $c = $this->res($b, $m, $site, $v, '12:00');
        $f->assign($m, $a, $t1->id);
        $f->assign($m, $c, $t2->id);
        Carbon::setTestNow('2027-05-03 12:05:00');
        $b->move($m, $a, 'seated');
        $at = Carbon::parse('2027-05-03 12:30:00');
        $states = collect($f->snapshot($m, $v, $at))->mapWithKeys(fn ($r) => [$r['table']->label => $r['state']])->all();
        $this->assertSame(['T1' => 'occupied', 'T2' => 'reserved', 'T3' => 'free'], $states);
        $this->assertSame('free', collect($f->snapshot($m, $v, Carbon::parse('2027-05-03 15:00:00')))->first(fn ($r) => $r['table']->label === 'T1')['state']);
        Carbon::setTestNow();
    }

    public function test_the_waitlist_runs_from_waiting_to_notified_to_seated(): void
    {
        Carbon::setTestNow('2027-05-03 19:00:00');
        [$m, $site, $v, , $f] = $this->world();
        $t = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T1', 'seats' => 4]);
        $w = app(WaitlistService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $w->add($this->user('viewer'), ['site_id' => $site->id, 'party_size' => 2])));
        $this->assertSame('INVALID', $this->code(fn () => $w->add($m, ['site_id' => $site->id, 'party_size' => 0])));
        $e = $w->add($m, ['site_id' => $site->id, 'venue_id' => $v->id, 'guest_name' => 'Walk Up', 'phone' => '0700123123', 'party_size' => 3, 'quoted_minutes' => '20']);
        $this->assertSame('waiting', $e->status);
        $this->assertCount(1, $w->open($m));

        $w->act($m, $e, 'notify');
        $this->assertSame('notified', $e->fresh()->status);
        $seated = $w->act($m, $e, 'seat', ['table_id' => $t->id]);
        $this->assertSame('seated', $seated->status);
        $r = Reservation::findOrFail($seated->reservation_id);
        $this->assertSame('seated', $r->status);
        $this->assertSame($t->id, $r->table_id);
        $this->assertSame('BAD_STATE', $this->code(fn () => $w->act($m, $e, 'left')));              // already closed
        $this->assertCount(0, $w->open($m));

        $second = $w->add($m, ['site_id' => $site->id, 'guest_name' => 'Gone', 'party_size' => 2]);
        $this->assertSame('left', $w->act($m, $second, 'left')->status);
        Carbon::setTestNow();
    }

    public function test_screens_render_and_a_table_can_be_given_from_the_drawer(): void
    {
        [$m, $site, $v, $b, $f] = $this->world();
        $t = $f->saveTable($m, null, ['venue_id' => $v->id, 'label' => 'T9', 'seats' => 6]);
        foreach ([['bq.floor', []], ['bq.floor', ['mode' => 'edit']], ['bq.waitlist', []], ['bq.reservations', ['new' => 1, 'table_id' => $t->id, 'venue_id' => $v->id]]] as [$name, $q]) {
            $this->actingAs($m)->get(route($name, $q))->assertOk();
        }
        $this->actingAs($m)->get(route('bq.floor', ['mode' => 'edit']))->assertSee('T9');
        $this->actingAs($m)->postJson(route('bq.table.move', $t), ['x' => 20, 'y' => 30])->assertOk();
        $this->actingAs($m)->postJson(route('bq.table.move', $t), ['x' => 200, 'y' => 30])->assertStatus(422);

        $this->actingAs($m)->post(route('bq.reservation.store'), ['site_id' => $site->id, 'venue_id' => $v->id, 'table_id' => $t->id, 'guest_name' => 'Drawer', 'party_size' => 2, 'date' => now()->addDay()->format('Y-m-d'), 'time' => '19:00'])->assertRedirect();
        $this->assertSame($t->id, Reservation::firstWhere('guest_name', 'Drawer')->table_id);
        $this->actingAs($m)->post(route('bq.waitlist.add'), ['site_id' => $site->id, 'guest_name' => 'Line', 'party_size' => 2])->assertRedirect(route('bq.waitlist'));
        $this->assertSame(1, WaitlistEntry::count());
        $this->actingAs($m)->get(route('bq.waitlist'))->assertSee('Line');
        $this->assertSame(1, VenueTable::count());
    }
}
