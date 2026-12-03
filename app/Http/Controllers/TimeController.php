<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\Site;
use App\Services\HrService;
use App\Services\TimekeepingService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Attendance, corrections, timesheets and labour against sales. */
class TimeController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly TimekeepingService $svc, private readonly HrService $hr) {}

    private function range(Request $r): array
    {
        $ok = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4));
        $to = $ok($r->input('to')) ? $r->input('to') : now()->toDateString();
        $from = $ok($r->input('from')) ? $r->input('from') : Carbon::parse($to)->subDays(6)->toDateString();
        if ($from > $to || Carbon::parse($from)->diffInDays($to) > 92) {
            $from = Carbon::parse($to)->subDays(6)->toDateString();
        }

        return [$from, $to];
    }

    public function attendance(Request $r)
    {
        $u = $r->user();
        [$from, $to] = $this->range($r);
        $site = $r->filled('site') ? (int) $r->input('site') : null;
        $emp = $r->filled('employee') ? (int) $r->input('employee') : null;
        $rows = $this->svc->records($u, $from, $to, $site, $emp);

        return view('time.attendance', ['rows' => $rows->take(300), 'punct' => $this->svc->punctuality($rows->take(300)), 'grace' => (int) config('backoffice.hr.late_grace_minutes', 10), 'from' => $from, 'to' => $to, 'f' => ['site' => $site, 'employee' => $emp], 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'tz' => Site::pluck('timezone', 'id'), 'siteNames' => Site::pluck('name', 'id'),
            'people' => $this->hr->scope($u)->orderBy('display_name')->get(), 'names' => Employee::pluck('display_name', 'id'), 'missed' => $this->svc->missedPunches($u), 'fixes' => AttendanceCorrection::whereIn('attendance_record_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('attendance_record_id'), 'u' => $u]);
    }

    public function correct(Request $r, AttendanceRecord $record)
    {
        return $this->guard(function () use ($r, $record) {
            $this->svc->correct($r->user(), $record, (string) $r->input('action'), $r->input('value'), (string) $r->input('reason'));

            return back()->with('ok', 'Correction saved.');
        });
    }

    public function add(Request $r)
    {
        return $this->guard(function () use ($r) {
            $this->svc->add($r->user(), Employee::findOrFail((int) $r->input('employee_id')), (int) $r->input('site_id'), (string) $r->input('clock_in'), (string) $r->input('clock_out'), (string) $r->input('reason'));

            return back()->with('ok', 'Attendance added.');
        });
    }

    public function timesheet(Request $r)
    {
        $u = $r->user();
        [$from, $to] = $this->range($r);
        $site = $r->filled('site') ? (int) $r->input('site') : null;
        $rows = $this->svc->timesheet($u, $from, $to, $site);
        if ($r->boolean('csv')) {
            \App\Services\Audit::record('timesheet.export', 'timesheet', "$from..$to", null, ['rows' => count($rows)]);

            return response($this->svc->csv($rows), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => "attachment; filename=\"timesheet-$from-$to.csv\""]);
        }

        return view('time.timesheet', ['rows' => $rows, 'from' => $from, 'to' => $to, 'site' => $site, 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'limit' => config('backoffice.hr.weekly_max_hours')]);
    }

    public function labour(Request $r)
    {
        $u = $r->user();
        [$from, $to] = $this->range($r);
        $site = $r->filled('site') ? (int) $r->input('site') : null;

        return view('time.labour', ['rows' => $this->svc->labour($u, $from, $to, $site), 'from' => $from, 'to' => $to, 'site' => $site, 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'siteNames' => Site::pluck('name', 'id'), 'cur' => Site::visibleTo($u)->value('currency')]);
    }
}
