<?php

namespace App\Services;

use App\Models\AttendanceCorrection;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Attendance from POS clock-in and clock-out events, manager corrections, and timesheets.
 *
 * The POS sends clock events keyed by its attendance session; they may arrive in any order and more than once. A record keeps the times the
 * clock gave (orig_*) even after a manager corrects them, and every correction is an append-only row with a reason. Hand-entered records (a missed
 * punch) are marked as such. A date on or before the "attendance locked until" setting (set when a pay period closes) cannot be changed. Hours are
 * clock-out minus clock-in; the POS records no breaks, so unpaid breaks are not deducted here.
 */
class TimekeepingService
{
    public function __construct(private readonly HrService $hr) {}

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function need(User $u, string $perm): void
    {
        if (! $u->allows($perm)) {
            throw new ApiError('You are not allowed to do that.', 'FORBIDDEN', 403);
        }
    }

    // ------------------------------------------------------------ from the POS

    /** Apply a clock event. False when no employee carries that code (the event is kept but nothing is projected). */
    public function fromPos(Site $site, string $type, array $p, Carbon $at): bool
    {
        $e = Employee::where('number', (string) ($p['employee_code'] ?? ''))->first();
        $ref = (string) ($p['session_id'] ?? '');
        if (! $e || $ref === '' || mb_strlen($ref) > 60) {
            return false;
        }
        $r = AttendanceRecord::firstOrNew(['site_id' => $site->id, 'source_ref' => $ref]);
        $r->employee_id = $r->employee_id ?: $e->id;
        $r->source = 'pos';
        $via = strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9_]/', '', (string) ($p['source'] ?? 'PIN')), 0, 20)) ?: 'PIN';
        if ($type === 'attendance.clock_in') {
            if (! $r->is_corrected && (! $r->clock_in_at || $at->lt($r->clock_in_at))) {
                $r->clock_in_at = $at;
                $r->in_source = $via;
            }
            $r->orig_in_at = $r->orig_in_at && $r->orig_in_at->lt($at) ? $r->orig_in_at : $at;
        } else {
            if (! $r->is_corrected && (! $r->clock_out_at || $at->gt($r->clock_out_at))) {
                $r->clock_out_at = $at;
                $r->out_source = $via;
            }
            $r->orig_out_at = $r->orig_out_at && $r->orig_out_at->gt($at) ? $r->orig_out_at : $at;
        }
        $r->save();

