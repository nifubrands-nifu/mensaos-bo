<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\HrService;
use App\Services\OverviewService;
use App\Services\PerformanceService;
use App\Services\StockReportService;
use App\Services\StockTakePlanService;
use App\Services\TimekeepingService;
use App\Support\ApiError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The owner app's business views, one call per tab so the phone only loads what is on screen:
 * sales (what came in), money (cash, bills, expenses), costs (food cost, wastage, stock) and people (labour and staff performance).
 * Everything is read-only, limited to the sites and permissions of the person asking, and shown in the main currency (other currencies are never added in).
 */
class OwnerReportsController extends Controller
{
    public const PERIODS = ['today' => 'Today', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'];

    /** @return array{0: string, 1: string, 2: string, 3: string, 4: string} period key, from, to, previous from, previous to */
    private function range(Request $r): array
    {
        $p = (string) $r->query('period', '7d');
        $p = isset(self::PERIODS[$p]) ? $p : '7d';
        $days = ['today' => 1, '7d' => 7, '30d' => 30, '90d' => 90][$p];
        $to = now()->toDateString();
        $from = now()->subDays($days - 1)->toDateString();

        return [$p, $from, $to, now()->subDays($days * 2 - 1)->toDateString(), now()->subDays($days)->toDateString()];
    }

    /** @return array{0: \Illuminate\Support\Collection, 1: array<int, int>, 2: ?string} sites in scope, their ids, the main currency */
    private function scope(Request $r): array
    {
        $u = $r->user();
        $sites = Site::visibleTo($u)->where('is_active', true)->orderBy('name')->get();
        if ($r->filled('site')) {
            $one = $sites->firstWhere('id', (int) $r->query('site'));
            if (! $one) {
                throw new ApiError('That site is not available to you.', 'FORBIDDEN', 403);
            }
            $sites = collect([$one]);
        }

        return [$sites, $sites->pluck('id')->map(fn ($i) => (int) $i)->all(), app(OverviewService::class)->currency($sites)];
    }

    private function delta(float|int $now, float|int $before): ?float
    {
        return $before > 0 ? round(($now - $before) / $before * 100, 1) : null;
    }

    private function allSites(Request $r)
    {
        return Site::visibleTo($r->user())->where('is_active', true)->orderBy('name')->get(['id', 'name'])->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values();
    }

    // ------------------------------------------------------------------ sales

    public function sales(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! $u->allows('sales.view')) {
            throw new ApiError('You are not allowed to see sales.', 'FORBIDDEN', 403);
        }
        [$p, $from, $to, $pf, $pt] = $this->range($r);
        [$sites, $ids, $cur] = $this->scope($r);
        $q = fn ($a, $b) => DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->where('currency', $cur)->whereDate('business_date', '>=', $a)->whereDate('business_date', '<=', $b);
        $tot = $q($from, $to)->selectRaw('coalesce(sum(total_cents),0) t, count(*) n, coalesce(sum(guests),0) g, coalesce(sum(discount_cents),0) d, coalesce(sum(refunded_cents),0) rf, coalesce(sum(tax_cents),0) tax')->first();
        $prev = $q($pf, $pt)->selectRaw('coalesce(sum(total_cents),0) t, count(*) n')->first();
        $daily = $q($from, $to)->selectRaw('business_date d, sum(total_cents) t, count(*) n')->groupBy('business_date')->orderBy('business_date')->get()->keyBy(fn ($x) => substr((string) $x->d, 0, 10));
        $series = [];
        for ($d = Carbon::parse($from); $d->lte(Carbon::parse($to)); $d->addDay()) {
            $k = $d->toDateString();
            $series[] = ['date' => $k, 'cents' => (int) ($daily[$k]->t ?? 0), 'orders' => (int) ($daily[$k]->n ?? 0)];
        }
        $bySite = $q($from, $to)->selectRaw('site_id, sum(total_cents) t, count(*) n')->groupBy('site_id')->get()->keyBy('site_id');
        $lines = DB::table('sale_lines')->join('sales', 'sales.id', '=', 'sale_lines.sale_id')->where('sales.status', 'closed')->whereIn('sales.site_id', $ids)->where('sales.currency', $cur)
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to);
        $items = (clone $lines)->selectRaw('sale_lines.name n, sum(sale_lines.qty) q, sum(sale_lines.total_cents) t')->groupBy('sale_lines.name')->orderByDesc('t')->limit(8)->get();
        $cats = (clone $lines)->selectRaw("coalesce(nullif(sale_lines.category,''),'Other') c, sum(sale_lines.total_cents) t")->groupBy('c')->orderByDesc('t')->limit(8)->get();
        $pay = DB::table('sale_payments')->join('sales', fn ($j) => $j->on('sales.site_id', '=', 'sale_payments.site_id')->on('sales.pos_order_id', '=', 'sale_payments.pos_order_id'))->where('sales.status', 'closed')->whereIn('sales.site_id', $ids)->where('sales.currency', $cur)
            ->whereDate('sales.business_date', '>=', $from)->whereDate('sales.business_date', '<=', $to)->selectRaw("coalesce(nullif(sale_payments.tender_label,''), sale_payments.method, 'Other') m, sum(sale_payments.amount_cents - sale_payments.refunded_cents) t")->groupBy('m')->orderByDesc('t')->get();
        $types = $q($from, $to)->selectRaw("coalesce(nullif(order_type,''),'Other') o, sum(total_cents) t, count(*) n")->groupBy('o')->orderByDesc('t')->get();
        $voids = DB::table('sales')->where('status', 'voided')->whereIn('site_id', $ids)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->selectRaw('count(*) n, coalesce(sum(total_cents),0) t')->first();
        $hours = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->where('currency', $cur)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->whereNotNull('closed_at')->get(['site_id', 'closed_at', 'total_cents']);
        $tz = $sites->pluck('timezone', 'id');
        $byHour = array_fill(0, 24, 0);
        foreach ($hours as $h) {
            $byHour[(int) Carbon::parse($h->closed_at, 'UTC')->setTimezone($tz[$h->site_id] ?? 'UTC')->format('G')] += (int) $h->total_cents;
        }
        $other = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->where('currency', '!=', $cur)->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)->count();

        return response()->json(['ok' => true, 'period' => $p, 'periods' => self::PERIODS, 'from' => $from, 'to' => $to, 'currency' => $cur, 'sites_all' => $this->allSites($r),
            'kpi' => ['total_cents' => (int) $tot->t, 'before_cents' => (int) $prev->t, 'change_pct' => $this->delta($tot->t, $prev->t), 'orders' => (int) $tot->n, 'orders_change_pct' => $this->delta($tot->n, $prev->n),
                'avg_check_cents' => $tot->n ? (int) round($tot->t / $tot->n) : 0, 'guests' => (int) $tot->g, 'per_guest_cents' => $tot->g ? (int) round($tot->t / $tot->g) : null, 'discount_cents' => (int) $tot->d, 'refunded_cents' => (int) $tot->rf, 'tax_cents' => (int) $tot->tax,
                'voids' => (int) $voids->n, 'void_cents' => (int) $voids->t],
            'daily' => $series, 'by_hour' => array_map(fn ($c, $h) => ['hour' => $h, 'cents' => $c], $byHour, array_keys($byHour)),
            'by_site' => $sites->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'cents' => (int) ($bySite[$s->id]->t ?? 0), 'orders' => (int) ($bySite[$s->id]->n ?? 0), 'online' => $s->last_seen_at ? $s->last_seen_at->gt(now()->subMinutes(15)) : false, 'last_seen_at' => $s->last_seen_at?->toIso8601String()])->sortByDesc('cents')->values(),
            'top_items' => $items->map(fn ($x) => ['name' => $x->n, 'qty' => round((float) $x->q, 1), 'cents' => (int) $x->t])->values(), 'categories' => $cats->map(fn ($x) => ['name' => $x->c, 'cents' => (int) $x->t])->values(),
            'payments' => $pay->map(fn ($x) => ['name' => $x->m, 'cents' => (int) $x->t])->values(), 'order_types' => $types->map(fn ($x) => ['name' => $x->o, 'cents' => (int) $x->t, 'orders' => (int) $x->n])->values(),
            'other_currency_sales' => (int) $other]);
    }

    // ------------------------------------------------------------------ money

    public function money(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! $u->allows('finance.view') && ! $u->allows('sales.view')) {
            throw new ApiError('You are not allowed to see this.', 'FORBIDDEN', 403);
        }
        [$p, $from, $to, $pf, $pt] = $this->range($r);
        [$sites, $ids, $cur] = $this->scope($r);
        $cats = DB::table('expense_categories')->pluck('name', 'id');
        $spend = function (string $a, string $b) use ($ids, $cur) {
            $rows = collect();
            DB::table('expenses')->whereIn('status', ['approved', 'paid'])->whereIn('site_id', $ids)->where('currency', $cur)->whereBetween('expense_date', [$a, $b])->selectRaw('expense_category_id c, sum(amount_cents) t')->groupBy('c')->get()->each(fn ($x) => $rows->push(['c' => (int) $x->c, 't' => (int) $x->t, 'src' => 'claims']));
            DB::table('petty_vouchers')->where('status', 'paid')->where('currency', $cur)->where(fn ($q) => $q->whereIn('site_id', $ids)->orWhereNull('site_id'))->whereBetween('voucher_date', [$a, $b])->selectRaw('expense_category_id c, sum(amount_cents) t')->groupBy('c')->get()->each(fn ($x) => $rows->push(['c' => (int) $x->c, 't' => (int) $x->t, 'src' => 'petty']));
            DB::table('recurring_bills as b')->join('recurring_payments as p', 'p.id', '=', 'b.recurring_payment_id')->where('b.status', 'paid')->where('b.currency', $cur)->where(fn ($q) => $q->whereIn('p.site_id', $ids)->orWhereNull('p.site_id'))
                ->whereBetween('b.paid_on', [$a, $b])->selectRaw('p.expense_category_id c, sum(b.amount_cents) t')->groupBy('c')->get()->each(fn ($x) => $rows->push(['c' => (int) $x->c, 't' => (int) $x->t, 'src' => 'bills']));

            return $rows;
        };
        $now = $spend($from, $to);
        $before = $spend($pf, $pt);
        $total = $now->sum('t');
        $sales = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->where('currency', $cur)->whereBetween('business_date', [$from, $to])->sum('total_cents');
        $byCat = $now->groupBy('c')->map(fn ($g, $c) => ['name' => $cats[$c] ?? 'Other', 'cents' => (int) $g->sum('t')])->sortByDesc('cents')->values();
        $fin = $u->allows('finance.view') ? app(OverviewService::class)->finance($u, $sites, $cur) : null;
        $weekly = [];
        for ($i = 7; $i >= 0; $i--) {
            $a = now()->subDays($i * 7 + 6)->toDateString();
            $b = now()->subDays($i * 7)->toDateString();
            $weekly[] = ['label' => Carbon::parse($b)->format('d M'), 'cents' => (int) $spend($a, $b)->sum('t')];
        }
        $due = DB::table('recurring_bills as b')->join('recurring_payments as p', 'p.id', '=', 'b.recurring_payment_id')->where('b.status', 'due')->where('b.currency', $cur)->where(fn ($q) => $q->whereIn('p.site_id', $ids)->orWhereNull('p.site_id'))
            ->orderBy('b.due_date')->limit(8)->get(['p.name', 'b.due_date', 'b.amount_cents']);
        $petty = DB::table('financial_accounts')->where('kind', 'petty')->where('is_active', true)->where('currency', $cur)->get(['id', 'name', 'float_cents']);
        $pbal = DB::table('account_entries')->whereIn('financial_account_id', $petty->pluck('id'))->selectRaw('financial_account_id i, sum(amount_cents) t')->groupBy('financial_account_id')->pluck('t', 'i');
        $payroll = $u->allows('payroll.view') ? DB::table('payroll_runs')->whereIn('status', ['approved', 'paid'])->where('currency', $cur)->whereBetween('period_end', [$from, $to])->sum('employer_cost_cents') : null;

        return response()->json(['ok' => true, 'period' => $p, 'periods' => self::PERIODS, 'from' => $from, 'to' => $to, 'currency' => $cur, 'sites_all' => $this->allSites($r),
            'expenses' => ['total_cents' => (int) $total, 'before_cents' => (int) $before->sum('t'), 'change_pct' => $this->delta($total, $before->sum('t')), 'pct_of_sales' => $sales > 0 ? round($total / $sales * 100, 1) : null,
                'by_category' => $byCat->take(8)->values(), 'by_source' => ['claims' => (int) $now->where('src', 'claims')->sum('t'), 'petty' => (int) $now->where('src', 'petty')->sum('t'), 'bills' => (int) $now->where('src', 'bills')->sum('t')], 'weekly' => $weekly,
                'pending_claims' => DB::table('expenses')->where('status', 'submitted')->whereIn('site_id', $ids)->count()],
            'cash' => $fin ? ['total_cents' => (int) round($fin['cash_total'] * 100), 'accounts' => collect($fin['charts'][0]['labels'] ?? [])->map(fn ($l, $i) => ['name' => $l, 'cents' => (int) round(($fin['charts'][0]['values'][$i] ?? 0) * 100)])->values(),
                'owed_cents' => (int) round($fin['owed'] * 100), 'overdue_cents' => (int) round($fin['overdue'] * 100), 'due_week_cents' => (int) round($fin['due_week'] * 100), 'paid30_cents' => (int) round($fin['paid30'] * 100)] : null,
            'bills_due' => $due->map(fn ($x) => ['name' => $x->name, 'due' => substr((string) $x->due_date, 0, 10), 'cents' => (int) $x->amount_cents, 'overdue' => substr((string) $x->due_date, 0, 10) < now()->toDateString()])->values(),
            'petty' => $petty->map(fn ($a) => ['name' => $a->name, 'balance_cents' => (int) ($pbal[$a->id] ?? 0), 'float_cents' => (int) $a->float_cents])->values(), 'payroll_cost_cents' => $payroll !== null ? (int) $payroll : null]);
    }

    // ------------------------------------------------------------------ costs

    public function costs(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! $u->allows('purchasing.view')) {
            throw new ApiError('You are not allowed to see stock and costs.', 'FORBIDDEN', 403);
        }
        [$p, $from, $to, $pf, $pt] = $this->range($r);
        [$sites, $ids, $cur] = $this->scope($r);
        $food = null;
        try {
            $res = app(StockReportService::class)->run($u, 'food_cost', ['site' => $r->query('site'), 'from' => $from, 'to' => $to]);
            $rows = collect($res['rows']);
            $total = $rows->first(fn ($x) => str_starts_with((string) $x['item'], 'TOTAL'));
            $items = $rows->filter(fn ($x) => ! str_starts_with((string) $x['item'], 'TOTAL') && $x['cost_pct'] !== null && $x['revenue'] > 0);
            $prevRes = app(StockReportService::class)->run($u, 'food_cost', ['site' => $r->query('site'), 'from' => $pf, 'to' => $pt]);
            $prevTotal = collect($prevRes['rows'])->first(fn ($x) => str_starts_with((string) $x['item'], 'TOTAL'));
            $byCat = $items->groupBy('category')->map(fn ($g, $c) => ['name' => $c ?: 'Other', 'revenue' => (int) $g->sum('revenue'), 'cost' => (int) $g->sum('cost'), 'pct' => $g->sum('revenue') > 0 ? round($g->sum('cost') / $g->sum('revenue') * 100, 1) : null])->sortByDesc('revenue')->values();
            $food = ['pct' => $total['cost_pct'] ?? null, 'before_pct' => $prevTotal['cost_pct'] ?? null, 'revenue_cents' => (int) ($total['revenue'] ?? 0), 'cost_cents' => (int) ($total['cost'] ?? 0), 'margin_cents' => (int) ($total['margin'] ?? 0),
                'target_pct' => (float) config('backoffice.food_cost_target_pct', 32), 'by_category' => $byCat->take(8)->values(),
                'worst' => $items->sortByDesc('cost_pct')->filter(fn ($x) => $x['revenue'] >= 1000)->take(6)->map(fn ($x) => ['name' => trim($x['item'].' '.$x['size']), 'pct' => $x['cost_pct'], 'revenue_cents' => (int) $x['revenue']])->values(),
                'best' => $items->sortByDesc('margin')->take(5)->map(fn ($x) => ['name' => trim($x['item'].' '.$x['size']), 'margin_cents' => (int) $x['margin'], 'pct' => $x['cost_pct']])->values(), 'note' => $res['note'] ?? null];
        } catch (\Throwable $e) {
            $food = null;
        }
        $waste = DB::table('stock_ledger as l')->join('stock_items as i', 'i.id', '=', 'l.stock_item_id')->where('l.type', 'waste')->whereIn('l.site_id', $ids)->whereDate('l.created_at', '>=', $from)->whereDate('l.created_at', '<=', $to)
            ->get(['i.name', 'i.unit', 'l.qty', 'l.unit_cost_cents', 'l.reason', 'l.created_at']);
        $val = fn ($x) => (int) round(abs((float) $x->qty) * (float) ($x->unit_cost_cents ?? 0));
        $wasteBefore = DB::table('stock_ledger')->where('type', 'waste')->whereIn('site_id', $ids)->whereDate('created_at', '>=', $pf)->whereDate('created_at', '<=', $pt)->get(['qty', 'unit_cost_cents'])->sum(fn ($x) => (int) round(abs((float) $x->qty) * (float) ($x->unit_cost_cents ?? 0)));
        $wasteTotal = $waste->sum($val);
        $sales = DB::table('sales')->where('status', 'closed')->whereIn('site_id', $ids)->where('currency', $cur)->whereBetween('business_date', [$from, $to])->sum('total_cents');
        $reason = $waste->groupBy(fn ($x) => trim(explode(':', (string) ($x->reason ?? 'Other'))[0]) ?: 'Other')->map(fn ($g, $k) => ['name' => $k, 'cents' => (int) $g->sum($val), 'entries' => $g->count()])->sortByDesc('cents')->values();
        $byItem = $waste->groupBy('name')->map(fn ($g, $k) => ['name' => $k, 'qty' => round($g->sum(fn ($x) => abs((float) $x->qty)), 2), 'unit' => $g->first()->unit, 'cents' => (int) $g->sum($val)])->sortByDesc('cents')->values();
        $daily = [];
        for ($d = Carbon::parse($from)->max(now()->subDays(29)); $d->lte(Carbon::parse($to)); $d->addDay()) {
            $k = $d->toDateString();
            $daily[] = ['date' => $k, 'cents' => (int) $waste->filter(fn ($x) => substr((string) $x->created_at, 0, 10) === $k)->sum($val)];
        }
        $stock = app(OverviewService::class)->stock($u, $sites);
        $plan = app(StockTakePlanService::class)->compliance($u);

        return response()->json(['ok' => true, 'period' => $p, 'periods' => self::PERIODS, 'from' => $from, 'to' => $to, 'currency' => $cur, 'sites_all' => $this->allSites($r), 'food_cost' => $food,
            'wastage' => ['total_cents' => $wasteTotal, 'before_cents' => (int) $wasteBefore, 'change_pct' => $this->delta($wasteTotal, $wasteBefore), 'pct_of_sales' => $sales > 0 ? round($wasteTotal / $sales * 100, 2) : null,
                'by_reason' => $reason->take(6)->values(), 'by_item' => $byItem->take(6)->values(), 'daily' => $daily, 'entries' => $waste->count()],
            'stock' => $stock ? ['low' => $stock['low'], 'low_list' => array_slice($stock['low_list'], 0, 6), 'open_counts' => $stock['open_counts'], 'items' => $stock['items']] : null,
            'stock_takes' => ['shifts' => $plan, 'complete' => collect($plan)->where('state', 'complete')->count(), 'missed' => collect($plan)->where('state', 'missed')->count(), 'running' => collect($plan)->where('state', 'running')->count(), 'total' => count($plan)]]);
    }

    // ------------------------------------------------------------------ people

    public function people(Request $r): JsonResponse
    {
        $u = $r->user();
        if (! $u->allows('hr.view') && ! $u->allows('sales.view')) {
            throw new ApiError('You are not allowed to see this.', 'FORBIDDEN', 403);
        }
        [$p, $from, $to, $pf, $pt] = $this->range($r);
        [$sites, $ids, $cur] = $this->scope($r);
        $perf = app(PerformanceService::class);
        $hr = app(HrService::class);
        $emps = $hr->scope($u)->where('employees.status', 'active')->get(['employees.id', 'employees.display_name', 'employees.department_id', 'employees.job_title_id']);
        $dept = DB::table('departments')->pluck('name', 'id');
        $att = $perf->attendance($from, $to);
        $sales = $perf->sales($from, $to, $ids);
        $hours = 0.0;
        $onTime = 0;
        $late = 0;
        foreach ($emps as $e) {
            if ($a = $att[$e->id] ?? null) {
                $hours += $a['hours'];
                $onTime += $a['on_time'];
                $late += $a['late'];
            }
        }
        $tk = app(TimekeepingService::class);
        $sheet = $u->allows('hr.view') ? collect($tk->timesheet($u, $from, $to, $r->filled('site') ? (int) $r->query('site') : null)) : collect();
        $labour = collect($tk->labour($u, $from, $to, $r->filled('site') ? (int) $r->query('site') : null));
        $salesTotal = (int) $labour->sum('sales_cents');
        $hoursTotal = (float) $labour->sum('hours');
        $waiters = collect($emps)->map(function ($e) use ($sales, $att, $dept) {
            $s = $sales[mb_strtolower(trim((string) $e->display_name))] ?? null;
            $a = $att[$e->id] ?? null;
            $j = $a ? $a['on_time'] + $a['late'] : 0;

            return ['name' => $e->display_name, 'department' => $dept[$e->department_id] ?? null, 'sales_cents' => $s['cents'] ?? 0, 'orders' => $s['n'] ?? 0, 'hours' => $a['hours'] ?? 0, 'on_time_pct' => $j ? (int) round($a['on_time'] / $j * 100) : null];
        });
        $byDept = $emps->groupBy('department_id')->map(fn ($g, $d) => ['name' => $d ? ($dept[$d] ?? 'Department') : 'No department', 'people' => $g->count(), 'hours' => round($g->sum(fn ($e) => $att[$e->id]['hours'] ?? 0), 1)])->sortByDesc('hours')->values();
        $onShift = DB::table('attendance_records')->whereNull('voided_at')->whereNull('clock_out_at')->whereNotNull('clock_in_at')->whereIn('site_id', $ids)->where('clock_in_at', '>=', now()->subHours(18))->count();

        return response()->json(['ok' => true, 'period' => $p, 'periods' => self::PERIODS, 'from' => $from, 'to' => $to, 'currency' => $cur, 'sites_all' => $this->allSites($r),
            'headcount' => $emps->count(), 'on_shift_now' => $onShift, 'hours' => round($hours, 1), 'on_time_pct' => ($onTime + $late) ? (int) round($onTime / ($onTime + $late) * 100) : null,
            'overtime_hours' => round((float) $sheet->sum('overtime_hours'), 1), 'no_shows' => (int) $sheet->sum('no_shows'),
            'sales_per_labour_hour_cents' => $hoursTotal > 0 ? (int) round($salesTotal / $hoursTotal) : null, 'labour_hours' => round($hoursTotal, 1),
            'top_sales' => $waiters->where('sales_cents', '>', 0)->sortByDesc('sales_cents')->take(6)->values(), 'best_time_keepers' => $waiters->whereNotNull('on_time_pct')->sortBy([['on_time_pct', 'desc'], ['hours', 'desc']])->take(5)->values(),
            'late_most' => $waiters->whereNotNull('on_time_pct')->where('on_time_pct', '<', 100)->sortBy('on_time_pct')->take(5)->values(), 'by_department' => $byDept,
            'production' => $this->topProduction($from, $to), 'labour_daily' => $labour->groupBy('date')->map(fn ($g, $d) => ['date' => $d, 'hours' => round($g->sum('hours'), 1), 'sales_cents' => (int) $g->sum('sales_cents')])->values()]);
    }

    /** @return list<array<string, mixed>> */
    private function topProduction(string $from, string $to): array
    {
        $rows = app(PerformanceService::class)->production($from, $to);
        $names = DB::table('users')->whereIn('id', array_keys($rows))->pluck('name', 'id');

        return collect($rows)->map(fn ($x, $uid) => ['name' => $names[$uid] ?? 'Unknown', 'orders' => $x['orders'], 'qty' => $x['qty']])->sortByDesc('qty')->take(5)->values()->all();
    }
}
