<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\RotaShift;
use App\Services\AttendanceReconService;
use Tests\TestCase;

/** The live attendance board: what is on the clock, compared with the published rota. */
class AttendanceReconTest extends TestCase
{
    private function emp(string $name): Employee
    {
        [$f, $l] = explode(' ', $name.' X');

        return Employee::create(['first_name' => $f, 'last_name' => $l, 'display_name' => $name, 'status' => 'active']);
    }

    public function test_late_working_absent_unrostered_and_missing_clock_out_are_told_apart(): void
    {
        [$site] = $this->site('AAA', 'UTC');
        $u = $this->user('owner');
        $today = now('UTC')->toDateString();
        $at = fn (string $hm) => now('UTC')->setTimeFromTimeString($hm);
        $mk = fn (Employee $e, string $s, string $en) => RotaShift::create(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $today, 'start_time' => $s, 'end_time' => $en, 'break_minutes' => 0, 'status' => 'published', 'created_by' => $u->id]);
        $ok = $this->emp('Okello Ok');
        $late = $this->emp('Late Larry');
        $gone = $this->emp('Gone Gina');
        $extra = $this->emp('Extra Eve');
        $stale = $this->emp('Stale Sam');
        $mk($ok, '00:00', '23:59');
        $mk($late, '00:00', '23:59');
        $mk($gone, '00:00', '23:59');
        $mk($stale, '00:00', '01:00');
        $now = now('UTC');
        // test runs at any hour: place the clock-ins relative to the start of the day
        AttendanceRecord::create(['employee_id' => $ok->id, 'site_id' => $site->id, 'source_ref' => 'a', 'clock_in_at' => $at('00:02')]);
        AttendanceRecord::create(['employee_id' => $late->id, 'site_id' => $site->id, 'source_ref' => 'b', 'clock_in_at' => $at('00:45')]);
        AttendanceRecord::create(['employee_id' => $extra->id, 'site_id' => $site->id, 'source_ref' => 'c', 'clock_in_at' => $at('00:05')]);
        AttendanceRecord::create(['employee_id' => $stale->id, 'site_id' => $site->id, 'source_ref' => 'd', 'clock_in_at' => $at('00:00')]);
        if ($now->hour < 4) {
            $this->markTestSkipped('Needs the day to be a few hours old.');
        }
        $d = app(AttendanceReconService::class)->day($u, $site);
        $by = collect($d['rows'])->keyBy('name');
        $this->assertStringContainsString('late', $by['Late Larry']['flag']);
        $this->assertSame('Working', $by['Okello Ok']['flag']);
        $this->assertStringStartsWith('Absent', $by['Gone Gina']['flag']);
        $this->assertStringContainsString('not on the rota', $by['Extra Eve']['flag']);
        $this->assertSame('Missing clock-out', $by['Stale Sam']['flag']);
        $this->assertSame(4, $d['counts']['working']);
    }

    public function test_the_page_and_its_data_open(): void
    {
        [$site] = $this->site('AAA');
        $u = $this->user('owner');
        $this->actingAs($u)->get(route('time.live', ['site' => $site->id]))->assertOk()->assertSee('Live attendance');
        $this->actingAs($u)->getJson(route('time.live.data', ['site' => $site->id]))->assertOk()->assertJsonStructure(['date', 'rows', 'counts']);
    }
}
