<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Department;
use App\Models\Employee;
use App\Models\RotaShift;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How people are doing, for the staff app (my numbers, leaderboards) and the owner app (staff performance).
 * Each department is judged on what its work produces: service on sales, kitchen on what it produces, stores on counts done, everyone on being there on time.
 */
class PerformanceService
{
    public const PERIODS = ['week' => 'This week', 'month' => 'This month', 'quarter' => 'Last 90 days'];

    /** Minutes after the rota start that still counts as on time. */
    public const ON_TIME_MINUTES = 10;

    /** @return array{0: string, 1: string, 2: string, 3: string} from, to, previous from, previous to */
    public function period(string $p): array
    {
        $to = now();
        $from = match ($p) {
            'week' => now()->startOfWeek(),
            'quarter' => now()->subDays(89)->startOfDay(),
            default => now()->startOfMonth(),
        };
        $days = max(1, $from->diffInDays($to->copy()->startOfDay()) + 1);

        return [$from->toDateString(), $to->toDateString(), $from->copy()->subDays($days)->toDateString(), $from->copy()->subDay()->toDateString()];
    }

    /** What a department is judged on: sales, production, stock or attendance. */
    public function kind(?Department $d): string
    {
        $n = mb_strtolower((string) $d?->name);

        return match (true) {
            (bool) preg_match('/service|waiter|server|bar|floor|restaurant|front|sales|host/', $n) => 'sales',
            (bool) preg_match('/kitchen|production|chef|cook|bakery|pastry|butcher/', $n) => 'production',
            (bool) preg_match('/store|stock|inventory|warehouse|purchas/', $n) => 'stock',
            default => 'attendance',
        };
    }

    public const KINDS = ['sales' => ['Sales', 'money', 'Sales rung up'], 'production' => ['Kitchen output', 'qty', 'Portions and batches produced'], 'stock' => ['Stock counts', 'count', 'Counts done'], 'attendance' => ['Hours worked', 'hours', 'Hours worked']];

