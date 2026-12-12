<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Site;
use App\Models\WaiterTeam;
use App\Models\WaiterTeamMember;
use App\Services\PerformanceService;
use App\Services\WaiterTeamService;
use App\Support\ApiError;
use Illuminate\Http\Request;

class WaiterTeamController extends Controller
{
    public function __construct(private readonly WaiterTeamService $svc, private readonly PerformanceService $perf) {}

    public function index(Request $r)
    {
        $u = $r->user();
        $period = in_array($r->query('period'), ['week', 'month', 'quarter'], true) ? $r->query('period') : 'month';
        [$from, $to] = $this->perf->period($period);
        $sites = Site::where('is_active', true)->orderBy('name')->get()->filter(fn ($s) => $u->canSeeSite($s->id))->values();
        $today = now()->toDateString();
        $staff = EmployeeAssignment::where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->get(['employee_id', 'site_id'])->groupBy('site_id');
        $emps = Employee::where('status', 'active')->orderBy('display_name')->get(['id', 'display_name', 'number'])->keyBy('id');
        $teamOf = WaiterTeamMember::pluck('team_id', 'employee_id');

        return view('hr.teams', ['board' => $this->svc->board($u, $from, $to), 'period' => $period, 'from' => $from, 'to' => $to, 'sites' => $sites, 'staff' => $staff, 'emps' => $emps, 'teamOf' => $teamOf,
            'memberIds' => WaiterTeamMember::get()->groupBy('team_id')->map->pluck('employee_id'), 'can' => $u->allows('hr.manage'), 'currency' => \App\Models\Setting::get('currency', 'KES')]);
    }

    public function save(Request $r, ?WaiterTeam $team = null)
    {
        $in = $r->validate(['site_id' => ['nullable', 'integer'], 'name' => ['required', 'string', 'max:60'], 'members' => ['nullable', 'array'], 'members.*' => ['integer']]);
        try {
            $this->svc->save($r->user(), $team, ['site_id' => $in['site_id'] ?? null, 'name' => $in['name'], 'is_active' => $r->boolean('is_active', true), 'members' => $in['members'] ?? []]);
        } catch (ApiError $e) {
            return back()->withInput()->withErrors(['team' => $e->getMessage()]);
        }

        return back()->with('ok', 'Team saved. The tills pick it up with the next staff update.');
    }

    public function destroy(Request $r, WaiterTeam $team)
    {
        try {
            $this->svc->delete($r->user(), $team);
        } catch (ApiError $e) {
            return back()->withErrors(['team' => $e->getMessage()]);
        }

        return back()->with('ok', 'Team deleted.');
    }
}
