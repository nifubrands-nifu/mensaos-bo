<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeUnavailability;
use App\Models\JobTitle;
use App\Models\RotaShift;
use App\Models\Site;
use App\Models\User;
use App\Support\ApiError;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The rota: shifts per site and day (in the site's own clock), open shifts to fill, availability, and conflict checks.
 *
 * Blocking conflicts (the shift is refused): the person is not active, is not assigned to the site that day, is on approved leave, or already
 * has an overlapping shift (overnight shifts included). Warnings (shown, not refused): the person said they are unavailable, the week goes above
 * the configured hours, or there is too little rest since the last shift. A draft can be edited freely; a published shift needs a reason to change
 * or delete. Publishing re-checks every shift so nothing blocked goes out.
 */
class RosterService
{
    public function __construct(private readonly HrService $hr, private readonly LeaveService $leave) {}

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

    private function site(User $by, int $siteId): Site
    {
        $s = Site::find($siteId);
        if (! $s || ! $by->canSeeSite($siteId)) {
            throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
        }

        return $s;
    }

    private function date(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || ! checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            $this->fail($field, 'Dates look like 2026-12-31.');
        }

        return $v;
    }

    private function time(mixed $v, string $field): string
    {
        $v = trim((string) $v);
        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) {
            $this->fail($field, 'Times look like 18:30.');
        }

        return $v;
    }

    /** Minutes from start to end; an end at or before the start runs past midnight. */
    public static function minutes(string $start, string $end): int
    {
        $s = (int) substr($start, 0, 2) * 60 + (int) substr($start, 3, 2);
        $e = (int) substr($end, 0, 2) * 60 + (int) substr($end, 3, 2);

        return $e > $s ? $e - $s : $e + 1440 - $s;
    }

    /** @return array{0: int, 1: int} absolute minutes (site clock) */
    private function span(string $date, string $start, string $end): array
    {
        $a = intdiv(Carbon::parse("$date $start", 'UTC')->timestamp, 60);

        return [$a, $a + self::minutes($start, $end)];
    }

    /**
     * @param  array{site_id: int, employee_id: ?int, work_date: string, start_time: string, end_time: string, break_minutes: int}  $c
     * @return list<array{level: string, message: string}>
     */
    public function conflicts(array $c, ?int $ignoreId = null): array
    {
        $out = [];
        $eid = $c['employee_id'] ?? null;
        if (! $eid) {
            return $out;
        }
        $e = Employee::find($eid);
        $block = function (string $m) use (&$out) {
            $out[] = ['level' => 'block', 'message' => $m];
        };
        $warn = function (string $m) use (&$out) {
            $out[] = ['level' => 'warn', 'message' => $m];
        };
        if (! $e || $e->status !== 'active') {
            $block('Only active employees can be rostered.');

            return $out;
        }
        $d = $c['work_date'];
        if (! EmployeeAssignment::where('employee_id', $eid)->where('site_id', $c['site_id'])->where('starts_on', '<=', $d)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $d))->exists()) {
            $block($e->display_name.' is not assigned to this site on '.$d.'.');
        }
        if ($this->leave->onLeave($eid, $d)) {
            $block($e->display_name.' is on approved leave on '.$d.'.');
        }
        // Certificates the role needs (for example food safety): a lapsed one blocks, one inside its grace period only warns.
        foreach (app(ComplianceService::class)->rotaIssues($e, isset($c['job_title_id']) ? (int) $c['job_title_id'] : null, $d) as $i) {
            $i['level'] === 'block' ? $block($i['message']) : $warn($i['message']);
        }
        [$s, $en] = $this->span($d, $c['start_time'], $c['end_time']);
        $others = RotaShift::where('employee_id', $eid)->whereBetween('work_date', [Carbon::parse($d)->subDays(7)->toDateString(), Carbon::parse($d)->addDays(7)->toDateString()])->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->get();
        $minRest = (int) config('backoffice.hr.min_rest_hours', 10) * 60;
        foreach ($others as $o) {
            [$os, $oe] = $this->span($o->work_date->format('Y-m-d'), $o->start_time, $o->end_time);
            if ($os < $en && $oe > $s) {
                $block($e->display_name.' already has a shift from '.$o->start_time.' to '.$o->end_time.' on '.$o->work_date->format('Y-m-d').'.');
            } elseif ($minRest > 0 && (($s >= $oe && $s - $oe < $minRest) || ($os >= $en && $os - $en < $minRest))) {
                $warn('Less than '.config('backoffice.hr.min_rest_hours', 10).' hours of rest next to the shift on '.$o->work_date->format('Y-m-d').'.');
            }
        }
        $dow = Carbon::parse($d)->isoWeekday();
        foreach (EmployeeUnavailability::where('employee_id', $eid)->where(fn ($q) => $q->where('weekday', $dow)->orWhere('on_date', $d))->get() as $u) {
            if (! $u->start_time) {
                $warn($e->display_name.' is unavailable all day'.($u->reason ? ' ('.$u->reason.')' : '').'.');
                continue;
            }
            [$us, $ue] = $this->span($d, $u->start_time, $u->end_time);
            if ($us < $en && $ue > $s) {
                $warn($e->display_name.' is unavailable '.$u->start_time.' to '.$u->end_time.($u->reason ? ' ('.$u->reason.')' : '').'.');
            }
        }
        $monday = Carbon::parse($d)->startOfWeek()->toDateString();
        $sunday = Carbon::parse($d)->endOfWeek()->toDateString();
        $mins = max(0, self::minutes($c['start_time'], $c['end_time']) - (int) $c['break_minutes']);
        foreach ($others as $o) {
            $od = $o->work_date->format('Y-m-d');
            if ($od >= $monday && $od <= $sunday) {
                $mins += max(0, self::minutes($o->start_time, $o->end_time) - $o->break_minutes);
            }
        }
        $max = (int) config('backoffice.hr.weekly_max_hours', 48);
        if ($max > 0 && $mins > $max * 60) {
            $warn($e->display_name.' would be scheduled '.round($mins / 60, 1)." hours that week (the limit is $max).");
        }

        return $out;
    }

    private function clean(User $by, array $in): array
    {
        $site = $this->site($by, (int) ($in['site_id'] ?? 0));
        $start = $this->time($in['start_time'] ?? '', 'start_time');
        $end = $this->time($in['end_time'] ?? '', 'end_time');
        if ($start === $end) {
            $this->fail('end_time', 'The shift needs a length.');
        }
        $len = self::minutes($start, $end);
        $max = (int) config('backoffice.hr.max_shift_hours', 16) * 60;
        if ($len < 30 || $len > $max) {
            $this->fail('end_time', 'A shift is between 30 minutes and '.($max / 60).' hours.');
        }
        $break = ($in['break_minutes'] ?? '') === '' ? 0 : $in['break_minutes'];
        if (! ctype_digit((string) $break) || (int) $break >= $len) {
            $this->fail('break_minutes', 'The break is whole minutes, shorter than the shift.');
        }
        $eid = ($in['employee_id'] ?? '') === '' ? null : (int) $in['employee_id'];
        if ($eid && ! $this->hr->canSee($by, Employee::findOrFail($eid))) {
            $this->fail('employee_id', 'Choose an employee you can see.');
        }
        $type = ($in['shift_type_id'] ?? '') === '' ? null : (\App\Models\ShiftType::whereKey((int) $in['shift_type_id'])->exists() ? (int) $in['shift_type_id'] : null);
        $title = ($in['job_title_id'] ?? '') === '' ? null : (JobTitle::whereKey((int) $in['job_title_id'])->exists() ? (int) $in['job_title_id'] : $this->fail('job_title_id', 'Choose from the list.'));

        return ['site_id' => $site->id, 'employee_id' => $eid, 'job_title_id' => $title, 'shift_type_id' => $type, 'work_date' => $this->date($in['work_date'] ?? '', 'work_date'), 'start_time' => $start, 'end_time' => $end,
            'break_minutes' => (int) $break, 'notes' => ($in['notes'] ?? '') !== '' ? mb_substr(trim($in['notes']), 0, 255) : null];
    }

    /** @return array{shift: RotaShift, warnings: list<string>} */
    public function save(User $by, ?RotaShift $shift, array $in): array
    {
        $this->need($by, 'hr.manage');
        $data = $this->clean($by, $in);
        $reason = trim((string) ($in['reason'] ?? ''));

        return DB::transaction(function () use ($by, $shift, $data, $reason) {
            if ($shift) {
                $shift = RotaShift::lockForUpdate()->findOrFail($shift->id);
                $this->site($by, $shift->site_id);
                if ($shift->status === 'published' && $reason === '') {
                    $this->fail('reason', 'This shift is published; give a reason to change it.');
                }
            }
            $found = $this->conflicts($data, $shift?->id);
            if ($b = collect($found)->firstWhere('level', 'block')) {
                $this->fail('employee_id', $b['message']);
            }
            $before = $shift?->only(['employee_id', 'work_date', 'start_time', 'end_time', 'break_minutes']);
            if ($shift) {
                $shift->update($data);
            } else {
                $shift = RotaShift::create($data + ['status' => 'draft', 'created_by' => $by->id]);
            }
            Audit::record($before ? 'shift.update' : 'shift.create', 'shift', $shift->id, $before, $data, $reason ?: null, $shift->site_id);

            return ['shift' => $shift, 'warnings' => collect($found)->where('level', 'warn')->pluck('message')->all()];
        });
    }

    /** Create or change a shift type. @param array<string, mixed> $in */
    public function saveType(User $by, ?\App\Models\ShiftType $type, array $in): \App\Models\ShiftType
    {
        $this->need($by, 'hr.manage');
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40) {
            $this->fail('name', 'Give the shift a name of up to 40 characters, such as Morning.');
        }
        $site = ($in['site_id'] ?? '') === '' ? null : $this->site($by, (int) $in['site_id'])->id;
        if ($site === null && ! $by->allows('hr.manage')) {
            $this->fail('site_id', 'Choose a site.');
        }
        $start = $this->time($in['start_time'] ?? '', 'start_time');
        $end = $this->time($in['end_time'] ?? '', 'end_time');
        $len = self::minutes($start, $end);
        $max = (int) config('backoffice.hr.max_shift_hours', 16) * 60;
        if ($start === $end || $len < 30 || $len > $max) {
            $this->fail('end_time', 'A shift is between 30 minutes and '.($max / 60).' hours.');
        }
        $break = ($in['break_minutes'] ?? '') === '' ? 0 : $in['break_minutes'];
        if (! ctype_digit((string) $break) || (int) $break >= $len) {
            $this->fail('break_minutes', 'The break is whole minutes, shorter than the shift.');
        }
        $color = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($in['color'] ?? '')) ? strtolower($in['color']) : null;
        if (\App\Models\ShiftType::whereRaw('lower(name) = ?', [mb_strtolower($name)])->where('site_id', $site)->when($type, fn ($q) => $q->where('id', '!=', $type->id))->exists()) {
            $this->fail('name', 'There is already a shift with that name.');
        }
        $data = ['site_id' => $site, 'name' => $name, 'start_time' => $start, 'end_time' => $end, 'break_minutes' => (int) $break, 'color' => $color, 'is_active' => (bool) ($in['is_active'] ?? true)];
        $type ? $type->update($data) : $type = \App\Models\ShiftType::create($data);
        Audit::record('shift_type.saved', 'shift_type', $type->id, null, $data, null, $site);

        return $type;
    }

    public function deleteType(User $by, \App\Models\ShiftType $type): void
    {
        $this->need($by, 'hr.manage');
        $type->site_id !== null && $this->site($by, $type->site_id);
        Audit::record('shift_type.deleted', 'shift_type', $type->id, null, null, $type->name, $type->site_id);
        $type->delete();   // shifts already on the rota keep their times
    }

    public function delete(User $by, RotaShift $shift, ?string $reason): void
    {
        $this->need($by, 'hr.manage');
        DB::transaction(function () use ($by, $shift, $reason) {
            $shift = RotaShift::lockForUpdate()->findOrFail($shift->id);
            $this->site($by, $shift->site_id);
            if ($shift->status === 'published' && trim((string) $reason) === '') {
                $this->fail('reason', 'This shift is published; give a reason to remove it.');
            }
            Audit::record('shift.delete', 'shift', $shift->id, $shift->only(['employee_id', 'work_date', 'start_time', 'end_time', 'status']), null, $reason, $shift->site_id);
            $shift->delete();
        });
    }

    public function publish(User $by, int $siteId, mixed $from, mixed $to): int
    {
        $this->need($by, 'hr.manage');
        $site = $this->site($by, $siteId);
        $f = $this->date($from, 'from');
        $t = $this->date($to, 'to');
        if ($t < $f) {
            $this->fail('to', 'The end of the range is before its start.');
        }

        return DB::transaction(function () use ($by, $site, $f, $t) {
            $rows = RotaShift::lockForUpdate()->where('site_id', $site->id)->where('status', 'draft')->whereBetween('work_date', [$f, $t])->get();
            foreach ($rows as $s) {
                $b = collect($this->conflicts($s->only(['site_id', 'employee_id', 'job_title_id', 'start_time', 'end_time', 'break_minutes']) + ['work_date' => $s->work_date->format('Y-m-d')], $s->id))->firstWhere('level', 'block');
                if ($b) {
                    $this->fail('from', 'Cannot publish: '.$b['message']);
                }
            }
            RotaShift::whereIn('id', $rows->pluck('id'))->update(['status' => 'published']);
            Audit::record('shift.publish', 'site', $site->id, null, ['from' => $f, 'to' => $t, 'shifts' => $rows->count()], null, $site->id);

            return $rows->count();
        });
    }

    /** Copy one week's shifts to another as drafts; a shift that would be blocked is skipped and reported. @return array{copied: int, skipped: list<string>} */
    public function copyWeek(User $by, int $siteId, mixed $fromMonday, mixed $toMonday): array
    {
        $this->need($by, 'hr.manage');
        $site = $this->site($by, $siteId);
        $a = Carbon::parse($this->date($fromMonday, 'from'));
        $b = Carbon::parse($this->date($toMonday, 'to'));
        if ($a->isoWeekday() !== 1 || $b->isoWeekday() !== 1 || $a->eq($b)) {
            $this->fail('to', 'Choose two different Mondays.');
        }
        $offset = $a->diffInDays($b, false);

        return DB::transaction(function () use ($by, $site, $a, $offset) {
            $copied = 0;
            $skipped = [];
            foreach (RotaShift::where('site_id', $site->id)->whereBetween('work_date', [$a->toDateString(), $a->copy()->addDays(6)->toDateString()])->orderBy('work_date')->get() as $s) {
                $d = $s->work_date->copy()->addDays($offset)->toDateString();
                $row = $s->only(['site_id', 'employee_id', 'job_title_id', 'start_time', 'end_time', 'break_minutes', 'notes']) + ['work_date' => $d];
                if (RotaShift::where('site_id', $site->id)->where('work_date', $d)->where('employee_id', $s->employee_id)->where('start_time', $s->start_time)->where('end_time', $s->end_time)->exists()) {
                    continue;
                }
                if ($blk = collect($this->conflicts($row))->firstWhere('level', 'block')) {
                    $skipped[] = "$d {$s->start_time}: ".$blk['message'];
                    continue;
                }
                RotaShift::create($row + ['status' => 'draft', 'created_by' => $by->id]);
                $copied++;
            }
            Audit::record('shift.copy_week', 'site', $site->id, null, ['to_offset_days' => $offset, 'copied' => $copied, 'skipped' => count($skipped)], null, $site->id);

            return ['copied' => $copied, 'skipped' => $skipped];
        });
    }

    // ------------------------------------------------------------ availability

    public function addUnavailability(User $by, Employee $e, array $in): EmployeeUnavailability
    {
        $this->need($by, 'hr.manage');
        if (! $this->hr->canSee($by, $e)) {
            throw new ApiError('That employee is not available to you.', 'FORBIDDEN', 403);
        }
        $wd = ($in['weekday'] ?? '') === '' ? null : (int) $in['weekday'];
        $on = ($in['on_date'] ?? '') === '' ? null : $this->date($in['on_date'], 'on_date');
        if (($wd === null) === ($on === null) || ($wd !== null && ($wd < 1 || $wd > 7))) {
            $this->fail('weekday', 'Choose either a weekday or one date.');
        }
        $st = ($in['start_time'] ?? '') === '' ? null : $this->time($in['start_time'], 'start_time');
        $en = ($in['end_time'] ?? '') === '' ? null : $this->time($in['end_time'], 'end_time');
        if (($st === null) !== ($en === null) || ($st !== null && $st === $en)) {
            $this->fail('start_time', 'Give both a start and an end time, or neither for all day.');
        }
        $u = EmployeeUnavailability::create(['employee_id' => $e->id, 'weekday' => $wd, 'on_date' => $on, 'start_time' => $st, 'end_time' => $en, 'reason' => ($in['reason'] ?? '') !== '' ? mb_substr(trim($in['reason']), 0, 255) : null]);
        Audit::record('availability.add', 'employee', $e->id, null, ['weekday' => $wd, 'on_date' => $on, 'from' => $st, 'to' => $en]);

        return $u;
    }

    public function removeUnavailability(User $by, EmployeeUnavailability $u): void
    {
        $this->need($by, 'hr.manage');
        $e = Employee::findOrFail($u->employee_id);
        if (! $this->hr->canSee($by, $e)) {
            throw new ApiError('That employee is not available to you.', 'FORBIDDEN', 403);
        }
        Audit::record('availability.remove', 'employee', $e->id, ['weekday' => $u->weekday, 'on_date' => $u->on_date?->format('Y-m-d')]);
        $u->delete();
    }
}
