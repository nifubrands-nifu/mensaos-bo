<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\JobTitle;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\RotaShift;
use App\Models\Site;
use App\Services\LeaveService;
use App\Services\PerformanceService;
use App\Services\InspectionService;
use App\Services\SopService;
use App\Services\TaskService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The staff phone app: a person sees their own HR profile, schedule, leave and performance, and where they stand against colleagues in their department.
 * Everything is about the signed-in person's own employee record (found through the login linked to it in HR); nothing here can reach anyone else's private details.
 */
class StaffAppController extends Controller
{
    public function __construct(private readonly PerformanceService $perf, private readonly LeaveService $leave, private readonly TaskService $tasks, private readonly InspectionService $inspections, private readonly SopService $sops) {}

    private function me(Request $r): Employee
    {
        $e = Employee::where('user_id', $r->user()->id)->where('status', 'active')->first();
        if (! $e) {
            throw new ApiError('Your login is not linked to an active employee record. Ask HR to link it.', 'NO_EMPLOYEE', 403);
        }

        return $e;
    }

    private function wrap(callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            throw new ApiError((string) collect($e->errors())->flatten()->first(), 'VALIDATION_FAILED', 422);
        }
    }

    private function period(Request $r): string
    {
        $p = (string) $r->query('period', 'month');

        return isset(PerformanceService::PERIODS[$p]) ? $p : 'month';
    }

    /** @return array<string, mixed> */
    private function card(Employee $e): array
    {
        return ['id' => $e->id, 'number' => $e->number, 'name' => $e->display_name, 'first_name' => $e->first_name, 'title' => $e->job_title_id ? JobTitle::where('id', $e->job_title_id)->value('name') : null,
            'department' => $e->department_id ? Department::where('id', $e->department_id)->value('name') : null];
    }

    /** My own numbers for a period, with the previous period beside them. @return array<string, mixed> */
    private function mine(Employee $e, string $period): array
    {
        [$from, $to, $pf, $pt] = $this->perf->period($period);
        $dept = $e->department_id ? Department::find($e->department_id) : null;
        $kind = $this->perf->kind($dept);
        $name = mb_strtolower(trim((string) $e->display_name));
        $sales = fn ($a, $b) => DB::table('sales')->where('status', 'closed')->whereRaw('lower(trim(waiter)) = ?', [$name])->whereDate('business_date', '>=', $a)->whereDate('business_date', '<=', $b);
        $att = $this->perf->attendance($from, $to)[$e->id] ?? ['hours' => 0, 'days' => 0, 'on_time' => 0, 'late' => 0];
        $attP = $this->perf->attendance($pf, $pt)[$e->id] ?? ['hours' => 0, 'days' => 0, 'on_time' => 0, 'late' => 0];
        $judged = $att['on_time'] + $att['late'];
        $out = ['period' => $period, 'from' => $from, 'to' => $to, 'kind' => $kind, 'currency' => Site::where('is_active', true)->value('currency'), 'measure' => PerformanceService::KINDS[$kind][0],
            'attendance' => ['hours' => $att['hours'], 'hours_before' => $attP['hours'], 'days' => $att['days'], 'on_time_pct' => $judged ? (int) round($att['on_time'] / $judged * 100) : null, 'late' => $att['late']]];
        if ($kind === 'sales' || $sales($from, $to)->exists()) {
            $t = (clone $sales($from, $to))->selectRaw('sum(total_cents) t, count(*) n, coalesce(sum(guests),0) g')->first();
            $tp = (clone $sales($pf, $pt))->selectRaw('sum(total_cents) t, count(*) n')->first();
            $daily = $sales($from, $to)->selectRaw('business_date d, sum(total_cents) t')->groupBy('business_date')->orderBy('business_date')->get();
            $out['sales'] = ['total_cents' => (int) $t->t, 'before_cents' => (int) $tp->t, 'orders' => (int) $t->n, 'avg_check_cents' => $t->n ? (int) round($t->t / $t->n) : 0, 'guests' => (int) $t->g,
                'daily' => $daily->map(fn ($x) => ['date' => substr((string) $x->d, 0, 10), 'cents' => (int) $x->t])->values()];
        }
        if ($kind === 'production' && $e->user_id) {
            $p = $this->perf->production($from, $to)[$e->user_id] ?? ['orders' => 0, 'qty' => 0];
            $pp = $this->perf->production($pf, $pt)[$e->user_id] ?? ['orders' => 0, 'qty' => 0];
            $out['production'] = ['orders' => $p['orders'], 'qty' => $p['qty'], 'qty_before' => $pp['qty']];
        }
        if ($kind === 'stock' && $e->user_id) {
            $out['counts'] = ['done' => $this->perf->counts($from, $to)[$e->user_id] ?? 0, 'before' => $this->perf->counts($pf, $pt)[$e->user_id] ?? 0];
        }
        // hours per day for the chart
        $tz = Site::pluck('timezone', 'id');
        $days = [];
        foreach (AttendanceRecord::where('employee_id', $e->id)->whereNull('voided_at')->whereNotNull('clock_in_at')->whereNotNull('clock_out_at')->where('clock_in_at', '>=', Carbon::parse($from)->subDay())->get() as $a) {
            $d = $a->clock_in_at->copy()->setTimezone($tz[$a->site_id] ?: 'UTC')->toDateString();
            if ($d >= $from && $d <= $to) {
                $days[$d] = ($days[$d] ?? 0) + $a->clock_in_at->diffInMinutes($a->clock_out_at) / 60;
            }
        }
        ksort($days);
        $out['hours_daily'] = collect($days)->map(fn ($h, $d) => ['date' => $d, 'hours' => round($h, 1)])->values();
        $board = $this->perf->board($kind, $from, $to, $e->department_id);
        $mine = collect($board)->firstWhere('employee_id', $e->id);
        $out['rank'] = $mine ? ['position' => $mine['rank'], 'of' => count($board)] : null;

        return $out;
    }

    public function home(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $today = now()->toDateString();
        $next = RotaShift::where('employee_id', $e->id)->where('status', 'published')->where('work_date', '>=', $today)->orderBy('work_date')->orderBy('start_time')->first();
        $m = $this->mine($e, 'week');

        return response()->json(['ok' => true, 'me' => $this->card($e), 'week' => $m, 'next_shift' => $next ? $this->shift($next) : null,
            'balances' => $this->balances($e), 'pending_leave' => LeaveRequest::where('employee_id', $e->id)->where('status', 'requested')->count(),
            'on_leave_today' => $this->leave->onLeave($e->id, $today), 'tasks' => $this->taskSummary($e, $today), 'sops' => ['to_read' => collect($this->sops->forEmployee($e))->filter(fn ($r) => $r['required'] && ! $r['acknowledged'])->count()],
            'unread' => DB::table('user_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->count()]);
    }

    /** @return array{open: int, overdue: int, total: int} */
    private function taskSummary(Employee $e, string $date): array
    {
        $list = collect($this->tasks->forEmployee($e, $date));

        return ['total' => $list->count(), 'open' => $list->filter(fn ($t) => in_array($t->status, ['open', 'in_progress'], true))->count(), 'overdue' => $list->filter(fn ($t) => $t->isOverdue())->count()];
    }

    /** Today's tasks: my own, plus shared ones I may take. Also my reliability this month. */
    public function tasks(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $date = now()->toDateString();
        $tz = Site::pluck('timezone', 'id');
        $list = collect($this->tasks->forEmployee($e, $date))->map(fn ($t) => $this->tasks->present($t, $tz[$t->site_id] ?? null))->values();
        $m = $this->tasks->stats($e->id, now()->startOfMonth()->toDateString(), $date);

        return response()->json(['ok' => true, 'date' => $date, 'tasks' => $list, 'month' => $m + ['inspection' => $this->inspections->stats($e->id, now()->startOfMonth()->toDateString(), $date)]]);
    }

    /** Procedures the person must read first, then the open library. */
    public function sops(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $rows = collect($this->sops->forEmployee($e))->map(fn ($x) => ['id' => $x['sop']->id, 'title' => $x['sop']->title, 'version' => $x['version']->number, 'published' => $x['version']->published_at?->format('Y-m-d'),
            'required' => $x['required'], 'acknowledged' => $x['acknowledged'], 'updated' => $x['version']->number > 1])->values();

        return response()->json(['ok' => true, 'sops' => $rows]);
    }

    public function sopShow(Request $r, int $id): JsonResponse
    {
        $e = $this->me($r);
        $x = $this->sops->read($e, $id);

        return response()->json(['ok' => true, 'sop' => ['id' => $x['sop']->id, 'title' => $x['sop']->title, 'version' => $x['version']->number, 'published' => $x['version']->published_at?->format('Y-m-d'), 'body' => $x['version']->body,
            'change_note' => $x['version']->change_note, 'required' => $x['required'], 'acknowledged' => $x['acknowledged']]]);
    }

    public function sopAck(Request $r, int $id): JsonResponse
    {
        $e = $this->me($r);
        $this->sops->acknowledge($e, $id);

        return response()->json(['ok' => true]);
    }

    public function taskPhotoAdd(Request $r, int $id): JsonResponse
    {
        $e = $this->me($r);

        return $this->wrap(function () use ($r, $e, $id) {
            $file = $r->file('photo') ?? throw new ApiError('Choose a photo.', 'PHOTO_INVALID', 422);
            $this->tasks->addPhoto($e, $id, $file);
            $t = \App\Models\Task::findOrFail($id);

            return response()->json(['ok' => true, 'task' => $this->tasks->present($t, Site::where('id', $t->site_id)->value('timezone'))]);
        });
    }

    public function taskPhotoRemove(Request $r, int $id, int $photo): JsonResponse
    {
        $e = $this->me($r);

        return $this->wrap(function () use ($e, $id, $photo) {
            $this->tasks->removePhoto($e, $id, $photo);
            $t = \App\Models\Task::findOrFail($id);

            return response()->json(['ok' => true, 'task' => $this->tasks->present($t, Site::where('id', $t->site_id)->value('timezone'))]);
        });
    }

    /** The picture itself, for the person it belongs to (the app fetches it with its token and shows it). */
    public function taskPhotoShow(Request $r, int $id, int $photo)
    {
        $e = $this->me($r);
        try {
            return response()->file($this->tasks->photoPathForEmployee($e, $id, $photo), ['Cache-Control' => 'private, max-age=3600']);
        } catch (ApiError $x) {
            return response()->json($x->body(), $x->status);
        }
    }

    public function taskAct(Request $r, int $id, string $action): JsonResponse
    {
        $e = $this->me($r);

        return $this->wrap(function () use ($r, $e, $id, $action) {
            $t = match ($action) {
                'claim' => $this->tasks->claim($e, $id),
                'start' => $this->tasks->start($e, $id),
                'tick' => $this->tasks->tick($e, $id, (int) $r->input('index', -1), $r->boolean('done', true)),
                'submit' => $this->tasks->submit($e, $id, $r->input('note')),
            };

            return response()->json(['ok' => true, 'task' => $this->tasks->present($t->fresh(), Site::where('id', $t->site_id)->value('timezone'))]);
        });
    }

    /** @return array<string, mixed> */
    private function shift(RotaShift $s): array
    {
        return ['id' => $s->id, 'date' => $s->work_date->format('Y-m-d'), 'start' => $s->start_time, 'end' => $s->end_time, 'break_minutes' => (int) $s->break_minutes, 'site' => Site::where('id', $s->site_id)->value('name'),
            'role' => $s->job_title_id ? JobTitle::where('id', $s->job_title_id)->value('name') : null, 'notes' => $s->notes];
    }

    /** @return list<array<string, mixed>> */
    private function balances(Employee $e): array
    {
        return LeaveType::where('is_active', true)->orderBy('name')->get()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'paid' => (bool) $t->is_paid, 'annual_days' => (float) $t->annual_days, 'balance' => $this->leave->balance($e->id, $t->id),
            'pending' => $this->leave->pending($e->id, $t->id), 'allow_negative' => (bool) $t->allow_negative])->values()->all();
    }

    public function profile(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $mgr = $e->manager_id ? Employee::find($e->manager_id) : null;
        $sites = Site::pluck('name', 'id');
        $tenure = $e->start_date ? Carbon::parse($e->start_date)->diff(now()) : null;

        return response()->json(['ok' => true, 'profile' => $this->card($e) + ['email' => $e->email, 'phone' => $e->phone, 'start_date' => $e->start_date?->format('Y-m-d'),
            'tenure' => $tenure ? ($tenure->y ? $tenure->y.' yr ' : '').$tenure->m.' mo' : null, 'manager' => $mgr?->display_name, 'status' => $e->status,
            'sites' => $e->assignments()->whereNull('ends_on')->get()->map(fn ($a) => ['site' => $sites[$a->site_id] ?? '', 'primary' => (bool) $a->is_primary, 'since' => $a->starts_on?->format('Y-m-d')])->values(),
            'documents' => $e->documents()->whereNull('removed_at')->get()->map(fn ($d) => ['title' => $d->title, 'type' => $d->type, 'expires_on' => $d->expires_on?->format('Y-m-d'), 'expired' => $d->expires_on ? $d->expires_on->lt(now()->startOfDay()) : false,
                'expiring' => $d->expires_on ? $d->expires_on->between(now()->startOfDay(), now()->addDays(30)) : false])->values()]]);
    }

    public function performance(Request $r): JsonResponse
    {
        return response()->json(['ok' => true] + $this->mine($this->me($r), $this->period($r)) + ['periods' => PerformanceService::PERIODS]);
    }

    /** The department's board (what its work produces) and everyone's time-keeping board. */
    public function leaderboard(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $period = $this->period($r);
        [$from, $to] = $this->perf->period($period);
        $dept = $e->department_id ? Department::find($e->department_id) : null;
        $kind = $this->perf->kind($dept);
        $cut = fn (array $rows) => collect($rows)->map(fn ($x) => ['rank' => $x['rank'], 'name' => $x['name'], 'title' => $x['title'], 'value' => $x['value'], 'orders' => $x['orders'], 'hours' => $x['hours'], 'on_time_pct' => $x['on_time_pct'], 'me' => $x['employee_id'] === $e->id]);
        $top = function (array $rows) use ($cut) {
            $c = $cut($rows);
            $mine = $c->firstWhere('me', true);

            return $c->take(10)->values()->when($mine && $mine['rank'] > 10, fn ($x) => $x->push($mine))->values();
        };
        $deptBoard = $this->perf->board($kind, $from, $to, $e->department_id);
        $all = $this->perf->board('attendance', $from, $to);
        $punct = collect($all)->filter(fn ($x) => $x['on_time_pct'] !== null)->sortBy([['on_time_pct', 'desc'], ['hours', 'desc']])->values()->map(fn ($x, $i) => ['rank' => $i + 1] + $x)->all();
        $boards = [['key' => 'department', 'title' => ($dept?->name ?? 'Your team').' · '.PerformanceService::KINDS[$kind][0], 'unit' => PerformanceService::KINDS[$kind][1], 'rows' => $top($deptBoard), 'size' => count($deptBoard)],
            ['key' => 'punctuality', 'title' => 'Everyone · time keeping', 'unit' => 'pct', 'rows' => $top(array_map(fn ($x) => $x + ['value' => $x['on_time_pct']], $punct)), 'size' => count($punct)]];

        return response()->json(['ok' => true, 'period' => $period, 'periods' => PerformanceService::PERIODS, 'kind' => $kind, 'boards' => $boards]);
    }

    public function schedule(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $from = now()->toDateString();
        $to = now()->addDays(20)->toDateString();
        $shifts = RotaShift::where('employee_id', $e->id)->where('status', 'published')->whereBetween('work_date', [$from, $to])->orderBy('work_date')->orderBy('start_time')->get();
        $leave = LeaveRequest::where('employee_id', $e->id)->where('status', 'approved')->where('ends_on', '>=', $from)->where('starts_on', '<=', $to)->get();

        return response()->json(['ok' => true, 'shifts' => $shifts->map(fn ($s) => $this->shift($s))->values(), 'leave' => $leave->map(fn ($l) => ['from' => substr((string) $l->starts_on, 0, 10), 'to' => substr((string) $l->ends_on, 0, 10), 'type' => LeaveType::where('id', $l->leave_type_id)->value('name')])->values(),
            'holidays' => Holiday::whereBetween('on_date', [$from, $to])->orderBy('on_date')->get()->map(fn ($h) => ['date' => $h->on_date->format('Y-m-d'), 'name' => $h->name])->values()]);
    }

    public function leave(Request $r): JsonResponse
    {
        $e = $this->me($r);
        $types = LeaveType::pluck('name', 'id');

        return response()->json(['ok' => true, 'balances' => $this->balances($e), 'requests' => LeaveRequest::where('employee_id', $e->id)->orderByDesc('starts_on')->limit(25)->get()->map(fn ($l) => ['id' => $l->id, 'number' => $l->number, 'type' => $types[$l->leave_type_id] ?? '',
            'from' => substr((string) $l->starts_on, 0, 10), 'to' => substr((string) $l->ends_on, 0, 10), 'days' => (float) $l->days, 'half_day' => (bool) $l->half_day, 'status' => $l->status, 'reason' => $l->status_reason, 'note' => $l->note])->values()]);
    }

    public function requestLeave(Request $r): JsonResponse
    {
        $in = $r->validate(['leave_type_id' => ['required', 'integer'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'half_day' => ['nullable', 'boolean'], 'note' => ['nullable', 'string', 'max:255']]);

        return $this->wrap(function () use ($r, $in) {
            $l = $this->leave->requestSelf($r->user(), $this->me($r), (int) $in['leave_type_id'], $in['from'], $in['to'] ?? $in['from'], (bool) ($in['half_day'] ?? false), $in['note'] ?? null);

            return response()->json(['ok' => true, 'id' => $l->id, 'number' => $l->number, 'days' => (float) $l->days, 'status' => $l->status]);
        });
    }

    public function cancelLeave(Request $r, int $id): JsonResponse
    {
        return $this->wrap(function () use ($r, $id) {
            $e = $this->me($r);
            $l = LeaveRequest::where('employee_id', $e->id)->findOrFail($id);
            $l = $this->leave->cancelOwn($r->user(), $l, $r->input('reason'));

            return response()->json(['ok' => true, 'status' => $l->status]);
        });
    }

    public function notifications(Request $r): JsonResponse
    {
        $rows = DB::table('user_notifications')->where('user_id', $r->user()->id)->orderByDesc('id')->limit(40)->get();

        return response()->json(['ok' => true, 'unread' => $rows->whereNull('read_at')->count(), 'notifications' => $rows->map(fn ($n) => ['id' => $n->id, 'kind' => $n->kind, 'title' => $n->title, 'body' => $n->body, 'read' => $n->read_at !== null, 'at' => (string) $n->created_at])->values()]);
    }

    public function markRead(Request $r): JsonResponse
    {
        DB::table('user_notifications')->where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['ok' => true]);
    }
}
