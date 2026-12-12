<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\RotaShift;
use App\Models\ShiftType;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * One day at one site: who is on the clock right now, and how what actually happened compares with the published rota (its shift types),
 * approved leave and off days. Attendance arrives from the tills within seconds of a clock-in or clock-out, so this is a live view.
 */
class AttendanceReconService
{
    public const GRACE_LATE = 10;      // minutes after the start that still count as on time

    public const GRACE_EARLY = 15;     // minutes before the end that still count as a full shift

    public const GRACE_ABSENT = 30;    // minutes after the start before a missing clock-in is called absent

    public function __construct(private readonly HrService $hr) {}

    /**
     * @return array{date: string, rows: list<array<string, mixed>>, counts: array<string, int>, now: int}
     */
    public function day(User $u, Site $site, ?string $date = null): array
    {
        $tz = $site->timezone ?: 'UTC';
        $now = Carbon::now($tz);
        $date = $date ?: $now->toDateString();
        $from = Carbon::parse($date, $tz)->startOfDay()->utc();
        $to = Carbon::parse($date, $tz)->endOfDay()->utc();
        $visible = $this->hr->scope($u)->pluck('employees.id')->flip();

        $shifts = RotaShift::where('site_id', $site->id)->where('status', 'published')->whereNotNull('employee_id')->whereDate('work_date', $date)->orderBy('start_time')->get()->groupBy('employee_id');
        // records that touch the day: clocked in during it, or still open from earlier
        $recs = AttendanceRecord::where('site_id', $site->id)->whereNull('voided_at')->where(fn ($q) => $q->whereBetween('clock_in_at', [$from, $to])->orWhere(fn ($w) => $w->where('clock_in_at', '<', $from)->whereNull('clock_out_at')))
            ->orderBy('clock_in_at')->get()->groupBy('employee_id');
        $leave = LeaveRequest::where('status', 'approved')->whereDate('starts_on', '<=', $date)->whereDate('ends_on', '>=', $date)->get()->keyBy('employee_id');
        $ids = $shifts->keys()->merge($recs->keys())->merge($leave->keys())->unique()->filter(fn ($id) => $visible->has($id))->values();
        $names = Employee::whereIn('id', $ids)->pluck('display_name', 'id');
        $types = ShiftType::pluck('name', 'id');

        $rows = [];
        foreach ($ids as $id) {
            $sh = $shifts->get($id, collect())->first();
            $rs = $recs->get($id, collect());
            $first = $rs->first();
            $last = $rs->last();
            $open = $rs->contains(fn ($r) => $r->clock_in_at && ! $r->clock_out_at);
            $start = $sh ? Carbon::parse($date.' '.$sh->start_time, $tz) : null;
            $end = $sh ? Carbon::parse($date.' '.$sh->end_time, $tz) : null;
            $end && $start && $end->lte($start) && $end->addDay();   // an overnight shift
            $worked = (int) round($rs->sum(fn ($r) => $r->clock_in_at ? $r->clock_in_at->diffInMinutes($r->clock_out_at ?? $now->copy()->utc()) : 0));
            $late = $start && $first?->clock_in_at ? max(0, (int) $start->diffInMinutes($first->clock_in_at->copy()->setTimezone($tz), false)) : 0;
            $early = $end && $last?->clock_out_at ? max(0, (int) $last->clock_out_at->copy()->setTimezone($tz)->diffInMinutes($end, false)) : 0;

            [$flag, $tone] = match (true) {
                isset($leave[$id]) && $rs->isNotEmpty() => ['Worked while on leave', 'warn'],
                isset($leave[$id]) => ['On leave', 'mute'],
                ! $sh && $rs->isNotEmpty() => [$open ? 'Working, not on the rota' : 'Worked, not on the rota', 'warn'],
                $sh && $rs->isEmpty() && $now->gte($start->copy()->addMinutes(self::GRACE_ABSENT)) => ['Absent: no clock-in', 'bad'],
                $sh && $rs->isEmpty() => ['Due at '.$sh->start_time, 'mute'],
                $open && $end && $now->gt($end->copy()->addHours(2)) => ['Missing clock-out', 'bad'],
                $open => [$late > self::GRACE_LATE ? "Working, in {$late} min late" : 'Working', $late > self::GRACE_LATE ? 'warn' : 'ok'],
                $early > self::GRACE_EARLY => ["Left {$early} min early", 'warn'],
                $late > self::GRACE_LATE => ["{$late} min late", 'warn'],
                default => ['On time', 'ok'],
            };
            $rows[] = ['employee_id' => $id, 'name' => $names[$id] ?? ('#'.$id), 'shift' => $sh ? ($types[$sh->shift_type_id] ?? 'Shift').' '.$sh->start_time.'–'.$sh->end_time : null,
                'in' => $first?->clock_in_at?->copy()->setTimezone($tz)->format('H:i'), 'out' => $open ? null : $last?->clock_out_at?->copy()->setTimezone($tz)->format('H:i'), 'open' => $open,
                'minutes' => $worked, 'flag' => $flag, 'tone' => $tone, 'leave' => isset($leave[$id]) ? $leave[$id]->number : null];
        }
        usort($rows, fn ($a, $b) => [$a['tone'] === 'bad' ? 0 : ($a['tone'] === 'warn' ? 1 : 2), $a['name']] <=> [$b['tone'] === 'bad' ? 0 : ($b['tone'] === 'warn' ? 1 : 2), $b['name']]);
        $counts = ['working' => count(array_filter($rows, fn ($r) => $r['open'])), 'problems' => count(array_filter($rows, fn ($r) => in_array($r['tone'], ['bad', 'warn'], true))), 'on_leave' => count(array_filter($rows, fn ($r) => $r['leave'])), 'people' => count($rows)];

        return ['date' => $date, 'rows' => $rows, 'counts' => $counts, 'now' => $now->timestamp];
    }
}
