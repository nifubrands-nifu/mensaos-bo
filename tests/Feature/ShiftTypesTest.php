<?php

namespace Tests\Feature;

use App\Models\RotaShift;
use App\Models\ShiftType;
use App\Models\Site;
use App\Models\User;
use App\Services\RosterService;
use Tests\TestCase;

class ShiftTypesTest extends TestCase
{
    private function owner(): User
    {
        return $this->user('owner');
    }

    public function test_a_shift_type_has_paid_hours_without_the_break_and_handles_overnight(): void
    {
        $day = new ShiftType(['name' => 'Morning', 'start_time' => '07:00', 'end_time' => '15:00', 'break_minutes' => 30]);
        $this->assertSame(7.5, $day->hours());
        $this->assertSame(8.0, $day->lengthHours());
        $night = new ShiftType(['name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => 0]);
        $this->assertSame(8.0, $night->hours());
    }

    public function test_shift_types_are_validated_and_names_stay_unique(): void
    {
        $u = $this->owner();
        $svc = app(RosterService::class);
        $t = $svc->saveType($u, null, ['name' => 'Morning', 'start_time' => '07:00', 'end_time' => '15:00', 'break_minutes' => 30]);
        $this->assertSame('07:00', $t->start_time);
        foreach ([
            ['name' => '', 'start_time' => '07:00', 'end_time' => '15:00'],
            ['name' => 'Same', 'start_time' => '07:00', 'end_time' => '07:00'],
            ['name' => 'Long', 'start_time' => '00:00', 'end_time' => '23:59'],
            ['name' => 'Break', 'start_time' => '07:00', 'end_time' => '08:00', 'break_minutes' => 90],
            ['name' => 'morning', 'start_time' => '08:00', 'end_time' => '12:00'],
        ] as $bad) {
            try {
                $svc->saveType($u, null, $bad);
                $this->fail('should have been refused: '.json_encode($bad));
            } catch (\Throwable $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(1, ShiftType::count());
    }

    public function test_the_pages_open_and_a_shift_type_can_be_saved_and_removed(): void
    {
        $u = $this->owner();
        $site = $this->site()[0];
        $this->actingAs($u)->get(route('roster.types'))->assertOk();
        $this->actingAs($u)->post(route('roster.type.create'), ['name' => 'Evening', 'start_time' => '15:00', 'end_time' => '23:00', 'break_minutes' => 0, 'is_active' => 1])->assertRedirect();
        $t = ShiftType::firstWhere('name', 'Evening');
        $this->assertNotNull($t);
        $this->actingAs($u)->get(route('roster.calendar', ['site' => $site->id, 'month' => now()->format('Y-m')]))->assertOk();
        $this->actingAs($u)->post(route('roster.type.delete', $t))->assertRedirect();
        $this->assertSame(0, ShiftType::count());
    }

    public function test_a_shift_on_the_rota_remembers_its_type_and_keeps_its_times_when_the_type_goes(): void
    {
        $u = $this->owner();
        $site = $this->site()[0];
        $t = app(RosterService::class)->saveType($u, null, ['name' => 'Morning', 'start_time' => '07:00', 'end_time' => '15:00']);
        $this->actingAs($u)->post(route('roster.shift.create'), ['site_id' => $site->id, 'work_date' => now()->addDay()->toDateString(), 'start_time' => '07:00', 'end_time' => '15:00', 'break_minutes' => 0, 'shift_type_id' => $t->id])->assertRedirect();
        $shift = RotaShift::first();
        $this->assertSame($t->id, $shift->shift_type_id);
        app(RosterService::class)->deleteType($u, $t);
        $shift->refresh();
        $this->assertNull($shift->shift_type_id);
        $this->assertSame('07:00', $shift->start_time);
    }
}
