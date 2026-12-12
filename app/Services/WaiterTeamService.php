<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\EmployeeAssignment;
use App\Models\Site;
use App\Models\User;
use App\Models\WaiterTeam;
use App\Models\WaiterTeamMember;
use App\Support\ApiError;
use Illuminate\Support\Facades\DB;

/** Waiter teams: who works together at an outlet. A team's members help each other on the POS; managers compare the teams. */
class WaiterTeamService
{
    private function need(User $by, int $siteId): void
    {
        if (! $by->allows('hr.manage') || ! $by->canSeeSite($siteId)) {
            throw new ApiError('You may not manage waiter teams here.', 'FORBIDDEN', 403);
        }
    }

    /** @param array{site_id?: int, name: string, is_active?: bool, members?: list<int>} $in */
    public function save(User $by, ?WaiterTeam $team, array $in): WaiterTeam
    {
        $siteId = $team ? $team->site_id : (int) ($in['site_id'] ?? 0);
        $this->need($by, $siteId);
        Site::findOrFail($siteId);
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            throw new ApiError('Give the team a name of up to 60 characters.', 'VALIDATION', 422);
        }
        if (WaiterTeam::where('site_id', $siteId)->whereRaw('lower(name) = ?', [mb_strtolower($name)])->when($team, fn ($q) => $q->where('id', '!=', $team->id))->exists()) {
            throw new ApiError('Another team at this site already has that name.', 'DUPLICATE', 409);
        }
        $today = now()->toDateString();
        $allowed = EmployeeAssignment::where('site_id', $siteId)->where('starts_on', '<=', $today)->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $today))->pluck('employee_id');
        $members = Employee::whereIn('id', array_map('intval', (array) ($in['members'] ?? [])))->whereIn('id', $allowed)->where('status', 'active')->pluck('id')->all();

        return DB::transaction(function () use ($by, $team, $siteId, $name, $in, $members) {
            $team = $team ? tap($team)->update(['name' => $name, 'is_active' => (bool) ($in['is_active'] ?? true)]) : WaiterTeam::create(['site_id' => $siteId, 'name' => $name, 'is_active' => (bool) ($in['is_active'] ?? true)]);
            WaiterTeamMember::where('team_id', $team->id)->whereNotIn('employee_id', $members ?: [0])->delete();
            foreach ($members as $id) {
                WaiterTeamMember::updateOrCreate(['employee_id' => $id], ['team_id' => $team->id]);   // joining here leaves the previous team
            }
            Audit::record('waiter_team.saved', 'waiter_team', $team->id, null, null, $team->name, $siteId);

            return $team;
        });
    }

    public function delete(User $by, WaiterTeam $team): void
    {
        $this->need($by, $team->site_id);
        Audit::record('waiter_team.deleted', 'waiter_team', $team->id, null, null, $team->name, $team->site_id);
        $team->delete();
    }

    /** The team an employee belongs to, in the form the till takes, or null. @return array{code: string, name: string}|null */
    public function forEmployee(int $employeeId): ?array
    {
        $m = WaiterTeamMember::where('employee_id', $employeeId)->first();
        $t = $m ? WaiterTeam::where('id', $m->team_id)->where('is_active', true)->first() : null;

        return $t ? ['code' => $t->code(), 'name' => $t->name] : null;
    }

    /**
     * Each team's figures for a period, best first: sales, orders, average per order, hours worked.
     *
     * @return list<array<string, mixed>>
     */
    public function board(User $by, string $from, string $to, ?int $siteId = null): array
    {
        $teams = WaiterTeam::with('site:id,name')->when($siteId, fn ($q) => $q->where('site_id', $siteId))->orderBy('name')->get()->filter(fn ($t) => $by->canSeeSite($t->site_id));
        $perf = app(PerformanceService::class);
        $sales = $perf->sales($from, $to);
        $att = $perf->attendance($from, $to);
        $out = [];
        foreach ($teams as $t) {
            $emps = Employee::whereIn('id', WaiterTeamMember::where('team_id', $t->id)->pluck('employee_id'))->orderBy('display_name')->get();
            $cents = 0;
            $n = 0;
            $hours = 0.0;
            $rows = [];
            foreach ($emps as $e) {
                $s = $sales[mb_strtolower(trim((string) $e->display_name))] ?? ['cents' => 0, 'n' => 0];
                $h = (float) ($att[$e->id]['hours'] ?? 0);
                $cents += $s['cents'];
                $n += $s['n'];
                $hours += $h;
                $rows[] = ['id' => $e->id, 'name' => $e->display_name, 'cents' => $s['cents'], 'orders' => $s['n'], 'hours' => round($h, 1)];
            }
            $out[] = ['team' => $t, 'members' => $rows, 'cents' => $cents, 'orders' => $n, 'avg_cents' => $n ? intdiv($cents, $n) : 0, 'hours' => round($hours, 1)];
        }
        usort($out, fn ($a, $b) => $b['cents'] <=> $a['cents']);

        return $out;
    }
}
