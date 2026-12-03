<?php

namespace Tests\Feature;

use App\Models\Venue;
use App\Models\VenueTable;
use App\Services\FloorMirror;
use App\Services\FloorPlanService;
use App\Support\ApiError;
use Tests\TestCase;

/** Online booking uses the restaurant's own (POS) floor plan. */
class FloorMirrorTest extends TestCase
{
    private function section(array $over = []): void
    {
        $this->entry($this->user('owner'), 'floor_section', $over + ['name' => 'Terrace', 'table_prefix' => 'T', 'first_number' => 1, 'table_count' => 4, 'number_width' => 2, 'seats' => 4, 'shape' => 'circle']);
    }

    public function test_floor_sections_become_bookable_areas_with_the_same_tables(): void
    {
        [$site] = $this->site('AAA');
        $this->section();
        FloorMirror::ensure($site);
        $v = Venue::where('site_id', $site->id)->where('name', 'Terrace')->firstOrFail();
        $this->assertSame('config', $v->layout_source);
        $this->assertTrue((bool) $v->online_bookable);
        $t = VenueTable::where('venue_id', $v->id)->orderBy('label')->get();
        $this->assertSame(['T01', 'T02', 'T03', 'T04'], $t->pluck('label')->all());
        $this->assertSame('round', $t[0]->shape);
        $this->assertSame(4, (int) $t[0]->seats);
        FloorMirror::ensure($site);   // running again adds nothing
        $this->assertSame(4, VenueTable::where('venue_id', $v->id)->count());
    }

    public function test_the_layout_a_till_sends_replaces_the_default_positions(): void
    {
        [$site, $token] = $this->site('AAA');
        $this->section(['code' => 'FLR-TERR']);
        FloorMirror::ensure($site);
        $this->postJson('/api/v1/sync/floor', ['sections' => [['code' => 'FLR-TERR', 'name' => 'Terrace', 'tables' => [
            ['label' => 'T01', 'shape' => 'circle', 'x' => 33.5, 'y' => 71, 'seats' => 6], ['label' => 'T02', 'shape' => 'square', 'x' => 80, 'y' => 20, 'seats' => 2]]]]], $this->bearer($token))
            ->assertOk()->assertJson(['tables' => 2]);
        $v = Venue::where('site_id', $site->id)->where('name', 'Terrace')->firstOrFail();
        $this->assertSame(1, Venue::where('site_id', $site->id)->count());   // the same area, not a second one
        $this->assertSame('pos', $v->layout_source);
        $t1 = VenueTable::where('venue_id', $v->id)->where('label', 'T01')->firstOrFail();
        $this->assertEquals(33.5, $t1->x);
        $this->assertEquals(71, $t1->y);
        $this->assertSame(6, (int) $t1->seats);
        $this->assertFalse((bool) VenueTable::where('venue_id', $v->id)->where('label', 'T03')->exists());   // not on the till's plan any more
        FloorMirror::ensure($site);   // numbering never overwrites what the till sent
        $this->assertEquals(33.5, $t1->refresh()->x);
        $this->assertSame(2, VenueTable::where('venue_id', $v->id)->count());
    }

    public function test_the_floor_endpoint_and_guest_page_show_the_mirrored_plan(): void
    {
        [$site, $token] = $this->site('AAA');
        $this->postJson('/api/v1/sync/floor', ['sections' => [['code' => 'S1', 'name' => 'Main hall', 'tables' => [['label' => 'A1', 'shape' => 'square', 'x' => 25, 'y' => 40, 'seats' => 4]]]]], $this->bearer($token))->assertOk();
        $v = Venue::where('name', 'Main hall')->firstOrFail();
        $cur = \App\Services\OnlineBookingService::settings($site);
        app(\App\Services\OnlineBookingService::class)->saveSettings($this->user('owner'), $site, array_merge($cur, ['blackout_dates' => '', 'enabled' => true, 'choose_tables' => true]));
        $this->flushHeaders();
        $j = $this->getJson(route('book.floor', 'AAA').'?venue_id='.$v->id.'&date='.now()->addDays(2)->toDateString().'&time=19:00')->assertOk()->json();
        $this->assertTrue($j['enabled']);
        $t = $j['venues'][0]['tables'][0];
        $this->assertSame(['A1', 25.0, 40.0, 4], [$t['label'], (float) $t['x'], (float) $t['y'], $t['seats']]);
    }

    public function test_a_mirrored_area_cannot_be_edited_in_the_back_office(): void
    {
        [$site] = $this->site('AAA');
        $this->section();
        FloorMirror::ensure($site);
        $v = Venue::where('site_id', $site->id)->firstOrFail();
        $t = VenueTable::where('venue_id', $v->id)->firstOrFail();
        $svc = app(FloorPlanService::class);
        $o = $this->user('owner');
        foreach ([fn () => $svc->moveTable($o, $t, 10, 10), fn () => $svc->deleteTable($o, $t), fn () => $svc->saveTable($o, null, ['venue_id' => $v->id, 'label' => 'X1', 'seats' => 2, 'shape' => 'square'])] as $try) {
            try {
                $try();
                $this->fail('a mirrored area was edited');
            } catch (ApiError $e) {
                $this->assertSame('LAYOUT_FROM_POS', $e->errorCode);
            }
        }
    }

    public function test_the_online_booking_screen_lists_the_areas_and_saves_which_are_offered(): void
    {
        [$site] = $this->site('AAA');
        $this->section();
        $o = $this->user('owner');
        $this->actingAs($o)->get(route('bq.online', ['site' => $site->id]))->assertOk()->assertSee('Floor plan for online booking')->assertSee('Terrace');
        $v = Venue::where('site_id', $site->id)->where('name', 'Terrace')->firstOrFail();
        $this->actingAs($o)->post(route('bq.online.areas'), ['site_id' => $site->id])->assertRedirect();
        $this->assertFalse((bool) $v->refresh()->online_bookable);
        $this->actingAs($o)->post(route('bq.online.areas'), ['site_id' => $site->id, 'areas' => [$v->id]])->assertRedirect();
        $this->assertTrue((bool) $v->refresh()->online_bookable);
    }
}
