<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveLedger;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PosEvent;
use App\Models\RotaShift;
use App\Models\Setting;
use App\Services\HrService;
use App\Services\LeaveService;
use App\Services\RosterService;
use App\Services\TimekeepingService;
use App\Support\ApiError;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Phase 13b: leave, rota, attendance from POS clock events, corrections, timesheets. */
class HrTimeTest extends TestCase
{
    private function world(): array
    {
        $hr = $this->user('hr');
        $mgr = $this->user('manager');
        [$site, $token] = $this->site('AAA', 'Africa/Nairobi');
        $svc = app(HrService::class);
        $title = $svc->saveTitle($mgr, null, ['name' => 'Waiter']);
        $e = $svc->save($mgr, null, ['first_name' => 'Amina', 'last_name' => 'Otieno', 'job_title_id' => $title->id, 'site_id' => $site->id, 'start_date' => now()->subDays(30)->toDateString()]);
        $svc->act($mgr, $e, 'activate');

        return [$hr, $mgr, $site, $token, $e->refresh(), $title];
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

    private function monday(int $weeks = 2): \Illuminate\Support\Carbon
    {
        return now()->addWeeks($weeks)->startOfWeek();
    }

    // ------------------------------------------------------------------ leave

    public function test_leave_types_balances_and_working_days(): void
    {
        [$hr, $mgr, , , $e] = $this->world();
        $svc = app(LeaveService::class);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->saveType($mgr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 21])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveType($hr, null, ['code' => 'x', 'name' => 'Bad'])));
        $this->assertSame('INVALID', $this->code(fn () => $svc->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 21.3])));
        $t = $svc->saveType($hr, null, ['code' => 'annual', 'name' => 'Annual', 'annual_days' => 21]);
        $this->assertSame('ANNUAL', $t->code);
        $this->assertSame(1, $svc->grantAnnual($hr, 2027));
        $this->assertSame(0, $svc->grantAnnual($hr, 2027));    // once per person, type and year
        $this->assertSame(21.0, $svc->balance($e->id, $t->id));
        $mon = $this->monday();
        $this->assertSame(5.0, $svc->workingDays($mon->toDateString(), $mon->copy()->addDays(6)->toDateString()));
        $svc->addHoliday($mgr, $mon->copy()->addDays(2)->toDateString(), 'Holiday');
        $this->assertSame(4.0, $svc->workingDays($mon->toDateString(), $mon->copy()->addDays(6)->toDateString()));
        $this->assertSame('INVALID', $this->code(fn () => $svc->addHoliday($mgr, $mon->copy()->addDays(2)->toDateString(), 'Again')));
        $svc->adjust($mgr, $e, $t->id, '-1', 'Taken before the system');
        $this->assertSame(20.0, $svc->balance($e->id, $t->id));
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->adjust($mgr, $e, $t->id, '-50', 'Too much')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->adjust($mgr, $e, $t->id, '2', ' ')));
    }

    public function test_requests_are_checked_approved_and_cancelled_through_the_ledger(): void
    {
        [$hr, $mgr, , , $e] = $this->world();
        $svc = app(LeaveService::class);
        $t = $svc->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $unpaid = $svc->saveType($hr, null, ['code' => 'UNPAID', 'name' => 'Unpaid', 'annual_days' => 0, 'allow_negative' => true, 'is_paid' => false]);
        $svc->grantAnnual($hr, 2027);
        $mon = $this->monday()->toDateString();
        $fri = $this->monday()->addDays(4)->toDateString();
        $this->assertSame('INVALID', $this->code(fn () => $svc->request($mgr, $e, $t->id, $fri, $mon, false, null)));
        $this->assertSame('INVALID', $this->code(fn () => $svc->request($mgr, $e, $t->id, $this->monday()->addDays(5)->toDateString(), $this->monday()->addDays(6)->toDateString(), false, null)));   // a weekend only
        $r = $svc->request($mgr, $e, $t->id, $mon, $fri, false, 'Holiday');
        $this->assertSame(5.0, $r->days);
        $this->assertSame('LV-'.str_pad((string) $r->id, 5, '0', STR_PAD_LEFT), $r->number);
        $this->assertSame('INVALID', $this->code(fn () => $svc->request($mgr, $e, $t->id, $mon, $mon, false, null)));    // overlaps
        $this->assertSame('BELOW_ZERO', $this->code(fn () => $svc->request($mgr, $e, $t->id, $this->monday(4)->toDateString(), $this->monday(4)->toDateString(), false, null)));   // all 5 are spoken for
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->act($this->user('viewer'), $r, 'approve')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->act($hr, $r, 'reject', '')));
        $svc->act($hr, $r, 'approve');
        $this->assertSame(0.0, $svc->balance($e->id, $t->id));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($hr, $r, 'approve')));
        $this->assertTrue($svc->onLeave($e->id, $mon));
        $svc->act($mgr, $r, 'cancel', 'Plans changed');
        $this->assertSame(5.0, $svc->balance($e->id, $t->id));
        $this->assertSame(1, LeaveLedger::where('kind', 'reversal')->count());
        $this->assertFalse($svc->onLeave($e->id, $mon));
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->act($mgr, $r, 'cancel', 'again')));
        $n = $svc->request($mgr, $e, $unpaid->id, $mon, $mon, false, null);    // unpaid may go below zero
        $svc->act($hr, $n, 'approve');
        $this->assertSame(-1.0, $svc->balance($e->id, $unpaid->id));
        $half = $svc->request($mgr, $e, $t->id, $this->monday(3)->toDateString(), $this->monday(3)->toDateString(), true, null);
        $this->assertSame(0.5, $half->days);
    }

    public function test_nobody_decides_on_their_own_leave(): void
    {
        [$hr, $mgr, , , $e] = $this->world();
        $svc = app(LeaveService::class);
        $t = $svc->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $svc->grantAnnual($hr, 2027);
        $r = $svc->request($mgr, $e, $t->id, $this->monday()->toDateString(), $this->monday()->toDateString(), false, null);
        $e->update(['user_id' => $hr->id]);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->act($hr, $r, 'approve')));
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->adjust($hr, $e, $t->id, '3', 'Free days')));
        $this->assertSame('requested', $r->refresh()->status);
    }

    // ------------------------------------------------------------------ rota

    private function shift(array $over = []): array
    {
        return $over + ['start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 30];
    }

    public function test_the_rota_blocks_real_conflicts_and_warns_about_the_rest(): void
    {
        [$hr, $mgr, $site, , $e, $title] = $this->world();
        $roster = app(RosterService::class);
        $d = $this->monday()->toDateString();
        $base = $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $d]);
        foreach ([['start_time' => '9', 'end_time' => '17:00'], ['start_time' => '09:00', 'end_time' => '09:00'], ['start_time' => '09:00', 'end_time' => '09:10'], ['break_minutes' => '600'], ['work_date' => '2026-02-30']] as $bad) {
            $this->assertSame('INVALID', $this->code(fn () => $roster->save($mgr, null, $bad + $base)));
        }
        $this->assertSame('FORBIDDEN', $this->code(fn () => $roster->save($mgr, null, ['site_id' => 999] + $base)));
        $a = $roster->save($mgr, null, $base);
        $this->assertSame('draft', $a['shift']->status);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($mgr, null, $this->shift(['start_time' => '16:00', 'end_time' => '22:00', 'site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $d]))));   // overlaps
        $night = $roster->save($mgr, null, $this->shift(['start_time' => '20:00', 'end_time' => '02:00', 'site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $d]));
        $this->assertCount(1, $night['warnings']);     // 3 hours after the day shift: too little rest
        $next = $this->monday()->addDay()->toDateString();
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($mgr, null, $this->shift(['start_time' => '01:00', 'end_time' => '05:00', 'site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $next]))));   // inside the overnight shift
        $roster->addUnavailability($mgr, $e, ['weekday' => 3, 'start_time' => '12:00', 'end_time' => '18:00', 'reason' => 'Classes']);
        $wed = $this->monday()->addDays(2)->toDateString();
        $w = $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $wed]));
        $this->assertStringContainsString('unavailable', $w['warnings'][0]);
        $this->assertSame('INVALID', $this->code(fn () => $roster->addUnavailability($mgr, $e, ['weekday' => 3, 'on_date' => $wed])));
        [$other] = $this->site('BBB');
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($hr, null, $this->shift(['site_id' => $other->id, 'employee_id' => $e->id, 'work_date' => $d]))));   // not assigned there
        $open = $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'work_date' => $this->monday()->addDays(3)->toDateString(), 'job_title_id' => $title->id]));
        $this->assertNull($open['shift']->employee_id);
        $roster->save($mgr, $open['shift'], $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $this->monday()->addDays(3)->toDateString()]));   // fill it
        $leave = app(LeaveService::class);
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $leave->grantAnnual($hr, 2027);
        $fri = $this->monday()->addDays(4)->toDateString();
        $leave->act($hr, $leave->request($mgr, $e, $t->id, $fri, $fri, false, null), 'approve');
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $fri]))));   // on leave
    }

    public function test_weekly_hours_warn_and_published_shifts_need_reasons(): void
    {
        [$hr, $mgr, $site, , $e] = $this->world();
        config(['backoffice.hr.weekly_max_hours' => 10]);
        $roster = app(RosterService::class);
        $mon = $this->monday();
        $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $mon->toDateString()]));
        $r = $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $mon->copy()->addDay()->toDateString()]));
        $this->assertStringContainsString('hours that week', collect($r['warnings'])->implode(' '));
        $this->assertSame(2, $roster->publish($mgr, $site->id, $mon->toDateString(), $mon->copy()->addDays(6)->toDateString()));
        $s = RotaShift::first();
        $this->assertSame('published', $s->status);
        $this->assertSame('INVALID', $this->code(fn () => $roster->save($mgr, $s, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $s->work_date->format('Y-m-d'), 'start_time' => '10:00']))));
        $roster->save($mgr, $s, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $s->work_date->format('Y-m-d'), 'start_time' => '10:00', 'reason' => 'Opening later']));
        $this->assertSame('INVALID', $this->code(fn () => $roster->delete($mgr, $s, '')));
        $roster->delete($mgr, $s, 'Not needed');
        $this->assertSame(1, RotaShift::count());
        $this->assertSame('FORBIDDEN', $this->code(fn () => $roster->save($this->user('viewer'), null, $this->shift(['site_id' => $site->id, 'work_date' => $mon->toDateString()]))));
    }

    public function test_publish_rechecks_and_copy_week_skips_blocked_shifts(): void
    {
        [$hr, $mgr, $site, , $e] = $this->world();
        $roster = app(RosterService::class);
        $mon = $this->monday();
        $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $mon->toDateString()]));
        $roster->save($mgr, null, $this->shift(['site_id' => $site->id, 'work_date' => $mon->copy()->addDay()->toDateString()]));
        $next = $mon->copy()->addWeek();
        $leave = app(LeaveService::class);
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $leave->grantAnnual($hr, 2027);
        $leave->act($hr, $leave->request($mgr, $e, $t->id, $next->toDateString(), $next->toDateString(), false, null), 'approve');
        $res = $roster->copyWeek($mgr, $site->id, $mon->toDateString(), $next->toDateString());
        $this->assertSame(1, $res['copied']);          // the open shift copies; the leave day is skipped
        $this->assertCount(1, $res['skipped']);
        $this->assertSame(0, $roster->copyWeek($mgr, $site->id, $mon->toDateString(), $next->toDateString())['copied']);   // copying twice adds nothing
        $this->assertSame('INVALID', $this->code(fn () => $roster->copyWeek($mgr, $site->id, $mon->copy()->addDay()->toDateString(), $next->toDateString())));
        $this->assertSame(2, $roster->publish($mgr, $site->id, $mon->toDateString(), $mon->copy()->addDays(6)->toDateString()));
    }

    // ------------------------------------------------------------------ attendance

    private function send(string $token, array $events)
    {
        return $this->postJson('/api/v1/sync/events', ['terminal' => 'T1', 'events' => $events], $this->bearer($token));
    }

    private function clock(string $type, string $session, string $code, $at): array
    {
        return ['event_id' => $type.':'.$session.':'.$at->timestamp, 'type' => $type, 'occurred_at' => $at->toIso8601String(), 'payload' => ['session_id' => $session, 'employee_code' => $code, 'at' => $at->toIso8601String()]];
    }

    public function test_clock_events_build_attendance_in_any_order_and_unknown_codes_are_ignored(): void
    {
        [$hr, $mgr, $site, $token, $e] = $this->world();
        $in = now()->subDays(3)->startOfDay()->addHours(6);
        $out = $in->copy()->addHours(9);
        $r = $this->send($token, [$this->clock('attendance.clock_out', 'S1', $e->number, $out), $this->clock('attendance.clock_in', 'S1', $e->number, $in), $this->clock('attendance.clock_in', 'S9', 'EMP-99999', $in)])->assertOk();
        $this->assertCount(3, $r->json('accepted'));
        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertEquals($in->timestamp, $rec->clock_in_at->timestamp);
        $this->assertEquals($out->timestamp, $rec->clock_out_at->timestamp);
        $this->send($token, [$this->clock('attendance.clock_in', 'S1', $e->number, $in)])->assertOk()->assertJsonPath('duplicates.0', 'attendance.clock_in:S1:'.$in->timestamp);
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame('ignored', PosEvent::where('event_id', 'attendance.clock_in:S9:'.$in->timestamp)->value('status'));
        $this->send($token, [['event_id' => 'bad', 'type' => 'attendance.clock_in', 'occurred_at' => now()->toIso8601String(), 'payload' => ['session_id' => 'S2']]])->assertOk()->assertJsonPath('rejected.0.event_id', 'bad');
    }

    public function test_the_way_of_clocking_is_kept_and_lateness_is_judged_against_the_published_rota(): void
    {
        [$hr, $mgr, $site, $token, $e] = $this->world();
        $in = now()->subDays(3)->startOfDay()->addHours(6);               // 09:00 site time
        $ev = $this->clock('attendance.clock_in', 'S1', $e->number, $in);
        $ev['payload']['source'] = 'ZKTECO';
        $out = $this->clock('attendance.clock_out', 'S1', $e->number, $in->copy()->addHours(8));
        $this->send($token, [$ev, $out])->assertOk();
        $rec = AttendanceRecord::firstOrFail();
        $this->assertSame('ZKTECO', $rec->in_source);
        $this->assertSame('PIN', $rec->out_source);                       // a missing source means the POS PIN
        $this->assertSame('Fingerprint reader', TimekeepingService::sourceLabel($rec->in_source));
        $svc = app(TimekeepingService::class);
        $this->assertSame([], $svc->punctuality([$rec]));                  // no shift, nothing to compare
        RotaShift::create(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $in->copy()->setTimezone('Africa/Nairobi')->toDateString(), 'start_time' => '08:30', 'end_time' => '17:00', 'break_minutes' => 0, 'status' => 'draft']);
        $this->assertSame([], $svc->punctuality([$rec]));                  // a draft rota does not count
        RotaShift::query()->update(['status' => 'published']);
        $this->assertSame([$rec->id => ['start' => '08:30', 'end' => '17:00', 'late' => 30]], $svc->punctuality([$rec]));
    }

    public function test_corrections_keep_the_original_and_respect_locks_and_self(): void
    {
        [$hr, $mgr, $site, $token, $e] = $this->world();
        $svc = app(TimekeepingService::class);
        $in = now()->subDays(3)->startOfDay()->addHours(6);
        $this->send($token, [$this->clock('attendance.clock_in', 'S1', $e->number, $in)]);
        $rec = AttendanceRecord::firstOrFail();
        $this->assertCount(1, $svc->missedPunches($hr));          // a clock-in with no clock-out for days
        $local = $in->copy()->setTimezone('Africa/Nairobi')->toDateString();
        $this->assertSame('INVALID', $this->code(fn () => $svc->correct($mgr, $rec, 'set_out', $local.' 18:00', '')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->correct($mgr, $rec, 'set_out', $local.' 08:00', 'Forgot')));   // before the clock-in (09:00 site time)
        $this->assertSame('INVALID', $this->code(fn () => $svc->correct($mgr, $rec, 'set_out', 'yesterday', 'Forgot')));
        $svc->correct($mgr, $rec, 'set_out', $local.' 18:00', 'Forgot to clock out');
        $rec->refresh();
        $this->assertTrue($rec->is_corrected);
        $this->assertNull($rec->orig_out_at);
        $this->assertSame(9.0, $rec->clock_in_at->diffInMinutes($rec->clock_out_at) / 60);
        $this->assertCount(0, $svc->missedPunches($hr));
        $this->assertDatabaseHas('attendance_corrections', ['attendance_record_id' => $rec->id, 'action' => 'set_out', 'reason' => 'Forgot to clock out']);
        $this->send($token, [$this->clock('attendance.clock_out', 'S1', $e->number, $in->copy()->addHours(3))]);   // a late clock event cannot undo a correction
        $this->assertSame(9.0, $rec->refresh()->clock_in_at->diffInMinutes($rec->clock_out_at) / 60);
        Setting::put('attendance_locked_until', $local);
        $this->assertSame('LOCKED', $this->code(fn () => $svc->correct($mgr, $rec, 'void', null, 'Mistake')));
        Setting::put('attendance_locked_until', null);
        $e->update(['user_id' => $mgr->id]);
        $this->assertSame('SELF_APPROVAL', $this->code(fn () => $svc->correct($mgr, $rec, 'void', null, 'Mine')));
        $e->update(['user_id' => null]);
        $this->assertSame('FORBIDDEN', $this->code(fn () => $svc->correct($this->user('viewer'), $rec, 'void', null, 'No')));
        $svc->correct($mgr, $rec, 'void', null, 'Duplicate day');
        $this->assertSame('BAD_STATE', $this->code(fn () => $svc->correct($mgr, $rec, 'void', null, 'Again')));
        $this->assertCount(0, $svc->records($hr, now()->subDays(10)->toDateString(), now()->toDateString()));
    }

    public function test_a_missed_punch_can_be_added_but_not_over_another_record(): void
    {
        [$hr, $mgr, $site, , $e] = $this->world();
        $svc = app(TimekeepingService::class);
        $d = now()->subDays(2)->toDateString();
        $r = $svc->add($mgr, $e, $site->id, "$d 09:00", "$d 17:00", 'Forgot both punches');
        $this->assertSame('manual', $r->source);
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($mgr, $e, $site->id, "$d 16:00", "$d 20:00", 'Overlap')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($mgr, $e, $site->id, "$d 09:00", "$d 08:00", 'Backwards')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($mgr, $e, $site->id, now()->addDay()->toDateString().' 09:00', now()->addDay()->toDateString().' 17:00', 'Future')));
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($mgr, $e, $site->id, "$d 21:00", "$d 22:00", '')));
        [$other] = $this->site('BBB');
        $this->assertSame('INVALID', $this->code(fn () => $svc->add($hr, $e, $other->id, "$d 09:00", "$d 17:00", 'Wrong site')));
    }

    public function test_timesheet_flags_overtime_no_shows_and_exports_csv_and_labour_uses_sales(): void
    {
        [$hr, $mgr, $site, $token, $e] = $this->world();
        config(['backoffice.hr.weekly_max_hours' => 10]);
        $svc = app(TimekeepingService::class);
        $d = now()->subDays(2)->toDateString();
        $svc->add($mgr, $e, $site->id, "$d 08:00", "$d 20:00", '12 hour day');     // 12 hours, limit 10
        RotaShift::create(['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => now()->subDay()->toDateString(), 'start_time' => '09:00', 'end_time' => '17:00', 'break_minutes' => 60, 'status' => 'published']);   // nobody came
        $rows = $svc->timesheet($hr, now()->subDays(6)->toDateString(), now()->toDateString());
        $this->assertCount(1, $rows);
        $this->assertSame(12.0, $rows[0]['hours']);
        $this->assertSame(7.0, $rows[0]['scheduled_hours']);
        $this->assertSame(1, $rows[0]['no_shows']);
        $this->assertGreaterThan(0, $rows[0]['overtime_hours']);
        $csv = $svc->csv($rows);
        $this->assertStringContainsString($e->number, $csv);
        $this->assertStringStartsWith('employee_number,name', $csv);
        $closed = now()->subDays(2)->startOfDay()->addHours(10);   // 13:00 site time on $d
        $this->send($token, [['event_id' => 'order.closed:1', 'type' => 'order.closed', 'occurred_at' => $closed->toIso8601String(), 'payload' => ['order_id' => 1, 'closed_at' => $closed->toIso8601String(), 'total_cents' => 120000]]])->assertOk();
        $lab = $svc->labour($hr, $d, $d);
        $this->assertCount(1, $lab);
        $this->assertSame(120000, $lab[0]['sales_cents']);
        $this->assertSame(10000, $lab[0]['per_hour_cents']);
    }

    public function test_the_screens_work(): void
    {
        [$hr, $mgr, $site, , $e] = $this->world();
        $leave = app(LeaveService::class);
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $leave->grantAnnual($hr, 2027);
        $this->actingAs($hr);
        $this->get(route('leave.index'))->assertOk()->assertSee('Leave types');
        $this->get(route('leave.new'))->assertOk();
        $m = $this->monday()->toDateString();
        $this->post(route('leave.create'), ['employee_id' => $e->id, 'leave_type_id' => $t->id, 'starts_on' => $m, 'ends_on' => ''])->assertRedirect();
        $req = LeaveRequest::firstOrFail();
        $this->post(route('leave.act', [$req, 'approve']))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('leave.balances', $e))->assertOk()->assertSee('Annual');
        $this->post(route('leave.adjust', $e), ['leave_type_id' => $t->id, 'days' => '1', 'reason' => ''])->assertSessionHasErrors('form');
        $this->post(route('roster.shift.create'), ['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $this->monday(3)->toDateString(), 'start_time' => '09:00', 'end_time' => '17:00'])->assertRedirect()->assertSessionHas('ok');
        $this->get(route('roster.week', ['site' => $site->id, 'week' => $this->monday(3)->toDateString()]))->assertOk()->assertSee('09:00');
        $this->post(route('roster.publish'), ['site_id' => $site->id, 'from' => $this->monday(3)->toDateString(), 'to' => $this->monday(3)->addDays(6)->toDateString()])->assertRedirect();
        $this->get(route('time.attendance'))->assertOk();
        $this->get(route('time.timesheet'))->assertOk();
        $this->assertStringContainsString('text/csv', $this->get(route('time.timesheet', ['csv' => 1]))->assertOk()->headers->get('Content-Type'));
        $this->get(route('time.labour'))->assertOk();
        $this->actingAs($this->user('viewer'))->get(route('roster.week'))->assertForbidden();
    }

    public function test_people_screens_render_in_every_view(): void
    {
        [$hr, $mgr, $site, , $e] = $this->world();
        $leave = app(LeaveService::class);
        $t = $leave->saveType($hr, null, ['code' => 'ANNUAL', 'name' => 'Annual', 'annual_days' => 5]);
        $leave->grantAnnual($hr, 2027);
        $this->actingAs($hr);
        $m = $this->monday()->toDateString();
        $this->post(route('leave.create'), ['employee_id' => $e->id, 'leave_type_id' => $t->id, 'starts_on' => $m, 'ends_on' => ''])->assertRedirect();
        foreach (['month', 'week', 'day'] as $v) {
            $this->get(route('leave.calendar', ['view' => $v, 'd' => $m]))->assertOk()->assertSee('Leave calendar')->assertSee('Filters');
        }
        $this->get(route('leave.calendar', ['m' => substr($m, 0, 7)]))->assertOk();
        $this->get(route('leave.calendar', ['view' => 'bogus', 'd' => 'nonsense']))->assertOk();
        $this->post(route('roster.shift.create'), ['site_id' => $site->id, 'employee_id' => $e->id, 'work_date' => $m, 'start_time' => '09:00', 'end_time' => '17:00'])->assertRedirect();
        $this->get(route('roster.week', ['site' => $site->id, 'week' => $m]))->assertOk()->assertSee('09:00')->assertSee('Staffed')->assertSee('Add shift');
        $this->get(route('time.attendance'))->assertOk()->assertSee('Time attendance')->assertSee('Missed punches');
        $this->get(route('time.timesheet'))->assertOk()->assertSee('Hours worked');
        $this->actingAs($mgr);
    }
}
