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