    /** @return array<string, array{cents: int, n: int}> keyed by lower-case waiter name */
    public function sales(string $from, string $to, ?array $siteIds = null): array
    {
        $rows = DB::table('sales')->where('status', 'closed')->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->whereNotNull('waiter')
            ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds))->selectRaw('lower(trim(waiter)) w, sum(total_cents) t, count(*) n')->groupBy(DB::raw('lower(trim(waiter))'))->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->w] = ['cents' => (int) $r->t, 'n' => (int) $r->n];
        }

        return $out;
    }

    /** @return array<int, array{hours: float, days: int, on_time: int, late: int}> keyed by employee id */
    public function attendance(string $from, string $to): array
    {
        $tz = Site::pluck('timezone', 'id');
        $recs = AttendanceRecord::whereNull('voided_at')->whereNotNull('clock_in_at')->where('clock_in_at', '>=', Carbon::parse($from)->subDay())->where('clock_in_at', '<=', Carbon::parse($to)->addDay()->endOfDay())->get();
        $shifts = RotaShift::where('status', 'published')->whereNotNull('employee_id')->whereBetween('work_date', [$from, $to])->get()->groupBy(fn ($s) => $s->employee_id.'|'.$s->site_id.'|'.$s->work_date->format('Y-m-d'));
        $out = [];
        $seen = [];
        foreach ($recs as $r) {
            $z = $tz[$r->site_id] ?: 'UTC';
            $in = $r->clock_in_at->copy()->setTimezone($z);
            $d = $in->toDateString();
            if ($d < $from || $d > $to) {
                continue;
            }
            $o = &$out[$r->employee_id];
            $o ??= ['hours' => 0.0, 'days' => 0, 'on_time' => 0, 'late' => 0];
            if ($r->clock_out_at) {
                $o['hours'] += $r->clock_in_at->diffInMinutes($r->clock_out_at) / 60;
            }
            if (! isset($seen[$r->employee_id.$d])) {
                $seen[$r->employee_id.$d] = true;
                $o['days']++;
                $sh = ($shifts[$r->employee_id.'|'.$r->site_id.'|'.$d] ?? collect())->first();
                if ($sh) {
                    $start = Carbon::parse($d.' '.$sh->start_time, $z);
                    $in->lessThanOrEqualTo($start->addMinutes(self::ON_TIME_MINUTES)) ? $o['on_time']++ : $o['late']++;
                }
            }
            unset($o);
        }
        foreach ($out as &$o) {
            $o['hours'] = round($o['hours'], 1);
        }

        return $out;
    }

    /** @return array<int, array{orders: int, qty: float, waste: float}> keyed by user id */
    public function production(string $from, string $to): array
    {
        $rows = DB::table('production_orders as o')->leftJoin('production_lines as l', fn ($j) => $j->on('l.production_order_id', '=', 'o.id')->where('l.direction', 'out'))
            ->where('o.status', 'posted')->whereDate('o.created_at', '>=', $from)->whereDate('o.created_at', '<=', $to)->whereNotNull('o.user_id')
            ->selectRaw('o.user_id u, count(distinct o.id) n, coalesce(sum(l.qty),0) q')->groupBy('o.user_id')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->u] = ['orders' => (int) $r->n, 'qty' => round((float) $r->q, 1), 'waste' => 0.0];
        }

        return $out;
    }

    /** @return array<int, int> counts submitted per user id */
    public function counts(string $from, string $to): array
    {
        return DB::table('stock_counts')->whereIn('status', ['submitted', 'approved'])->whereDate('created_at', '>=', $from)->whereDate('created_at', '<=', $to)->whereNotNull('created_by')
            ->selectRaw('created_by u, count(*) n')->groupBy('created_by')->pluck('n', 'u')->map(fn ($n) => (int) $n)->all();
    }

    /**
     * One number per person for the department's measure, plus how well they keep time.
     *
     * @return list<array<string, mixed>>
     */
    public function board(string $kind, string $from, string $to, ?int $departmentId = null): array
    {
        $emps = Employee::with('department:id,name')->where('status', 'active')->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))->get();
        $sales = $kind === 'sales' ? $this->sales($from, $to) : [];
        $prod = $kind === 'production' ? $this->production($from, $to) : [];
        $cnt = $kind === 'stock' ? $this->counts($from, $to) : [];
        $att = $this->attendance($from, $to);
        $titles = \App\Models\JobTitle::pluck('name', 'id');
        $rows = [];
        foreach ($emps as $e) {
            $a = $att[$e->id] ?? ['hours' => 0.0, 'days' => 0, 'on_time' => 0, 'late' => 0];
            $s = $sales[mb_strtolower(trim((string) $e->display_name))] ?? ['cents' => 0, 'n' => 0];
            $p = $e->user_id ? ($prod[$e->user_id] ?? ['orders' => 0, 'qty' => 0.0]) : ['orders' => 0, 'qty' => 0.0];
            $value = match ($kind) {
                'sales' => $s['cents'], 'production' => $p['qty'], 'stock' => $e->user_id ? ($cnt[$e->user_id] ?? 0) : 0, default => $a['hours'],
            };
            $judged = $a['on_time'] + $a['late'];
            $rows[] = ['employee_id' => $e->id, 'name' => $e->display_name, 'title' => $titles[$e->job_title_id] ?? null, 'department' => $e->department?->name, 'value' => $value, 'orders' => $kind === 'sales' ? $s['n'] : $p['orders'],
                'hours' => $a['hours'], 'on_time_pct' => $judged > 0 ? (int) round($a['on_time'] / $judged * 100) : null];
        }
        usort($rows, fn ($x, $y) => [$y['value'], $y['hours'], $x['name']] <=> [$x['value'], $x['hours'], $y['name']]);
        foreach ($rows as $i => &$r) {
            $r['rank'] = $i + 1;
        }

        return $rows;
    }
}
