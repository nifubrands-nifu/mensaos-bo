<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\GuardsForm;
use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\EmployeeUnavailability;
use App\Models\JobTitle;
use App\Models\RotaShift;
use App\Models\Site;
use App\Services\HrService;
use App\Services\RosterService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** The weekly rota per site. */
class RosterController extends Controller
{
    use GuardsForm;

    public function __construct(private readonly RosterService $svc, private readonly HrService $hr) {}

    public function week(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->orderBy('name')->get();
        $site = $sites->firstWhere('id', (int) $r->input('site')) ?? $sites->first();
        try {
            $monday = Carbon::parse($r->input('week', now()->toDateString()))->startOfWeek();
        } catch (\Throwable) {
            $monday = now()->startOfWeek();
        }
        $days = collect(range(0, 6))->map(fn ($i) => $monday->copy()->addDays($i));
        $shifts = $site ? RotaShift::where('site_id', $site->id)->whereBetween('work_date', [$days->first()->toDateString(), $days->last()->toDateString()])->orderBy('start_time')->get() : collect();
        $ids = $site ? EmployeeAssignment::where('site_id', $site->id)->where('starts_on', '<=', $days->last()->toDateString())->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $days->first()->toDateString()))->pluck('employee_id') : collect();
        $people = $this->hr->scope($u)->whereIn('employees.id', $ids->merge($shifts->pluck('employee_id')->filter())->unique())->orderBy('display_name')->get();
        $minutes = $shifts->whereNotNull('employee_id')->groupBy('employee_id')->map(fn ($g) => round($g->sum(fn ($s) => max(0, RosterService::minutes($s->start_time, $s->end_time) - $s->break_minutes)) / 60, 1));

        return view('roster.week', ['sites' => $sites, 'site' => $site, 'monday' => $monday, 'days' => $days, 'shifts' => $shifts, 'people' => $people, 'hours' => $minutes, 'titles' => JobTitle::where('is_active', true)->orderBy('name')->get(), 'titleNames' => JobTitle::pluck('name', 'id'),
            'drafts' => $shifts->where('status', 'draft')->count(), 'unavail' => EmployeeUnavailability::whereIn('employee_id', $people->pluck('id'))->get()->groupBy('employee_id'), 'u' => $u, 'warnings' => session('warnings', [])]);
    }

    /** The shift types, and the form to make them. */
    public function types(Request $r)
    {
        $u = $r->user();

        return view('roster.types', ['types' => \App\Models\ShiftType::with('site:id,name')->orderBy('start_time')->get()->filter(fn ($t) => $t->site_id === null || $u->canSeeSite($t->site_id))->values(), 'sites' => Site::visibleTo($u)->orderBy('name')->get(), 'mgr' => $u->allows('hr.manage')]);
    }

    public function saveType(Request $r, ?\App\Models\ShiftType $type = null)
    {
        return $this->guard(function () use ($r, $type) {
            $this->svc->saveType($r->user(), $type, $r->all() + ['is_active' => $r->boolean('is_active')]);

            return back()->with('ok', 'Shift saved.');
        });
    }

    public function deleteType(Request $r, \App\Models\ShiftType $type)
    {
        return $this->guard(function () use ($r, $type) {
            $this->svc->deleteType($r->user(), $type);

            return back()->with('ok', 'Shift removed. Shifts already on the rota keep their times.');
        });
    }

    /** The rota for a whole month, one box per day. */
    public function calendar(Request $r)
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->orderBy('name')->get();
        $site = $sites->firstWhere('id', (int) $r->input('site')) ?? $sites->first();
        try {
            $first = Carbon::parse(($r->input('month', now()->format('Y-m')).'-01'))->startOfMonth();
        } catch (\Throwable) {
            $first = now()->startOfMonth();
        }
        $start = $first->copy()->startOfWeek();
        $end = $first->copy()->endOfMonth()->endOfWeek();
        $emp = (int) $r->input('employee') ?: null;
        $shifts = $site ? RotaShift::where('site_id', $site->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->when($emp, fn ($q) => $q->where('employee_id', $emp))
            ->orderBy('start_time')->get()->groupBy(fn ($s) => $s->work_date->toDateString()) : collect();
        $people = $site ? $this->hr->scope($u)->whereIn('employees.id', RotaShift::where('site_id', $site->id)->whereBetween('work_date', [$start->toDateString(), $end->toDateString()])->whereNotNull('employee_id')->pluck('employee_id')->unique())->orderBy('display_name')->get(['employees.id', 'display_name']) : collect();

        return view('roster.calendar', ['sites' => $sites, 'site' => $site, 'first' => $first, 'start' => $start, 'end' => $end, 'shifts' => $shifts, 'people' => $people, 'employee' => $emp,
            'names' => Employee::whereIn('id', $shifts->flatten(1)->pluck('employee_id')->filter()->unique())->pluck('display_name', 'id'), 'types' => \App\Models\ShiftType::pluck('name', 'id'), 'colors' => \App\Models\ShiftType::pluck('color', 'id')]);
    }

    public function save(Request $r, ?RotaShift $shift = null)
    {
        return $this->guard(function () use ($r, $shift) {
            $res = $this->svc->save($r->user(), $shift, $r->all());

            return back()->with('ok', 'Shift saved.')->with('warnings', $res['warnings']);
        });
    }

    public function delete(Request $r, RotaShift $shift)
    {
        return $this->guard(function () use ($r, $shift) {
            $this->svc->delete($r->user(), $shift, $r->input('reason'));

            return back()->with('ok', 'Shift removed.');
        });
    }

    public function publish(Request $r)
    {
        return $this->guard(fn () => back()->with('ok', $this->svc->publish($r->user(), (int) $r->input('site_id'), $r->input('from'), $r->input('to')).' shift(s) published.'));
    }

    public function copy(Request $r)
    {
        return $this->guard(function () use ($r) {
            $res = $this->svc->copyWeek($r->user(), (int) $r->input('site_id'), $r->input('from'), $r->input('to'));

            return redirect()->route('roster.week', ['site' => $r->input('site_id'), 'week' => $r->input('to')])->with('ok', "{$res['copied']} shift(s) copied as drafts.".($res['skipped'] ? ' '.count($res['skipped']).' skipped.' : ''))->with('warnings', $res['skipped']);
        });
    }

    public function addUnavailability(Request $r, Employee $employee)
    {
        return $this->guard(function () use ($r, $employee) {
            $this->svc->addUnavailability($r->user(), $employee, $r->all());

            return back()->with('ok', 'Availability saved.');
        });
    }

    public function removeUnavailability(Request $r, EmployeeUnavailability $unavailability)
    {
        return $this->guard(function () use ($r, $unavailability) {
            $this->svc->removeUnavailability($r->user(), $unavailability);

            return back()->with('ok', 'Removed.');
        });
    }
}