        return true;
    }

    /** How each way of clocking is shown to HR. */
    public static function sourceLabel(?string $s): string
    {
        return match (strtoupper((string) $s)) {
            'ZKTECO', 'BIOMETRIC' => 'Fingerprint reader',
            'PIN', '' => 'POS PIN',
            default => ucfirst(strtolower((string) $s)),
        };
    }

    /**
     * Punctuality of each record against the published rota: the shift's start (site time) and minutes late, or null with no shift to compare to.
     * Early is 0. A record is judged against the employee's published shift at that site on that site-local date.
     *
     * @param  iterable<AttendanceRecord>  $rows
     * @return array<int, array{start: string, late: int}> keyed by record id
     */
    public function punctuality(iterable $rows): array
    {
        $rows = collect($rows)->filter(fn ($r) => $r->clock_in_at && ! $r->voided_at && $r->employee_id);
        if ($rows->isEmpty()) {
            return [];
        }
        $tz = Site::pluck('timezone', 'id');
        $dates = $rows->map(fn ($r) => $r->clock_in_at->copy()->setTimezone($tz[$r->site_id] ?: 'UTC')->toDateString());
        $shifts = RotaShift::where('status', 'published')->whereNotNull('employee_id')->whereBetween('work_date', [$dates->min(), $dates->max()])
            ->whereIn('employee_id', $rows->pluck('employee_id')->unique())->orderBy('start_time')->get()
            ->groupBy(fn ($s) => $s->employee_id.'|'.$s->site_id.'|'.$s->work_date->format('Y-m-d'));
        $out = [];
        foreach ($rows as $r) {
            $z = $tz[$r->site_id] ?: 'UTC';
            $d = $r->clock_in_at->copy()->setTimezone($z)->toDateString();
            $sh = ($shifts[$r->employee_id.'|'.$r->site_id.'|'.$d] ?? collect())->first();
            if (! $sh) {
                continue;
            }
            $start = Carbon::parse($d.' '.$sh->start_time, $z);
            $out[$r->id] = ['start' => $sh->start_time, 'end' => $sh->end_time, 'late' => max(0, (int) $start->diffInMinutes($r->clock_in_at, false))];
        }

        return $out;
    }

    // ------------------------------------------------------------ corrections

    private function localDate(AttendanceRecord|Carbon $x, Site $site): string
    {
        $t = $x instanceof AttendanceRecord ? ($x->clock_in_at ?? $x->clock_out_at) : $x;

        return $t->copy()->setTimezone($site->timezone ?: 'UTC')->toDateString();
    }

    private function unlocked(string $date): void
    {
        $lock = Setting::get('attendance_locked_until');
        if ($lock && $date <= $lock) {
            throw new ApiError("Attendance up to $lock is locked (its pay period is closed).", 'LOCKED', 409);
        }
    }

    private function when(string $v, Site $site, string $field): Carbon
    {
        try {
            if (! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}$/', trim($v))) {
                throw new \InvalidArgumentException;
            }

            return Carbon::parse(trim($v), $site->timezone ?: 'UTC')->utc();
        } catch (\Throwable) {
            $this->fail($field, 'Enter the date and time like 2026-12-31 18:30 (site time).');
        }
    }

    private function guardRecord(User $by, AttendanceRecord $r): array
    {
        $site = Site::findOrFail($r->site_id);
        if (! $by->canSeeSite($site->id)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        $e = Employee::findOrFail($r->employee_id);
        if ($e->user_id && $e->user_id === $by->id) {
            throw new ApiError('You cannot change your own attendance.', 'SELF_APPROVAL', 403);
        }

        return [$site, $e];
    }

    public function correct(User $by, AttendanceRecord $r, string $action, ?string $value, string $reason): AttendanceRecord
    {
        $this->need($by, 'hr.manage');
        if (! in_array($action, ['set_in', 'set_out', 'void'], true)) {
            $this->fail('action', 'Unknown correction.');
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason for the correction.');
        }

        return DB::transaction(function () use ($by, $r, $action, $value, $reason) {
            $r = AttendanceRecord::lockForUpdate()->findOrFail($r->id);
            [$site] = $this->guardRecord($by, $r);
            if ($r->voided_at) {
                throw new ApiError('That record is void.', 'BAD_STATE', 409);
            }
            $this->unlocked($this->localDate($r, $site));
            $before = null;
            $after = null;
            if ($action === 'void') {
                $before = $r->clock_in_at;
                $r->voided_at = now();
            } else {
                $t = $this->when((string) $value, $site, 'value');
                $this->unlocked($this->localDate($t, $site));
                if ($action === 'set_in') {
                    if ($r->clock_out_at && ($t->gte($r->clock_out_at) || $t->diffInMinutes($r->clock_out_at) > 1440)) {
                        $this->fail('value', 'The clock-in must be before the clock-out and within 24 hours of it.');
                    }
                    [$before, $r->clock_in_at] = [$r->clock_in_at, $t];
                } else {
                    if (! $r->clock_in_at || $t->lte($r->clock_in_at) || $t->diffInMinutes($r->clock_in_at) > 1440) {
                        $this->fail('value', 'The clock-out must be after the clock-in and within 24 hours of it.');
                    }
                    [$before, $r->clock_out_at] = [$r->clock_out_at, $t];
                }
                $after = $t;
                $r->is_corrected = true;
            }
            $r->save();
            AttendanceCorrection::create(['attendance_record_id' => $r->id, 'action' => $action, 'before_at' => $before, 'after_at' => $after, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
            Audit::record('attendance.'.$action, 'attendance_record', $r->id, ['at' => $before?->toIso8601String()], ['at' => $after?->toIso8601String()], $reason, $r->site_id);

            return $r;
        });
    }

    /** A missed punch entered by hand. */
    public function add(User $by, Employee $e, int $siteId, string $in, string $out, string $reason): AttendanceRecord
    {
        $this->need($by, 'hr.manage');
        $site = Site::find($siteId);
        if (! $site || ! $by->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Give a reason.');
        }
        $a = $this->when($in, $site, 'clock_in');
        $b = $this->when($out, $site, 'clock_out');
        if ($b->lte($a) || $a->diffInMinutes($b) > 1440) {
            $this->fail('clock_out', 'The clock-out must be after the clock-in and within 24 hours.');
        }
        if ($b->gt(now())) {
            $this->fail('clock_out', 'That time has not happened yet.');
        }

        return DB::transaction(function () use ($by, $e, $site, $a, $b, $reason) {
            $e = Employee::lockForUpdate()->findOrFail($e->id);
            if (! $this->hr->canSee($by, $e)) {
                throw new ApiError('That employee is not available to you.', 'FORBIDDEN', 403);
            }
            if ($e->user_id && $e->user_id === $by->id) {
                throw new ApiError('You cannot change your own attendance.', 'SELF_APPROVAL', 403);
            }
            $d = $this->localDate($a, $site);
            $this->unlocked($d);
            if (! EmployeeAssignment::where('employee_id', $e->id)->where('site_id', $site->id)->where('starts_on', '<=', $d)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $d))->exists()) {
                $this->fail('site_id', 'The employee is not assigned to that site on that date.');
            }
            if (AttendanceRecord::where('employee_id', $e->id)->whereNull('voided_at')->where('clock_in_at', '<', $b)->where(fn ($q) => $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $a))->exists()) {
                $this->fail('clock_in', 'That overlaps another attendance record of this person.');
            }
            $r = AttendanceRecord::create(['employee_id' => $e->id, 'site_id' => $site->id, 'source' => 'manual', 'clock_in_at' => $a, 'clock_out_at' => $b, 'is_corrected' => true]);
            AttendanceCorrection::create(['attendance_record_id' => $r->id, 'action' => 'add', 'before_at' => null, 'after_at' => $a, 'reason' => mb_substr(trim($reason), 0, 255), 'user_id' => $by->id]);
            Audit::record('attendance.add', 'attendance_record', $r->id, null, ['employee' => $e->id, 'in' => $a->toIso8601String(), 'out' => $b->toIso8601String()], $reason, $site->id);

            return $r;
        });
    }

    // ------------------------------------------------------------ reading

    private function visible(User $u)
    {
        $q = AttendanceRecord::query()->whereIn('employee_id', $this->hr->scope($u)->select('employees.id'));
        if (($ids = $u->siteIds()) !== null) {
            $q->whereIn('site_id', $ids);
        }

        return $q;
    }

    /** Records in a site-local date range (inclusive), newest first. */
    public function records(User $u, string $from, string $to, ?int $siteId = null, ?int $employeeId = null)
    {
        $q = $this->visible($u)->whereNull('voided_at')->orderByDesc('clock_in_at');
        $siteId && $q->where('site_id', $siteId);
        $employeeId && $q->where('employee_id', $employeeId);
        $lo = Carbon::parse($from, 'UTC')->subDay()->startOfDay();
        $hi = Carbon::parse($to, 'UTC')->addDay()->endOfDay();
        $sites = Site::pluck('timezone', 'id');
        $q->where(fn ($w) => $w->whereBetween('clock_in_at', [$lo, $hi])->orWhere(fn ($x) => $x->whereNull('clock_in_at')->whereBetween('clock_out_at', [$lo, $hi])));

        return $q->get()->filter(function ($r) use ($from, $to, $sites) {
            $d = ($r->clock_in_at ?? $r->clock_out_at)->copy()->setTimezone($sites[$r->site_id] ?: 'UTC')->toDateString();

            return $d >= $from && $d <= $to;
        })->values();
    }

    /** Clock-ins with no clock-out for too long, and clock-outs with no clock-in: someone must correct them. */
    public function missedPunches(User $u)
    {
        $cut = now()->subHours((int) config('backoffice.hr.max_shift_hours', 16));

        return $this->visible($u)->whereNull('voided_at')->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('clock_out_at')->where('clock_in_at', '<', $cut))->orWhereNull('clock_in_at'))->orderBy('clock_in_at')->get();
    }

    /**
     * Hours per person over a site-local date range. Weeks are Monday to Sunday inside the range; hours above the weekly limit are flagged as overtime.
     *
     * @return list<array<string, mixed>>
     */
    public function timesheet(User $u, string $from, string $to, ?int $siteId = null): array
    {
        $tz = Site::pluck('timezone', 'id');
        $limit = (float) config('backoffice.hr.weekly_max_hours', 48);
        $rows = [];
        $names = Employee::pluck('display_name', 'id');
        $nums = Employee::pluck('number', 'id');
        foreach ($this->records($u, $from, $to, $siteId) as $r) {
            $row = &$rows[$r->employee_id];
            $row ??= ['employee_id' => $r->employee_id, 'number' => $nums[$r->employee_id] ?? '', 'name' => $names[$r->employee_id] ?? '', 'hours' => 0.0, 'overtime_hours' => 0.0, 'open' => 0, 'scheduled_hours' => 0.0, 'no_shows' => 0, 'weeks' => []];
            if (! $r->clock_in_at || ! $r->clock_out_at) {
                $row['open']++;
                unset($row);
                continue;
            }
            $mins = $r->clock_in_at->diffInMinutes($r->clock_out_at);
            $day = $r->clock_in_at->copy()->setTimezone($tz[$r->site_id] ?: 'UTC');
            $wk = $day->copy()->startOfWeek()->toDateString();
            $row['weeks'][$wk] = ($row['weeks'][$wk] ?? 0) + $mins;
            $row['hours'] += $mins / 60;
            unset($row);
        }
        $shifts = RotaShift::where('status', 'published')->whereNotNull('employee_id')->whereBetween('work_date', [$from, $to])->whereIn('employee_id', $this->hr->scope($u)->select('employees.id'))
            ->when($siteId, fn ($q) => $q->where('site_id', $siteId))->get();
        $today = now()->toDateString();
        foreach ($shifts as $s) {
            $row = &$rows[$s->employee_id];
            $row ??= ['employee_id' => $s->employee_id, 'number' => $nums[$s->employee_id] ?? '', 'name' => $names[$s->employee_id] ?? '', 'hours' => 0.0, 'overtime_hours' => 0.0, 'open' => 0, 'scheduled_hours' => 0.0, 'no_shows' => 0, 'weeks' => []];
            $row['scheduled_hours'] += max(0, RosterService::minutes($s->start_time, $s->end_time) - $s->break_minutes) / 60;
            $d = $s->work_date->format('Y-m-d');
            if ($d < $today) {
                $had = $this->visible($u)->whereNull('voided_at')->where('employee_id', $s->employee_id)->where('site_id', $s->site_id)->get()->contains(
                    fn ($r) => ($r->clock_in_at ?? $r->clock_out_at)->copy()->setTimezone($tz[$r->site_id] ?: 'UTC')->toDateString() === $d);
                $had || $row['no_shows']++;
            }
            unset($row);
        }
        foreach ($rows as &$row) {
            foreach ($row['weeks'] as $mins) {
                $row['overtime_hours'] += max(0, $mins / 60 - $limit);
            }
            $row['hours'] = round($row['hours'], 2);
            $row['overtime_hours'] = round($row['overtime_hours'], 2);
            $row['scheduled_hours'] = round($row['scheduled_hours'], 2);
            unset($row['weeks']);
        }
        unset($row);
        usort($rows, fn ($a, $b) => strcmp($a['name'], $b['name']));

        return array_values($rows);
    }

    public function csv(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['employee_number', 'name', 'hours_worked', 'overtime_hours', 'scheduled_hours', 'no_shows', 'open_records']);
        foreach ($rows as $r) {
            fputcsv($out, [$r['number'], $r['name'], $r['hours'], $r['overtime_hours'], $r['scheduled_hours'], $r['no_shows'], $r['open']]);
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Sales against hours worked, per site and day.
     *
     * @return list<array<string, mixed>>
     */
    public function labour(User $u, string $from, string $to, ?int $siteId = null): array
    {
        $tz = Site::pluck('timezone', 'id');
        $out = [];
        foreach ($this->records($u, $from, $to, $siteId) as $r) {
            if (! $r->clock_in_at || ! $r->clock_out_at) {
                continue;
            }
            $d = $r->clock_in_at->copy()->setTimezone($tz[$r->site_id] ?: 'UTC')->toDateString();
            $k = $r->site_id.'|'.$d;
            $out[$k] ??= ['site_id' => $r->site_id, 'date' => $d, 'hours' => 0.0, 'sales_cents' => 0, 'per_hour_cents' => null];
            $out[$k]['hours'] += $r->clock_in_at->diffInMinutes($r->clock_out_at) / 60;
        }
        $sales = Sale::where('status', 'closed')->whereBetween('business_date', [$from, $to])->when($siteId, fn ($q) => $q->where('site_id', $siteId))
            ->when($u->siteIds() !== null, fn ($q) => $q->whereIn('site_id', $u->siteIds()))->selectRaw('site_id, business_date, sum(total_cents) s')->groupBy('site_id', 'business_date')->get();
        foreach ($sales as $s) {
            $k = $s->site_id.'|'.Carbon::parse($s->business_date)->toDateString();
            $out[$k] ??= ['site_id' => $s->site_id, 'date' => Carbon::parse($s->business_date)->toDateString(), 'hours' => 0.0, 'sales_cents' => 0, 'per_hour_cents' => null];
            $out[$k]['sales_cents'] = (int) $s->s;
        }
        foreach ($out as &$o) {
            $o['hours'] = round($o['hours'], 2);
            $o['per_hour_cents'] = $o['hours'] > 0 ? (int) round($o['sales_cents'] / $o['hours']) : null;
        }
        unset($o);
        ksort($out);

        return array_values($out);
    }
}
